<?php

namespace Plugin\IpExits\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Models\PlanOption;

class FulfillmentService
{
    public function reserveOrder(Order $order, ?string $country = null): void
    {
        if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
            return;
        }

        $binding = PlanOption::whereKey($order->plan_id)->lockForUpdate()->first();
        $policy = $binding?->fulfillmentPolicy;
        $countries = collect($binding?->countries ?? []);
        if ($country !== null || $countries->isNotEmpty()) {
            $choice = $country === null && $countries->count() === 1
                ? $countries->first() : $countries->firstWhere('code', $country);
            if (!$policy || !$choice) {
                throw new ApiException('请选择该套餐支持的国家或地区', 422);
            }
            $this->createRequest($order, $policy, 'awaiting_payment', [
                'country' => $choice['code'], 'city' => $choice['city'] ?? null,
            ]);
        }
        if ($policy?->mode !== FulfillmentPolicy::AUTOMATIC) {
            return;
        }

        // Order creation holds this transaction open until the reservation is committed.
        $template = Server::query()->lockForUpdate()->find($policy->server_id);
        if (!$template || DB::table('ip_exit_links')->where('node_id', $template->id)->exists()) {
            throw new ApiException('独享 IP 暂不可购买，请稍后再试', 409);
        }

        $job = $this->jobAttributes($order, 'awaiting_payment');
        DB::table('ip_fulfillment_jobs')->insert($job);
        if (!$this->reservePorts($this->jobForUpdate($job['id']), $template)) {
            throw new ApiException('该独享 IP 暂无可用入口，请稍后再试', 409);
        }
    }

    public function releaseUnpaidOrder(Order $order): void
    {
        DB::table('ip_fulfillment_jobs')->where('order_id', $order->id)
            ->where('status', 'awaiting_payment')->delete();
        DB::table('ip_requests')->where('order_id', $order->id)
            ->where('status', 'awaiting_payment')->delete();
    }

    public function queuePaidOrder(Order $order): void
    {
        if (!$order->paid_at || $order->period === Plan::PERIOD_RESET_TRAFFIC) {
            return;
        }

        $request = DB::table('ip_requests')->where('order_id', $order->id)->first();
        $policy = $request?->policy_id
            ? FulfillmentPolicy::find($request->policy_id)
            : PlanOption::find($order->plan_id)?->fulfillmentPolicy;
        if (!$policy && !$request?->policy_id) {
            return;
        }

        DB::table('ip_fulfillment_jobs')->insertOrIgnore($this->jobAttributes($order, 'pending'));
        DB::table('ip_fulfillment_jobs')->where('order_id', $order->id)
            ->where('status', 'awaiting_payment')->update(['status' => 'pending', 'updated_at' => now()]);

        if ($request) {
            DB::table('ip_requests')->where('id', $request->id)
                ->whereIn('status', ['awaiting_payment', 'pending'])
                ->update([
                    'status' => 'paid',
                    'policy_id' => $request->policy_id ?? $policy?->id,
                    'updated_at' => now(),
                ] + ProcurementService::settingsFor($request, $policy));
            return;
        }

        $this->createRequest($order, $policy, 'paid');
    }

    private function createRequest(Order $order, FulfillmentPolicy $policy, string $status, array $location = []): void
    {
        DB::table('ip_requests')->insert($location + $policy->purchaseSettings() + [
            'policy_id' => $policy->id,
            'id' => (string) Str::uuid(),
            'user_id' => $order->user_id,
            'order_id' => $order->id,
            'trade_no' => $order->trade_no,
            'amount_cents' => $order->total_amount,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function jobAttributes(Order $order, string $status): array
    {
        return [
            'id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'plan_id' => $order->plan_id,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function sweep(): void
    {
        $this->expire();
        $pending = DB::table('ip_fulfillment_jobs as job')
            ->join('ip_requests as request', 'request.order_id', '=', 'job.order_id')
            ->join('ip_fulfillment_policies as policy', 'policy.id', '=', 'request.policy_id')
            ->where('job.status', 'pending')
            ->where('policy.mode', FulfillmentPolicy::AUTOMATIC)
            ->distinct()->orderBy('job.created_at')->limit(3)->get(['job.id', 'job.created_at'])->pluck('id');
        foreach ($pending as $jobId) {
            try {
                $this->fulfill($jobId, automatic: true);
            } catch (\Throwable $e) {
                $reason = $e::class === \RuntimeException::class
                    ? $e->getMessage()
                    : '开通未完成，请核对采购记录与入口配置';
                DB::table('ip_fulfillment_jobs')->where('id', $jobId)->where('status', 'pending')
                    ->update([
                        'status' => 'failed', 'last_error' => $reason,
                        'ingress_host' => null, 'ingress_port' => null, 'ingress_server_port' => null,
                        'ingress_machine_id' => null, 'updated_at' => now(),
                    ]);
                Log::warning('Dedicated IP fulfillment did not complete', [
                    'job_id' => $jobId,
                    'error_type' => $e::class,
                    'reason' => $reason,
                ]);
            }
        }
    }

    public function fulfill(string $jobId, bool $automatic = false): void
    {
        $prepared = DB::transaction(function () use ($jobId, $automatic) {
            $job = $this->jobForUpdate($jobId);
            if ($job->status !== 'pending') {
                return null;
            }
            $this->paidOrder($job);
            $request = DB::table('ip_requests')->where('order_id', $job->order_id)->first();
            $policy = $request?->policy_id ? FulfillmentPolicy::find($request->policy_id) : null;
            if (!$policy) {
                $this->awaitResource($jobId, '订单未关联履约策略');
                return null;
            }
            if ($automatic && $policy->mode !== FulfillmentPolicy::AUTOMATIC) {
                return null;
            }

            $template = Server::whereKey($policy->server_id)->lockForUpdate()->first();
            if (!in_array($request->status, ['paid', 'fulfilling'], true) || !$template
                || DB::table('ip_exit_links')->where('node_id', $template->id)->exists()) {
                $this->awaitResource($jobId, '请检查采购供应商、采购配置和履约策略');
                return null;
            }
            if (!$request->resource_id) {
                $purchase = ProcurementService::settingsFor($request, $policy);
                if (!$automatic || !$purchase['provider_id'] || !$purchase['city'] || !$purchase['days']) {
                    $this->awaitResource($jobId, '请先完成本单采购，或在履约策略中补齐采购配置');
                    return null;
                }
            }

            $ports = $this->reservePorts($job, $template);
            if (!$ports) {
                $this->awaitResource($jobId, '入口节点没有可用端口');
                return null;
            }

            return [$request, $template, $ports];
        }, 3);
        if (!$prepared) {
            return;
        }

        [$request, $template, $ports] = $prepared;
        if (!$request->resource_id) {
            app(ProcurementService::class)->begin($request->id);
            $request = DB::table('ip_requests')->where('id', $request->id)->first();
        }

        DB::transaction(function () use ($jobId, $request, $template, $ports) {
            $job = $this->jobForUpdate($jobId);
            if ($job->status !== 'pending') {
                return;
            }

            $currentTemplate = Server::whereKey($template->id)->lockForUpdate()->firstOrFail();
            $currentPolicy = FulfillmentPolicy::find($request->policy_id);
            $this->lockMachine($currentTemplate);
            [$usedPublic, $usedListen] = $this->usedPorts($currentTemplate, $job->id);
            if ($currentTemplate->host !== $template->host || $currentTemplate->machine_id !== $template->machine_id
                || (string) $currentTemplate->port !== (string) $template->port
                || (string) $currentTemplate->server_port !== (string) $template->server_port
                || (int) $template->id !== $currentPolicy?->server_id
                || (int) $job->ingress_port !== $ports[0] || (int) $job->ingress_server_port !== $ports[1]
                || isset($usedPublic[$ports[0]]) || isset($usedListen[$ports[1]])) {
                throw new \RuntimeException('履约策略或端口已变更，请核对后重新分配');
            }
            $template = $currentTemplate;

            $resource = $this->resourceFor($job, $request->resource_id);
            $node = $this->exitNode($template, $resource, $ports, '独享 IP', 'yboard-exclusive');
            $this->activate($job, $resource, $node);
        }, 3);
    }

    public function shareInventory(string $resourceId, int $templateId, int|array $groupIds): int
    {
        return DB::transaction(function () use ($resourceId, $templateId, $groupIds) {
            $resource = $this->availableInventory($resourceId);
            $groups = $this->sharedGroups((array) $groupIds);
            $node = $this->newSharedNode($resource, $templateId);
            $node->forceFill(['show' => true, 'enabled' => true, 'group_ids' => $groups])->save();
            DB::table('ip_exit_links')->insert([
                'resource_id' => $resourceId, 'node_id' => $node->id, 'revision' => 1, 'shared_template_id' => $templateId,
                'enabled' => true, 'expires_at' => $resource->expires_at, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ip_resources')->where('id', $resourceId)->update(['status' => 'shared', 'updated_at' => now()]);

            return $node->id;
        }, 3);
    }

    public function assignInventoryToUser(string $resourceId, int $userId, int $templateId): int
    {
        return DB::transaction(function () use ($resourceId, $userId, $templateId) {
            $resource = $this->availableInventory($resourceId);
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            if (!$user->isAvailable()) {
                throw new \RuntimeException('该账号当前没有可用套餐');
            }

            [$template, $ports] = $this->inventoryIngress($templateId);
            $node = $this->exitNode($template, $resource, $ports, '独享 IP', 'yboard-exclusive');
            $this->bindExclusive($resource, $node, $user, $user->plan_id);

            return $node->id;
        }, 3);
    }

    private function availableInventory(string $resourceId): object
    {
        $resource = DB::table('ip_resources')->where('id', $resourceId)->lockForUpdate()->first();
        if (!$resource || $resource->status !== 'available' || $resource->user_id || $resource->purchase_request_id
            || !$resource->expires_at || Carbon::parse($resource->expires_at)->isPast()
            || DB::table('ip_exit_links')->where('resource_id', $resourceId)->exists()) {
            throw new \RuntimeException('出口已分配、已到期或不可用');
        }

        return $resource;
    }

    public function updateSharedInventory(string $resourceId, int $nodeId, int $revision, ?int $templateId, array $groupIds): int
    {
        return DB::transaction(function () use ($resourceId, $nodeId, $revision, $templateId, $groupIds) {
            [$resource, $link] = $this->sharedInventoryState($resourceId, $nodeId, $revision);
            if (!$resource->expires_at || Carbon::parse($resource->expires_at)->isPast()) {
                throw new \RuntimeException('出口已到期');
            }
            $groups = $this->sharedGroups($groupIds);
            $node = Server::whereKey($link->node_id)->lockForUpdate()->first();
            if ($node && !in_array('yboard-shared', $node->tags ?? [], true)) {
                throw new \RuntimeException('节点归属已变更，请核对库存');
            }
            if (!$node && $templateId === null) {
                throw new \RuntimeException('当前节点已删除，请选择新的入口节点');
            }

            $changes = ['revision' => $link->revision + 1, 'updated_at' => now()];
            if ($templateId !== null && (!$node || (int) $link->shared_template_id !== $templateId)) {
                $replacement = $this->newSharedNode($resource, $templateId);
                if ($node) {
                    $attributes = $replacement->only(array_keys($replacement->getAttributes()));
                    unset($attributes['name']);
                    $node->forceFill($attributes);
                } else {
                    $node = $replacement->forceFill(['show' => true, 'enabled' => true]);
                }
                $changes['shared_template_id'] = $templateId;
            }

            $node->forceFill(['group_ids' => $groups])->save();
            DB::table('ip_exit_links')->where('resource_id', $resourceId)->update($changes + ['node_id' => $node->id]);
            DB::table('ip_resources')->where('id', $resourceId)->update(['updated_at' => now()]);

            return $node->id;
        }, 3);
    }

    public function removeSharedInventory(string $resourceId, int $nodeId, int $revision): void
    {
        DB::transaction(function () use ($resourceId, $nodeId, $revision) {
            [$resource, $link] = $this->sharedInventoryState($resourceId, $nodeId, $revision);
            $node = Server::whereKey($link->node_id)->lockForUpdate()->first();
            if ($node) {
                if (!in_array('yboard-shared', $node->tags ?? [], true)) {
                    throw new \RuntimeException('节点归属已变更，请核对库存');
                }
                $node->delete();
            }
            DB::table('ip_exit_links')->where('resource_id', $resourceId)->delete();
            $status = $resource->expires_at && Carbon::parse($resource->expires_at)->isFuture() ? 'available' : 'expired';
            DB::table('ip_resources')->where('id', $resourceId)->update(['status' => $status, 'updated_at' => now()]);
        }, 3);
    }

    private function sharedInventoryState(string $resourceId, int $nodeId, int $revision): array
    {
        $resource = DB::table('ip_resources')->where('id', $resourceId)->lockForUpdate()->first();
        $link = DB::table('ip_exit_links')->where('resource_id', $resourceId)->lockForUpdate()->first();
        if (!$resource || $resource->status !== 'shared' || $resource->user_id || $resource->purchase_request_id
            || !$link || (int) $link->node_id !== $nodeId || (int) $link->revision !== $revision) {
            throw new \RuntimeException('共享状态已变化，请刷新库存后重试');
        }

        return [$resource, $link];
    }

    public function sharedGroupQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return ServerGroup::where('name', 'not like', '%（勿分配用户）');
    }

    public function sharedGroups(array $groupIds): array
    {
        $ids = array_values(array_unique(array_map('strval', $groupIds)));
        $groups = $this->sharedGroupQuery()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
        if (!$ids || $groups->count() !== count($ids)) {
            throw new \RuntimeException('共享权限组不存在');
        }

        return $ids;
    }

    private function inventoryIngress(int $templateId): array
    {
        $template = Server::whereKey($templateId)->lockForUpdate()->first();
        if (!$template || $template->enabled || !$template->machine_id
            || DB::table('ip_exit_links')->where('node_id', $templateId)->exists()) {
            throw new \RuntimeException('请选择已绑定服务器的停用入口节点');
        }
        $pool = $this->portPool($template);
        if (!$this->lockMachine($template)?->is_active || !$pool) {
            throw new \RuntimeException('请检查入口节点的服务器状态和端口范围');
        }
        $this->releaseFailedPorts($template);
        $ports = $this->freePorts($pool, ...$this->usedPorts($template));
        if (!$ports) {
            throw new \RuntimeException('入口节点没有可用端口');
        }

        return [$template, $ports];
    }

    private function newSharedNode(object $resource, int $templateId): Server
    {
        [$template, $ports] = $this->inventoryIngress($templateId);
        $country = PlanFulfillmentSettings::COUNTRY_NAMES[$resource->country] ?? $resource->country;

        return $this->exitNode($template, $resource, $ports, $country ? "$country · 共享 IP" : '共享 IP', 'yboard-shared');
    }

    private function exitNode(Server $template, object $resource, array $ports, string $label, string $tag): Server
    {
        $endpoint = json_decode(Crypt::decryptString(json_decode($resource->meta, true, flags: JSON_THROW_ON_ERROR)['endpoint']),
            true, flags: JSON_THROW_ON_ERROR);
        $server = ['address' => $endpoint['host'], 'port' => $endpoint['port']];
        if ($endpoint['username'] !== '' || $endpoint['password'] !== '') {
            $server['users'] = [['user' => $endpoint['username'], 'pass' => $endpoint['password']]];
        }

        $outbounds = array_values(array_filter($template->custom_outbounds ?? [],
            fn (array $outbound) => ($outbound['tag'] ?? null) !== 'yboard-egress'));
        $outbounds[] = [
            'tag' => 'yboard-egress',
            'protocol' => 'socks',
            'settings' => ['servers' => [$server]],
        ];
        $routes = array_values(array_filter($template->custom_routes ?? [], fn (array $route) =>
            array_diff(array_keys($route), ['type', 'network', 'outboundTag', 'balancerTag']) !== []
        ));
        $routes[] = ['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => 'yboard-egress'];

        return (new Server())->forceFill($template->only([
            'type', 'host', 'protocol_settings', 'cert_config', 'machine_id', 'rate', 'rate_time_enable',
            'rate_time_ranges', 'route_ids',
        ]) + [
            'name' => $label . ' · ' . $resource->public_ip,
            'port' => (string) $ports[0],
            'server_port' => $ports[1],
            'tags' => [...array_values(array_diff($template->tags ?? [], ['yboard-exclusive', 'yboard-shared'])), $tag],
            'custom_outbounds' => $outbounds,
            'custom_routes' => $routes,
        ]);
    }

    private function activate(object $job, object $resource, Server $node): void
    {
        $order = $this->paidOrder($job);
        $user = $order->user()->firstOrFail();
        $this->bindExclusive($resource, $node, $user, $job->plan_id, $job->order_id);
        DB::table('ip_requests')->where('order_id', $job->order_id)
            ->update(['resource_id' => $resource->id, 'status' => 'active', 'updated_at' => now()]);
        DB::table('ip_fulfillment_jobs')->where('id', $job->id)->update([
            'status' => 'completed', 'last_error' => null,
            'meta' => json_encode(['resource_id' => $resource->id, 'node_id' => $node->id], JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    private function bindExclusive(object $resource, Server $node, User $user, int $planId, ?int $orderId = null): void
    {
        $expiry = Carbon::parse($resource->expires_at);
        if ($user->expired_at) {
            $expiry = $expiry->min(Carbon::createFromTimestamp($user->expired_at));
        }
        if ($expiry->isPast() || $user->banned
            || DB::table('ip_exit_links')->where('resource_id', $resource->id)->exists()
            || ($node->exists && DB::table('ip_exit_links')->where('node_id', $node->id)->exists())) {
            throw new \RuntimeException('节点或出口已分配、已到期或无法授权');
        }

        $node->forceFill(['show' => false, 'enabled' => true, 'group_ids' => []])->save();
        DB::table('ip_exit_links')->insert([
            'resource_id' => $resource->id, 'node_id' => $node->id, 'revision' => 1,
            'enabled' => true, 'expires_at' => $expiry, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $grants = DB::table('ip_subscription_grants');
        $grant = [
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'plan_id' => $planId,
            'resource_id' => $resource->id, 'status' => 'active', 'expires_at' => $expiry,
            'created_at' => now(), 'updated_at' => now(),
        ];
        if ($orderId === null) {
            $grants->insert($grant);
        } else {
            $grants->updateOrInsert(['order_id' => $orderId], $grant);
        }
        DB::table('ip_resources')->where('id', $resource->id)
            ->update(['user_id' => $user->id, 'status' => 'bound', 'updated_at' => now()]);
    }

    private function resourceFor(object $job, string $resourceId): object
    {
        $request = DB::table('ip_requests')->where('order_id', $job->order_id)->lockForUpdate()->first();
        $resource = DB::table('ip_resources')->where('id', $resourceId)->lockForUpdate()->first();
        if (!$request || $request->resource_id !== $resourceId || !$resource || $resource->user_id || !$resource->expires_at
            || !in_array($resource->status, ['available', 'reserved'], true)
            || ($resource->purchase_request_id && $resource->purchase_request_id !== $request->id)
            || ($request->country && strcasecmp($request->country, (string) $resource->country) !== 0)
            || ($request->city && strcasecmp($request->city, (string) $resource->city) !== 0)) {
            throw new \RuntimeException('出口不可用或不属于当前订单');
        }

        return $resource;
    }

    private function paidOrder(object $job): Order
    {
        $order = Order::findOrFail($job->order_id);
        if ((int) $order->status !== Order::STATUS_COMPLETED || !$order->paid_at
            || (int) $order->user_id !== (int) $job->user_id
            || (int) $order->plan_id !== (int) $job->plan_id) {
            throw new \RuntimeException('当前任务不属于已付款完成的订单');
        }

        return $order;
    }

    private function jobForUpdate(string $jobId): object
    {
        $job = DB::table('ip_fulfillment_jobs')->where('id', $jobId)->lockForUpdate()->first();
        if (!$job) {
            throw new \RuntimeException('履约任务不存在');
        }

        return $job;
    }

    private function lockMachine(Server $template): ?ServerMachine
    {
        return $template->machine_id === null
            ? null
            : ServerMachine::whereKey($template->machine_id)->lockForUpdate()->firstOrFail();
    }

    private function reservePorts(object $job, Server $template): ?array
    {
        $pool = $this->portPool($template);
        if (!$pool) {
            return null;
        }

        [$start, $end, $listen] = $pool;
        $this->lockMachine($template);
        $this->releaseFailedPorts($template);
        [$usedPublic, $usedListen] = $this->usedPorts($template, $job->id);
        $previous = (int) $job->ingress_port;
        if ($job->ingress_host === $template->host
            && ($job->ingress_machine_id === null ? null : (int) $job->ingress_machine_id) === $template->machine_id
            && $previous >= $start && $previous <= $end
            && (int) $job->ingress_server_port === $listen + $previous - $start
            && !isset($usedPublic[$previous]) && !isset($usedListen[$job->ingress_server_port])) {
            return [$previous, (int) $job->ingress_server_port];
        }

        $ports = $this->freePorts($pool, $usedPublic, $usedListen);
        if ($ports) {
            DB::table('ip_fulfillment_jobs')->where('id', $job->id)->update([
                'ingress_host' => $template->host, 'ingress_machine_id' => $template->machine_id,
                'ingress_port' => $ports[0], 'ingress_server_port' => $ports[1], 'updated_at' => now(),
            ]);
        }

        return $ports;
    }

    private function releaseFailedPorts(Server $template): void
    {
        DB::table('ip_fulfillment_jobs')->where('status', 'failed')->whereNotNull('ingress_port')
            ->where(fn ($query) => $query->where('ingress_host', $template->host)
                ->when($template->machine_id !== null, fn ($query) => $query->orWhere('ingress_machine_id', $template->machine_id)))
            ->whereNotIn('order_id', DB::table('ip_subscription_grants')->where('status', 'active')->whereNotNull('order_id')->select('order_id'))
            ->update([
                'ingress_host' => null, 'ingress_port' => null, 'ingress_server_port' => null,
                'ingress_machine_id' => null, 'updated_at' => now(),
            ]);
    }

    private function portPool(Server $template): ?array
    {
        [$start, $end] = $this->portRange($template->port);
        $listen = (int) $template->server_port;
        if ($start < 1 || $start > $end || $end > 65535 || $listen < 1 || $listen + $end - $start > 65535) {
            return null;
        }

        return [$start, $end, $listen];
    }

    private function freePorts(array $pool, array $usedPublic, array $usedListen): ?array
    {
        [$start, $end, $listen] = $pool;
        for ($public = $start; $public <= $end; $public++) {
            $server = $listen + $public - $start;
            if (!isset($usedPublic[$public]) && !isset($usedListen[$server])) {
                return [$public, $server];
            }
        }

        return null;
    }

    private function usedPorts(Server $template, ?string $jobId = null): array
    {
        $public = [];
        $listen = [];
        $jobs = DB::table('ip_fulfillment_jobs')->whereNotNull('ingress_port')
            ->when($jobId !== null, fn ($query) => $query->where('id', '<>', $jobId))
            ->where(function ($query) use ($template) {
                $query->where('ingress_host', $template->host);
                if ($template->machine_id !== null) {
                    $query->orWhere('ingress_machine_id', $template->machine_id);
                }
            })->get(['ingress_host', 'ingress_port', 'ingress_server_port']);
        foreach ($jobs as $job) {
            if ($job->ingress_host === $template->host || $job->ingress_host === null) {
                $public[$job->ingress_port] = true;
            }
            $listen[$job->ingress_server_port ?? $job->ingress_port] = true;
        }

        $nodes = Server::query()->where(function ($query) use ($template) {
            $query->where('host', $template->host);
            if ($template->machine_id !== null) {
                $query->orWhere('machine_id', $template->machine_id);
            }
        })->get(['id', 'enabled', 'host', 'port', 'server_port']);
        foreach ($nodes as $node) {
            if ($node->is($template) && !$node->enabled) {
                continue;
            }
            [$start, $end] = $this->portRange($node->port);
            $server = (int) $node->server_port;
            for ($offset = 0; $start > 0 && $offset <= $end - $start; $offset++) {
                if ($node->host === $template->host) {
                    $public[$start + $offset] = true;
                }
                $listen[$server + $offset] = true;
            }
        }

        return [$public, $listen];
    }

    private function portRange(string|int|null $value): array
    {
        if (!preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/D', (string) $value, $matches)) {
            return [0, 0];
        }

        $start = (int) $matches[1];
        $end = (int) ($matches[2] ?? $start);
        return $end <= 65535 ? [$start, $end] : [0, 0];
    }

    private function awaitResource(string $jobId, string $reason): void
    {
        DB::table('ip_fulfillment_jobs')->where('id', $jobId)->update([
            'status' => 'awaiting_resource', 'last_error' => $reason, 'updated_at' => now(),
        ]);
    }

    private function expire(): void
    {
        $ids = DB::table('ip_exit_links')->where('enabled', true)->where('expires_at', '<=', now())
            ->orderBy('expires_at')->limit(100)->pluck('resource_id');
        foreach ($ids as $resourceId) {
            DB::transaction(function () use ($resourceId) {
                DB::table('ip_resources')->where('id', $resourceId)->lockForUpdate()->first();
                $link = DB::table('ip_exit_links')->where('resource_id', $resourceId)
                    ->where('enabled', true)->where('expires_at', '<=', now())->lockForUpdate()->first();
                if (!$link) {
                    return;
                }
                DB::table('ip_exit_links')->where('resource_id', $resourceId)
                    ->update(['enabled' => false, 'updated_at' => now()]);
                DB::table('ip_subscription_grants')->where('resource_id', $resourceId)->where('status', 'active')
                    ->update(['status' => 'expired', 'updated_at' => now()]);
                DB::table('ip_resources')->where('id', $resourceId)->update(['status' => 'expired', 'updated_at' => now()]);
                DB::table('ip_requests')->where('resource_id', $resourceId)->where('status', 'active')
                    ->update(['status' => 'expired', 'updated_at' => now()]);
                $node = Server::find($link->node_id);
                if ($node && array_intersect(['yboard-exclusive', 'yboard-shared'], $node->tags ?? [])) {
                    $node->delete();
                    DB::table('ip_fulfillment_jobs')->where('status', 'completed')
                        ->whereIn('order_id', DB::table('ip_subscription_grants')->where('resource_id', $resourceId)->select('order_id'))
                        ->update([
                            'ingress_host' => null, 'ingress_port' => null, 'ingress_server_port' => null,
                            'ingress_machine_id' => null, 'updated_at' => now(),
                        ]);
                } elseif ($node) {
                    $node->enabled = false;
                    $node->save();
                }
            }, 3);
        }
    }
}
