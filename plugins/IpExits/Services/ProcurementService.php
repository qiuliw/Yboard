<?php

namespace Plugin\IpExits\Services;

use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Plugin\IpExits\Models\FulfillmentPolicy;

class ProcurementService
{
    public const MAX_RENTAL_DAYS = 366;
    public const PROVIDER_TYPES = ['wanzihk' => 'Wanzihk'];

    public static function settingsFor(object $request, ?FulfillmentPolicy $policy): array
    {
        $hasOtherCountry = $request->country && strcasecmp($request->country, (string) $policy?->country) !== 0;
        $snapshot = !empty($request->fulfillment_mode);
        $settings = [
            'provider_id' => $request->provider_id ?? ($snapshot ? null : $policy?->provider_id),
            'product' => $request->product ?? ($snapshot ? null : $policy?->product),
            'business' => $request->business ?? ($snapshot ? null : $policy?->business),
            'country' => $request->country ?? ($snapshot ? null : $policy?->country),
            'city' => $request->city ?? ($snapshot || $hasOtherCountry ? null : $policy?->city),
            'days' => $request->days ?? ($snapshot ? null : $policy?->days),
        ];
        if ($settings['days'] && !empty($request->required_until)) {
            $seconds = Carbon::parse($request->required_until)->timestamp - time();
            $settings['days'] = max((int) $settings['days'], (int) ceil($seconds / 86400));
        }

        return $settings;
    }

    public function latestAttempt(string $requestId): ?object
    {
        return DB::table('ip_jobs')->where('request_id', $requestId)
            ->orderByDesc('attempt')->latest('created_at')->orderByDesc('id')->first();
    }

    public function canRetry(object $attempt): bool
    {
        return in_array($attempt->status, ['failed', 'unknown'], true)
            && (json_decode($attempt->result ?? '{}', true)['vendor_code'] ?? null) === WanzihkRequestException::INSUFFICIENT_CREDIT;
    }

