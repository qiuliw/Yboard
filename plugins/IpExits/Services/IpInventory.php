<?php

namespace Plugin\IpExits\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class IpInventory
{
    public function available(string $id): object
    {
        $resource = $this->unallocated()->where('id', $id)->lockForUpdate()->first();
        if (!$resource || !$this->isReachable($resource)) {
            throw new RuntimeException('出口已分配、已到期或不可用');
        }

        return $resource;
    }

    public function pick(object $request): ?object
    {
        $machineId = $request->egress_machine_id;
        $listeners = $machineId ? $this->listeners($machineId) : [];
        if (!$listeners) {
            return null;
        }

        return $this->unallocated()
            ->where('egress_machine_id', $machineId)->whereIn('public_ip', $listeners)
            ->when($request->required_until, fn (Builder $query, string $until) => $query->where('expires_at', '>=', $until))
            ->when($request->country, fn (Builder $query, string $country) => $query->where('country', $country))
            ->inRandomOrder()->lockForUpdate()->first();
    }

    public function reserve(object $request, object $resource): void
    {
        DB::table('ip_resources')->where('id', $resource->id)->update([
            'status' => 'reserved', 'purchase_request_id' => $request->id, 'updated_at' => now(),
        ]);
        DB::table('ip_requests')->where('id', $request->id)->update(['resource_id' => $resource->id, 'updated_at' => now()]);
    }

    public function releaseReservation(object $request): void
    {
        $resource = DB::table('ip_resources')->where('id', $request->resource_id)
            ->where('status', 'reserved')->where('purchase_request_id', $request->id)
            ->whereNull('user_id')->lockForUpdate()->first();
        if (!$resource) {
            return;
        }

        DB::table('ip_resources')->where('id', $resource->id)->update([
            'status' => $this->hasLease($resource) ? 'available' : 'expired',
            'purchase_request_id' => null, 'updated_at' => now(),
        ]);
        DB::table('ip_requests')->where('id', $request->id)->update(['resource_id' => null, 'updated_at' => now()]);
    }

    public function hasLease(object $resource, ?string $until = null): bool
    {
        if (!$resource->expires_at) {
            return false;
        }
        $expiry = Carbon::parse($resource->expires_at);
        return $expiry->isFuture() && (!$until || $expiry->gte(Carbon::parse($until)));
    }

    public function isReachable(object $resource): bool
    {
        return !$resource->egress_machine_id || in_array($resource->public_ip, $this->listeners($resource->egress_machine_id), true);
    }

    private function unallocated(): Builder
    {
        return DB::table('ip_resources')->where('status', 'available')
            ->whereNull('user_id')->whereNull('purchase_request_id')->where('expires_at', '>', now())
            ->whereNotExists(fn (Builder $query) => $query->from('ip_exit_links')->whereColumn('resource_id', 'ip_resources.id'));
    }

    private function listeners(string $machineId): array
    {
        $status = DB::table('ip_exit_machines')->where('id', $machineId)->where('setup_status', 'online')
            ->where('last_seen_at', '>=', now()->subSeconds(90))->value('agent_status');
        $agent = json_decode($status ?? '{}', true);
        return !empty($agent['service_active']) ? ($agent['listeners'] ?? []) : [];
    }
}
