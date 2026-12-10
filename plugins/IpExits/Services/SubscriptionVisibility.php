<?php

namespace Plugin\IpExits\Services;

use App\Models\Server;
use App\Models\User;
use App\Protocols\ClashMeta;
use App\Support\AbstractProtocol;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SubscriptionVisibility
{
    public function protocol(AbstractProtocol $protocol, array $parameters): AbstractProtocol
    {
        if ($protocol::class === 'Plugin\XsideExits\ManagedClashMeta'
            && collect($parameters['servers'])->contains(fn ($server) => in_array('yboard-exclusive', $server['tags'] ?? [], true))) {
            return new ClashMeta(...$parameters);
        }

        return $protocol;
    }

    public function servers(Collection $servers, User $user): Collection
    {
        $managed = DB::table('ip_exit_links')->pluck('node_id');
        if ($managed->isEmpty()) {
            return $servers;
        }

        $shared = $servers->reject(fn (Server $node) => $managed->contains($node->id));
        if ($user->banned || $user->u + $user->d >= $user->transfer_enable
            || ($user->expired_at !== null && $user->expired_at <= time())) {
            return $shared;
        }

        $exclusive = Server::whereIn('id', $this->activeGrants()->where('g.user_id', $user->id)->select('l.node_id'))
            ->where('enabled', true)->orderBy('sort')->get()
            ->append(['last_check_at', 'last_push_at', 'online', 'is_online', 'available_status', 'cache_key', 'server_key'])
            ->makeHidden(['custom_outbounds', 'custom_routes']);

        return $shared->concat($exclusive);
    }

    public function userIds(?array $users, Server $node): ?array
    {
        if (!DB::table('ip_exit_links')->where('node_id', $node->id)->exists()) {
            return $users;
        }

        return $node->enabled ? $this->activeGrants()->where('l.node_id', $node->id)->pluck('g.user_id')->all() : [];
    }

    private function activeGrants(): \Illuminate\Database\Query\Builder
    {
        return DB::table('ip_subscription_grants as g')->join('ip_exit_links as l', 'l.resource_id', '=', 'g.resource_id')
            ->where('g.status', 'active')->where('l.enabled', true)
            ->where(fn ($q) => $q->whereNull('g.expires_at')->orWhere('g.expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('l.expires_at')->orWhere('l.expires_at', '>', now()));
    }
}