    public function begin(string $requestId, ?string $retryAttemptId = null): ?string
    {
        [$job, $purchase, $provider] = DB::transaction(function () use ($requestId, $retryAttemptId) {
            $request = $this->paidRequest($requestId);
            $previous = $this->latestAttempt($requestId);
            if ($previous) {
                if ($previous->status === 'succeeded' && $request->resource_id) {
                    return [$previous->id, null, null];
                }
                if ($previous->status === 'running' && Carbon::parse($previous->updated_at)->gt(now()->subMinutes(2))) {
                    return [null, null, null];
                }
                $meta = DB::table('ip_fulfillment_jobs')->where('order_id', $request->order_id)->value('meta');
                $authorized = $retryAttemptId ?? (json_decode($meta ?? '{}', true)['purchase_retry_id'] ?? null);
                if (!$this->canRetry($previous)) {
                    throw new \RuntimeException('原采购结果需核对，请关联已购资源后继续');
                }
                if ($authorized !== $previous->id) {
                    throw new \RuntimeException('供应商已明确拒绝采购，请处理额度后重试');
                }
            }

            if ($request->resource_id || $request->renewal_resource_id) {
                throw new \RuntimeException('该订单已有指定出口，无需再次采购');
            }
            $policy = $request->policy_id ? FulfillmentPolicy::find($request->policy_id) : null;
            if (!$policy && !$request->fulfillment_mode) {
                throw new \RuntimeException('订单未关联履约策略');
            }
            if (($request->source ?? $policy?->source) === FulfillmentPolicy::RANDOM_INVENTORY) {
                throw new \RuntimeException('该履约策略使用库存随机分配。');
            }
            $purchase = self::settingsFor($request, $policy);
            if (!$purchase['provider_id'] || !in_array($purchase['product'], ['native', 'broadcast'], true)
                || trim((string) $purchase['business']) === '' || trim((string) $purchase['city']) === '' || !$purchase['days']) {
                throw new \RuntimeException('请在履约策略中配置供应商、采购产品、城市和租期');
            }
            if ($purchase['days'] > self::MAX_RENTAL_DAYS) {
                throw new \RuntimeException('本单所需租期超出采购渠道配置范围，请人工核对');
            }
            $provider = $this->provider($purchase['provider_id'], lock: true);

            $job = (string) Str::uuid();
            DB::table('ip_jobs')->insert([
                'id' => $job,
                'request_id' => $requestId,
                'purchase_key' => $previous ? $job : $requestId,
                'attempt' => $previous ? (int) $previous->attempt + 1 : 1,
                'provider_id' => $provider->id,
                'operation' => json_encode($purchase, JSON_THROW_ON_ERROR),
                'status' => 'running',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('ip_requests')->where('id', $requestId)->update($purchase + [
                'status' => 'fulfilling', 'updated_at' => now(),
            ]);

            return [$job, $purchase, $provider];
        });

        if (!$provider) {
            return $job;
        }

        $providerId = $provider->id;
        $this->performPurchase($job, $purchase, $provider, function (array $node) use ($requestId, $providerId, $job) {
            DB::transaction(function () use ($requestId, $providerId, $node, $job) {
                $request = $this->paidRequest($requestId);
                if ($request->resource_id || !DB::table('ip_jobs')->where('id', $job)->where('status', 'running')->exists()) {
                    throw new \RuntimeException('采购任务已处理，请核对供应商记录');
                }
                $this->provider($providerId, lock: true);
                $this->assertLocation($request, $node['country'], $node['city']);
                $id = $this->storeResource($providerId, $node, $requestId);
                $this->completePurchase($requestId, $job, $id);
            });
        });

        return $job;
    }

    public function buyForInventory(string $jobId, array $purchase): string
    {
        $purchase += ['country' => null];
        $providerId = $purchase['provider_id'];
        $purchase['days'] = (int) $purchase['days'];
        $provider = DB::transaction(function () use ($jobId, $providerId, $purchase) {
            $provider = $this->provider($providerId, lock: true);
            $previous = DB::table('ip_jobs')->where('id', $jobId)->lockForUpdate()->first();
            if ($previous) {
                $operation = json_decode($previous->operation ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                if ($previous->request_id === null && $previous->provider_id === $providerId
                    && ($operation['purchase'] ?? null) == $purchase && $previous->status === 'succeeded') {
                    return null;
                }

                throw new \RuntimeException('原采购已提交，请检查采购记录和供应商库存');
            }

            DB::table('ip_jobs')->insert([
                'id' => $jobId, 'request_id' => null, 'provider_id' => $providerId,
                'operation' => json_encode(['purchase' => $purchase], JSON_THROW_ON_ERROR),
                'status' => 'running', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $provider;
        });
        if ($provider) {
            $this->performPurchase($jobId, $purchase, $provider, function (array $node) use ($providerId, $purchase, $jobId) {
                DB::transaction(function () use ($providerId, $purchase, $node, $jobId) {
                    $this->provider($providerId, lock: true);
                    $this->assertLocation((object) $purchase, $node['country'], $node['city']);
                    $id = $this->storeResource($providerId, $node);
                    if (!DB::table('ip_resources')->where('id', $id)->where('status', 'available')
                        ->whereNull('user_id')->whereNull('purchase_request_id')->exists()) {
                        throw new \RuntimeException('供应商返回的 IP 已分配');
                    }

                    $this->recordPurchaseResult($jobId, $id);
                });
            });
        }

        return $jobId;
    }

    private function performPurchase(string $job, array $purchase, object $provider, callable $complete): void
    {
        $client = WanzihkClient::fromProvider($provider);
        $channelMetadata = ['credit_snapshots' => ['before' => $this->creditSnapshot($client, $job)]];
        $this->saveChannelMetadata($job, $channelMetadata);

        try {
            $nodes = $client->purchase(
                $purchase['product'], $purchase['business'], $purchase['city'], (int) $purchase['days']
            );
            if (count($nodes) !== 1) {
                throw new \RuntimeException('供应商返回数量与订单不一致');
            }
            $node = $this->normalizeNode(reset($nodes));
            if ($node['status'] !== 'available') {
                throw new \RuntimeException('供应商返回的 IP 已停用或已到期');
            }

            $complete($node);
        } catch (\Throwable $e) {
            $rejected = $e instanceof WanzihkRequestException
                && $e->vendorCode === WanzihkRequestException::INSUFFICIENT_CREDIT;
            $failure = match (true) {
                $e instanceof WanzihkRequestException => array_filter([
                    'message' => $e->getMessage(),
                    'vendor_code' => $e->vendorCode,
                    'http_status' => $e->httpStatus,
                ], static fn ($value) => $value !== null),
                $e::class === \RuntimeException::class => ['message' => $e->getMessage()],
                default => ['message' => '采购结果处理失败，请核对供应商库存和服务日志'],
            };
            DB::table('ip_jobs')->where('id', $job)->where('status', 'running')->update([
                'status' => $rejected ? 'failed' : 'unknown',
                'result' => json_encode($failure, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'updated_at' => now(),
            ]);
            Log::warning('IP procurement did not complete', ['job_id' => $job, 'error_type' => $e::class] + $failure);
            throw new \RuntimeException(
                $rejected ? $failure['message'] : '采购处理失败，供应商结果尚未确认',
                previous: $e,
            );
        } finally {
            $channelMetadata['credit_snapshots']['after'] = $this->creditSnapshot($client, $job);
            $this->saveChannelMetadata($job, $channelMetadata);
        }
    }

    private function creditSnapshot(WanzihkClient $client, string $job): array
    {
        try {
            $credit = $client->credit();
        } catch (\Throwable $e) {
            Log::warning('IP procurement channel credit lookup failed', ['job_id' => $job, 'error_type' => $e::class]);
            $credit = [];
        }

        return $credit + ['captured_at' => now()->toIso8601String()];
    }

    private function saveChannelMetadata(string $job, array $metadata): void
    {
        try {
            DB::table('ip_jobs')->where('id', $job)->update(['operation->channel_metadata' => $metadata]);
        } catch (\Throwable $e) {
            Log::warning('Could not save IP procurement channel metadata', ['job_id' => $job, 'error_type' => $e::class]);
        }
    }

    public function resolve(string $requestId, string $resourceId): void
    {
        DB::transaction(function () use ($requestId, $resourceId) {
            $request = $this->paidRequest($requestId);
            $job = $this->latestAttempt($requestId);
            if (!$job || ($job->status !== 'unknown'
                && !($job->status === 'running' && Carbon::parse($job->updated_at)->lt(now()->subMinutes(2))))) {
                throw new \RuntimeException('当前订单没有待核对的采购任务');
            }

            $resource = DB::table('ip_resources')->where('id', $resourceId)->lockForUpdate()->first();
            if (!$resource || $resource->provider_id !== $job->provider_id || $resource->status !== 'available'
                || $resource->user_id || $resource->purchase_request_id || !$resource->expires_at
                || Carbon::parse($resource->expires_at)->isPast()) {
                throw new \RuntimeException('请选择本供应商同步到库存的有效出口');
            }

            $this->assertLocation($request, $resource->country, $resource->city);
            DB::table('ip_resources')->where('id', $resourceId)->update([
                'purchase_request_id' => $requestId, 'status' => 'reserved', 'updated_at' => now(),
            ]);
            $this->completePurchase($requestId, $job->id, $resourceId);
        });
    }

    public function sync(string $providerId, string $product = 'native'): array
    {
        $nodes = array_map($this->normalizeNode(...), WanzihkClient::fromProvider($this->provider($providerId))->syncList($product));
        DB::transaction(function () use ($providerId, $nodes) {
            $this->provider($providerId, lock: true);
            foreach ($nodes as $node) {
                $this->storeResource($providerId, $node);
            }
        });

        return ['imported' => count($nodes), 'total' => count($nodes)];
    }

    private function paidRequest(string $id): object
    {
        $request = DB::table('ip_requests')->where('id', $id)->lockForUpdate()->first();
        if (!$request || !in_array($request->status, ['paid', 'fulfilling'], true)
            || !Order::whereKey($request->order_id)->where('user_id', $request->user_id)
                ->where('status', Order::STATUS_COMPLETED)->where('paid_at', '>', 0)->exists()) {
            throw new \RuntimeException('请等待订单付款并完成面板开通');
        }

        return $request;
    }

    private function provider(string $id, bool $lock = false): object
    {
        $query = DB::table('ip_providers')->where('id', $id)->where('enabled', true)->where('kind', 'wanzihk');
        $provider = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$provider || !$provider->user_id || !$provider->token) {
            throw new \RuntimeException('供应商账户未配置或未启用');
        }

        return $provider;
    }

    private function assertLocation(object $request, ?string $country, ?string $city): void
    {
        if (($request->country && strcasecmp($request->country, (string) $country) !== 0)
            || ($request->city && strcasecmp($request->city, (string) $city) !== 0)) {
            throw new \RuntimeException('采购出口的地区与订单不一致');
        }
    }

    private function normalizeNode(mixed $raw): array
    {
        $address = $raw['proxy_address'] ?? '';
        $externalId = filter_var($raw['proxy_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $port = filter_var($raw['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $expires = filter_var($raw['expired_at_unix'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!filter_var($address, FILTER_VALIDATE_IP) || !$externalId || !$port || !$expires
            || !is_string($raw['username'] ?? null) || !is_string($raw['password'] ?? null)) {
            throw new \RuntimeException('供应商出口的地址、凭据或有效期不完整');
        }

        $expiresAt = Carbon::createFromTimestamp($expires, config('app.timezone'));

        return [
            'external_id' => (string) $externalId,
            'public_ip' => $address,
            'country' => $raw['country_code'] ?? null,
            'city' => $raw['city_name'] ?? null,
            'protocol' => 'socks5',
            'expires_at' => $expiresAt,
            'status' => (int) ($raw['proxy_status'] ?? 0) === 1 && empty($raw['expired']) && $expiresAt->isFuture()
                ? 'available' : 'unavailable',
            'meta' => json_encode(['endpoint' => Crypt::encryptString(json_encode([
                'host' => $address, 'port' => $port, 'username' => $raw['username'], 'password' => $raw['password'],
            ], JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR),
        ];
    }

    private function storeResource(string $providerId, array $node, ?string $requestId = null): string
    {
        $existing = DB::table('ip_resources')->where('provider_id', $providerId)
            ->where('external_id', $node['external_id'])->lockForUpdate()->first();
        if ($existing && ($existing->user_id || $existing->purchase_request_id || $existing->status === 'shared')) {
            if ($requestId !== null) {
                throw new \RuntimeException('该出口已分配或保留给其他订单');
            }

            if ($existing->public_ip === $node['public_ip']) {
                $this->refreshLease($existing, $node['expires_at']);
            }

            return $existing->id;
        }

        $id = $existing->id ?? (string) Str::uuid();
        if ($requestId !== null) {
            $node['purchase_request_id'] = $requestId;
            $node['status'] = 'reserved';
        }

        DB::table('ip_resources')->updateOrInsert(['id' => $id], $node + [
            'provider_id' => $providerId, 'created_at' => $existing->created_at ?? now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function refreshLease(object $resource, Carbon $expiresAt): void
    {
        DB::table('ip_resources')->where('id', $resource->id)->update(['expires_at' => $expiresAt, 'updated_at' => now()]);

        $link = DB::table('ip_exit_links')->where('resource_id', $resource->id)->where('enabled', true)->lockForUpdate()->first();
        if (!$link) {
            return;
        }

        $until = $expiresAt;
        if ($resource->status === 'bound') {
            $paidUntil = DB::table('ip_subscription_grants')->where('resource_id', $resource->id)
                ->where('status', 'active')->max('expires_at');
            if ($paidUntil) {
                $until = $expiresAt->min(Carbon::parse($paidUntil));
            }
        }
        if ($link->expires_at !== $until->toDateTimeString()) {
            DB::table('ip_exit_links')->where('resource_id', $resource->id)
                ->update(['expires_at' => $until, 'revision' => $link->revision + 1, 'updated_at' => now()]);
        }
    }

    private function completePurchase(string $requestId, string $job, string $resource): void
    {
        DB::table('ip_requests')->where('id', $requestId)->update([
            'resource_id' => $resource, 'status' => 'fulfilling', 'updated_at' => now(),
        ]);
        $this->recordPurchaseResult($job, $resource);
    }

    private function recordPurchaseResult(string $job, string $resource): void
    {
        DB::table('ip_jobs')->where('id', $job)->update([
            'status' => 'succeeded', 'result' => json_encode(['resource_id' => $resource]), 'updated_at' => now(),
        ]);
    }
}
