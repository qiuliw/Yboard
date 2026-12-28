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
        $choice = PlanFulfillmentSettings::countryChoice($binding, $country);
        if ($choice !== null) {
            if (!$policy) {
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
        $ingress = $this->machineIngress($policy->machine_id);
        if (!$ingress) {
            throw new ApiException('独享 IP 暂不可购买，请稍后再试', 409);
        }

        $job = $this->jobAttributes($order, 'awaiting_payment');
        DB::table('ip_fulfillment_jobs')->insert($job);
        if (!$this->reservePort($this->jobForUpdate($job['id']), $ingress)) {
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
            'source' => $policy->source,
            'egress_machine_id' => $policy->egress_machine_id,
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
            $request = DB::table('ip_requests')->where('order_id', $job->order_id)->lockForUpdate()->first();
            $policy = $request?->policy_id ? FulfillmentPolicy::find($request->policy_id) : null;
            if (!$policy) {
                $this->awaitResource($jobId, '订单未关联履约策略');
                return null;
            }
            if ($automatic && $policy->mode !== FulfillmentPolicy::AUTOMATIC) {
                return null;
            }

            $ingress = $this->machineIngress($policy->machine_id);
            if (!in_array($request->status, ['paid', 'fulfilling'], true) || !$ingress) {
                $this->awaitResource($jobId, '请检查采购供应商、采购配置和履约策略');
                return null;
            }
            $random = ($request->source ?? $policy->source) === FulfillmentPolicy::RANDOM_INVENTORY && !$request->resource_id;
            if ($random && DB::table('ip_jobs')->where('request_id', $request->id)->exists()) {
                $this->awaitResource($jobId, '该订单已有采购记录，请先核对原采购结果');
                return null;
            }
            if (!$request->resource_id && !$random) {
                $purchase = ProcurementService::settingsFor($request, $policy);
                if (!$automatic || !$purchase['provider_id'] || !$purchase['city'] || !$purchase['days']) {
                    $this->awaitResource($jobId, '请先完成本单采购，或在履约策略中补齐采购配置');
                    return null;
                }
            }

            $port = $this->reservePort($job, $ingress);
            if (!$port) {
                $this->awaitResource($jobId, '接入服务器没有可用端口');
                return null;
            }

            if ($random) {
                $resource = $this->randomInventory($request->egress_machine_id ?? $policy->egress_machine_id, $request);
                if (!$resource) {
                    DB::table('ip_fulfillment_jobs')->where('id', $jobId)->update([
                        'ingress_host' => null, 'ingress_machine_id' => null,
                        'ingress_port' => null, 'ingress_server_port' => null,
                    ]);
                    $this->awaitResource($jobId, '所选出口机器没有符合地区要求的可用库存');
                    return null;
                }

                $node = $this->exitNode($ingress, $resource, $port, '独享 IP', 'yboard-exclusive');
                $this->activate($job, $resource, $node);
                return null;
            }

            return [$request, $ingress, $port];
        }, 3);
        if (!$prepared) {
            return;
        }

        [$request, $ingress, $port] = $prepared;
        if (!$request->resource_id) {
            app(ProcurementService::class)->begin($request->id);
            $request = DB::table('ip_requests')->where('id', $request->id)->first();
        }

        DB::transaction(function () use ($jobId, $request, $ingress, $port) {
            $job = $this->jobForUpdate($jobId);
            if ($job->status !== 'pending') {
                return;
            }

            $currentPolicy = FulfillmentPolicy::find($request->policy_id);
            $currentIngress = $this->machineIngress($currentPolicy?->machine_id);
            if (!$currentIngress || $currentIngress->getAttributes() !== $ingress->getAttributes()
                || $job->ingress_host !== $currentIngress->host || (int) $job->ingress_machine_id !== $currentIngress->machine_id
                || (int) $job->ingress_port !== $port || (int) $job->ingress_server_port !== $port) {
                throw new \RuntimeException('履约策略或端口已变更，请核对后重新分配');
            }
            [$usedPublic, $usedListen] = $this->usedPorts($currentIngress, $job->id);
            if (isset($usedPublic[$port]) || isset($usedListen[$port])) {
                throw new \RuntimeException('接入服务器的预留端口已被占用，请重新分配');
            }

            $resource = $this->resourceFor($job, $request->resource_id);
            $node = $this->exitNode($currentIngress, $resource, $port, '独享 IP', 'yboard-exclusive');
            $this->activate($job, $resource, $node);
        }, 3);
    }

    public function shareInventory(string $resourceId, int $machineId, int|array $groupIds): int
    {
        return DB::transaction(function () use ($resourceId, $machineId, $groupIds) {
            $resource = $this->availableInventory($resourceId);
            $groups = $this->sharedGroups((array) $groupIds);
            $node = $this->newSharedNode($resource, $machineId);
            $node->forceFill(['show' => true, 'enabled' => true, 'group_ids' => $groups])->save();
            DB::table('ip_exit_links')->insert([
                'resource_id' => $resourceId, 'node_id' => $node->id, 'revision' => 1,
                'enabled' => true, 'expires_at' => $resource->expires_at, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ip_resources')->where('id', $resourceId)->update(['status' => 'shared', 'updated_at' => now()]);

            return $node->id;
        }, 3);
    }

    public function assignInventoryToUser(string $resourceId, int $userId, int $machineId): int
    {
        return DB::transaction(function () use ($resourceId, $userId, $machineId) {
            $resource = $this->availableInventory($resourceId);
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            if (!$user->isAvailable()) {
                throw new \RuntimeException('该账号当前没有可用套餐');
            }

            [$ingress, $port] = $this->inventoryIngress($machineId);
            $node = $this->exitNode($ingress, $resource, $port, '独享 IP', 'yboard-exclusive');
            $this->bindExclusive($resource, $node, $user, $user->plan_id);

            return $node->id;
        }, 3);
    }

    private function randomInventory(?string $machineId, object $request): ?object
    {
        $machine = $machineId ? DB::table('ip_exit_machines')->where('id', $machineId)
            ->where('setup_status', 'online')->where('last_seen_at', '>=', now()->subSeconds(90))->first() : null;
        $agent = json_decode($machine?->agent_status ?? '{}', true);
        if (empty($agent['service_active']) || empty($agent['listeners'])) {
            return null;
        }

        return DB::table('ip_resources')
            ->where('egress_machine_id', $machineId)
            ->whereIn('public_ip', $agent['listeners'])
            ->where('status', 'available')
            ->whereNull('user_id')->whereNull('purchase_request_id')
            ->where('expires_at', '>', now())
            ->when($request->country, fn ($query, $country) => $query->where('country', $country))
            ->when($request->city, fn ($query, $city) => $query->where('city', $city))
            ->whereNotExists(fn ($query) => $query->from('ip_exit_links')->whereColumn('resource_id', 'ip_resources.id'))
            ->inRandomOrder()->lockForUpdate()->first();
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

    public function updateSharedInventory(string $resourceId, int $nodeId, int $revision, ?int $machineId, array $groupIds): int
    {
        return DB::transaction(function () use ($resourceId, $nodeId, $revision, $machineId, $groupIds) {
            [$resource, $link] = $this->sharedInventoryState($resourceId, $nodeId, $revision);
            if (!$resource->expires_at || Carbon::parse($resource->expires_at)->isPast()) {
                throw new \RuntimeException('出口已到期');
            }
            $groups = $this->sharedGroups($groupIds);
            $node = Server::whereKey($link->node_id)->lockForUpdate()->first();
            if ($node && !in_array('yboard-shared', $node->tags ?? [], true)) {
                throw new \RuntimeException('节点归属已变更，请核对库存');
            }
            if (!$node && $machineId === null) {
                throw new \RuntimeException('当前节点已删除，请选择接入服务器');
            }

            $changes = ['revision' => $link->revision + 1, 'updated_at' => now()];
            if ($machineId !== null && (!$node || (int) $node->machine_id !== $machineId)) {
                $replacement = $this->newSharedNode($resource, $machineId);
                if ($node) {
                    $attributes = $replacement->only(array_keys($replacement->getAttributes()));
                    unset($attributes['name']);
                    $node->forceFill($attributes);
                } else {
                    $node = $replacement->forceFill(['show' => true, 'enabled' => true]);
                }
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

    private function inventoryIngress(int $machineId): array
    {
        $ingress = $this->machineIngress($machineId);
        if (!$ingress || !($pool = $this->portPool($ingress))) {
            throw new \RuntimeException('请为启用的接入服务器配置端口池');
        }
        $this->releaseFailedPorts($ingress);
        $port = $this->freePort($pool, ...$this->usedPorts($ingress));
        if (!$port) {
            throw new \RuntimeException('接入服务器没有可用端口');
        }

        return [$ingress, $port];
    }

    private function newSharedNode(object $resource, int $machineId): Server
    {
        [$ingress, $port] = $this->inventoryIngress($machineId);
        $country = PlanFulfillmentSettings::COUNTRY_NAMES[$resource->country] ?? $resource->country;

        return $this->exitNode($ingress, $resource, $port, $country ? "$country · 共享 IP" : '共享 IP', 'yboard-shared');
    }

    private function exitNode(Server $ingress, object $resource, int $port, string $label, string $tag): Server
    {
        $endpoint = json_decode(Crypt::decryptString(json_decode($resource->meta, true, flags: JSON_THROW_ON_ERROR)['endpoint']),
            true, flags: JSON_THROW_ON_ERROR);
        $server = ['address' => $endpoint['host'], 'port' => $endpoint['port']];
        if ($endpoint['username'] !== '' || $endpoint['password'] !== '') {
            $server['users'] = [['user' => $endpoint['username'], 'pass' => $endpoint['password']]];
        }

        $outbounds = array_values(array_filter($ingress->custom_outbounds ?? [],
            fn (array $outbound) => ($outbound['tag'] ?? null) !== 'yboard-egress'));
        $outbounds[] = [
            'tag' => 'yboard-egress',
            'protocol' => 'socks',
            'settings' => ['servers' => [$server]],
        ];
        $routes = array_values(array_filter($ingress->custom_routes ?? [], fn (array $route) =>
            array_diff(array_keys($route), ['type', 'network', 'outboundTag', 'balancerTag']) !== []
        ));
        $routes[] = ['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => 'yboard-egress'];

        return (new Server())->forceFill($ingress->only([
            'type', 'host', 'protocol_settings', 'cert_config', 'machine_id', 'rate', 'rate_time_enable',
            'rate_time_ranges', 'route_ids',
        ]) + [
            'name' => $label . ' · ' . $resource->public_ip,
            'port' => (string) $port,
            'server_port' => $port,
            'tags' => [...array_values(array_diff($ingress->tags ?? [], ['yboard-exclusive', 'yboard-shared'])), $tag],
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
            'meta' => json_encode(array_replace(json_decode($job->meta ?? '{}', true, flags: JSON_THROW_ON_ERROR), [
                'resource_id' => $resource->id, 'node_id' => $node->id,
            ]), JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    private function bindExclusive(object $resource, Server $node, User $user, int $planId, ?int $orderId = null): void
    {
        $expiry = Carbon::parse($resource->expires_at);
        if ($user->expired_at) {
            $expiry = $expiry->min(Carbon::createFromTimestamp($user->expired_at, config('app.timezone')));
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

    private function machineIngress(?int $machineId): ?Server
    {
        $machine = $machineId ? ServerMachine::whereKey($machineId)->lockForUpdate()->first() : null;
        if (!$machine?->is_active || !$machine->ip_ingress) {
            return null;
        }

        $profile = $machine->ip_ingress;
        unset($profile['server_port']);

        return (new Server())->forceFill(['type' => $profile['type'], 'machine_id' => $machine->id]
            + $profile + ['rate' => 1, 'rate_time_enable' => false]);
    }

    private function reservePort(object $job, Server $ingress): ?int
    {
        $pool = $this->portPool($ingress);
        if (!$pool) {
            return null;
        }

        [$start, $end] = $pool;
        $this->releaseFailedPorts($ingress);
        [$usedPublic, $usedListen] = $this->usedPorts($ingress, $job->id);
        $previous = (int) $job->ingress_port;
        if ($job->ingress_host === $ingress->host
            && ($job->ingress_machine_id === null ? null : (int) $job->ingress_machine_id) === $ingress->machine_id
            && $previous >= $start && $previous <= $end
            && (int) $job->ingress_server_port === $previous
            && !isset($usedPublic[$previous]) && !isset($usedListen[$previous])) {
            return $previous;
        }

        $port = $this->freePort($pool, $usedPublic, $usedListen);
        if ($port) {
            DB::table('ip_fulfillment_jobs')->where('id', $job->id)->update([
                'ingress_host' => $ingress->host, 'ingress_machine_id' => $ingress->machine_id,
                'ingress_port' => $port, 'ingress_server_port' => $port, 'updated_at' => now(),
            ]);
        }

        return $port;
    }

    private function releaseFailedPorts(Server $ingress): void
    {
        DB::table('ip_fulfillment_jobs')->where('status', 'failed')->whereNotNull('ingress_port')
            ->where(fn ($query) => $query->where('ingress_host', $ingress->host)
                ->when($ingress->machine_id !== null, fn ($query) => $query->orWhere('ingress_machine_id', $ingress->machine_id)))
            ->whereNotIn('order_id', DB::table('ip_subscription_grants')->where('status', 'active')->whereNotNull('order_id')->select('order_id'))
            ->update([
                'ingress_host' => null, 'ingress_port' => null, 'ingress_server_port' => null,
                'ingress_machine_id' => null, 'updated_at' => now(),
            ]);
    }

    private function portPool(Server $ingress): ?array
    {
        [$start, $end] = $this->portRange($ingress->port);
        if ($start < 1 || $start > $end || $end > 65535) {
            return null;
        }

        return [$start, $end];
    }

    private function freePort(array $pool, array $usedPublic, array $usedListen): ?int
    {
        [$start, $end] = $pool;
        for ($port = $start; $port <= $end; $port++) {
            if (!isset($usedPublic[$port]) && !isset($usedListen[$port])) {
                return $port;
            }
        }

        return null;
    }

    private function usedPorts(Server $ingress, ?string $jobId = null): array
    {
        $public = [];
        $listen = [];
        $jobs = DB::table('ip_fulfillment_jobs')->whereNotNull('ingress_port')
            ->when($jobId !== null, fn ($query) => $query->where('id', '<>', $jobId))
            ->where(function ($query) use ($ingress) {
                $query->where('ingress_host', $ingress->host);
                if ($ingress->machine_id !== null) {
                    $query->orWhere('ingress_machine_id', $ingress->machine_id);
                }
            })->get(['ingress_host', 'ingress_machine_id', 'ingress_port', 'ingress_server_port']);
        foreach ($jobs as $job) {
            if ($job->ingress_host === $ingress->host || $job->ingress_host === null) {
                $public[$job->ingress_port] = true;
            }
            if ($job->ingress_machine_id === null || (int) $job->ingress_machine_id === $ingress->machine_id) {
                $listen[$job->ingress_server_port ?? $job->ingress_port] = true;
            }
        }

        $nodes = Server::query()->where(function ($query) use ($ingress) {
            $query->where('host', $ingress->host);
            if ($ingress->machine_id !== null) {
                $query->orWhere('machine_id', $ingress->machine_id);
            }
        })->get(['id', 'enabled', 'host', 'port', 'server_port', 'machine_id', 'tags']);
        foreach ($nodes as $node) {
            if (!$node->enabled && in_array('yboard-retired-ingress-template', $node->tags ?? [], true)) {
                continue;
            }
            [$start, $end] = $this->portRange($node->port);
            $server = (int) $node->server_port;
            for ($offset = 0; $start > 0 && $offset <= $end - $start; $offset++) {
                if ($node->host === $ingress->host) {
                    $public[$start + $offset] = true;
                }
                if ($node->machine_id === null || $node->machine_id === $ingress->machine_id) {
                    $listen[$server + $offset] = true;
                }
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
