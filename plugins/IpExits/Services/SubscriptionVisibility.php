<?php

namespace Plugin\IpExits\Services;

use App\Models\Server;
use App\Models\User;
use App\Protocols\ClashMeta;
use App\Support\AbstractProtocol;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

class SubscriptionVisibility
{
    private const LEGACY_PROTOCOL = 'Plugin\XsideExits\ManagedClashMeta';

    public function protocol(AbstractProtocol $protocol, array $parameters): AbstractProtocol
    {
        if ($protocol::class === self::LEGACY_PROTOCOL
            && collect($parameters['servers'])->contains(fn ($server) => in_array('yboard-exclusive', $server['tags'] ?? [], true))) {
            return new ClashMeta(...$parameters);
        }

        return $protocol;
    }

    public function includeSharedProxies($response, AbstractProtocol $protocol, array $parameters)
    {
        $shared = array_values(array_filter(
            $parameters['servers'],
            fn ($server) => in_array('yboard-shared', $server['tags'] ?? [], true),
        ));
        if ($protocol::class !== self::LEGACY_PROTOCOL || !$shared) {
            return $response;
        }

        $config = Yaml::parse($response->getContent());
        $native = new ClashMeta(...array_replace($parameters, ['servers' => $shared]));
        $names = array_column($shared, 'name');
        $present = array_column($config['proxies'] ?? [], 'name');
        $extra = array_values(array_filter(
            Yaml::parse($native->handle()->getContent())['proxies'] ?? [],
            fn ($proxy) => in_array($proxy['name'], $names, true) && !in_array($proxy['name'], $present, true),
        ));
        if (!$extra) {
            return $response;
        }
        $config['proxies'] = array_merge($config['proxies'] ?? [], $extra);
        foreach ($config['proxy-groups'] as &$group) {
            if (($group['name'] ?? null) === '默认线路') {
                $group['proxies'] = array_values(array_unique(array_merge($group['proxies'], array_column($extra, 'name'))));
                break;
            }
        }
        $response->setContent(Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));

        return $response;
    }

    public function servers(Collection $servers, User $user): Collection
    {
        $managed = DB::table('ip_exit_links as links')
            ->leftJoin('ip_resources as resources', 'links.resource_id', '=', 'resources.id')
            ->where(fn ($query) => $query->whereNull('resources.status')->orWhere('resources.status', '<>', 'shared')
                ->orWhere('links.enabled', false)->orWhere('links.expires_at', '<=', now()))
            ->pluck('links.node_id');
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
        $state = DB::table('ip_exit_links as links')
            ->leftJoin('ip_resources as resources', 'links.resource_id', '=', 'resources.id')
            ->where('links.node_id', $node->id)
            ->first(['resources.status', 'links.enabled', 'links.expires_at']);
        if (!$state) {
            return $users;
        }
        if ($state->status === 'shared') {
            return $node->enabled && $state->enabled && (!$state->expires_at || strtotime($state->expires_at) > time())
                ? $users : [];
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
