<?php

namespace Plugin\IpExits\Services;

use App\Models\Server;
use App\Models\User;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Support\AbstractProtocol;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

class SubscriptionVisibility
{
    private const LEGACY_PROTOCOL = 'Plugin\XsideExits\ManagedClashMeta';
    private const SHARED = '默认线路';
    private const EXCLUSIVE = '独享 IP';

    public function useNativeTemplate(AbstractProtocol $protocol, array $parameters): AbstractProtocol
    {
        return $protocol::class === self::LEGACY_PROTOCOL ? new ClashMeta(...$parameters) : $protocol;
    }

    public function includeManagedGroups($response, AbstractProtocol $protocol, array $parameters)
    {
        $clashFormat = $protocol instanceof ClashMeta || $protocol instanceof Clash || $protocol instanceof Stash;
        if (!$clashFormat && !$protocol instanceof SingBox) {
            return $response;
        }
        $servers = collect($parameters['servers']);
        $legacyIds = [];
        if (class_exists(self::LEGACY_PROTOCOL)) {
            $legacyIds = Server::whereKey($servers->pluck('id')->filter()->all())->get(['id', 'tags'])
                ->filter(fn (Server $node) => ($node->tags[0] ?? null) === 'xside' && ($node->tags[3] ?? null) === 'exclusive')
                ->modelKeys();
        }
        $exclusive = $servers->filter(fn ($server) =>
            in_array('yboard-exclusive', $server['tags'] ?? [], true) || in_array($server['id'] ?? null, $legacyIds, true)
        )->pluck('name')->all();
        if (!$exclusive) {
            return $response;
        }
        if ($protocol instanceof SingBox) {
            $config = $response->getData(true);
            $outbounds = $config['outbounds'] ?? [];
            $proxyTags = array_column(array_filter($outbounds, fn ($outbound) =>
                !in_array($outbound['type'], ['selector', 'urltest', 'direct', 'dns', 'block'], true)), 'tag');
            $names = array_intersect($exclusive, $proxyTags);
            $root = $config['route']['final'] ?? null;
            $config['outbounds'] = $this->switchGroups($outbounds, $names, $proxyTags, 'tag', 'outbounds', 'selector', $root);

            return $response->setData($config);
        }
        $config = Yaml::parse($response->getContent());
        $groups = $config['proxy-groups'] ?? [];
        $present = array_column($config['proxies'] ?? [], 'name');
        $catchAll = collect($config['rules'] ?? [])->first(fn ($rule) => str_starts_with($rule, 'MATCH,'));
        $root = $catchAll ? explode(',', $catchAll, 2)[1] : null;
        $config['proxy-groups'] = $this->switchGroups($groups, array_intersect($exclusive, $present), $present, 'name', 'proxies', 'select', $root);
        if ($config['proxy-groups'] !== $groups) {
            $response->setContent(Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));
        }

        return $response;
    }

    private function switchGroups(
        array $groups,
        array $exclusive,
        array $proxyNames,
        string $key,
        string $members,
        string $selector,
        ?string $root = null,
    ): array {
        if (!$exclusive) {
            return $groups;
        }
        $groupsByName = array_column($groups, null, $key);
        $rootGroup = $root && isset($groupsByName[$root]) ? $groupsByName[$root] : collect($groups)->firstWhere('type', $selector);
        if (!$rootGroup || ($rootGroup['type'] ?? null) !== $selector || $rootGroup[$key] === self::EXCLUSIVE) {
            return $groups;
        }
        $root = $rootGroup[$key];
        $shared = $root === self::SHARED ? '共享线路' : self::SHARED;
        $privateMembers = [...$exclusive, self::EXCLUSIVE];
        $sharedNodes = array_values(array_diff($proxyNames, $exclusive));
        $sharedMembers = array_values(array_diff($rootGroup[$members] ?? [], $privateMembers));

        foreach ($groupsByName as $name => &$group) {
            if ($name === $root || $name === self::EXCLUSIVE || !isset($group[$members])) {
                continue;
            }
            $remaining = array_values(array_diff($group[$members], $privateMembers));
            if ($remaining === $group[$members]) {
                continue;
            }
            $group[$members] = $remaining ?: ($sharedNodes ?: [self::EXCLUSIVE]);
            if (isset($group['default']) && !in_array($group['default'], $group[$members], true)) {
                unset($group['default']);
            }
        }
        unset($group);

        $choices = [];
        if ($sharedNodes) {
            if (isset($groupsByName[$shared])) {
                $choices = array_values(array_unique([$shared, ...$sharedMembers]));
            } else {
                $sharedGroup = $rootGroup;
                $sharedGroup[$key] = $shared;
                $sharedGroup[$members] = $sharedMembers ?: $sharedNodes;
                if (isset($sharedGroup['default']) && !in_array($sharedGroup['default'], $sharedGroup[$members], true)) {
                    unset($sharedGroup['default']);
                }
                $groupsByName[$shared] = $sharedGroup;
                $choices = [$shared];
            }
        }
        $groupsByName[self::EXCLUSIVE] = [$key => self::EXCLUSIVE, 'type' => $selector, $members => array_values(array_unique($exclusive))];
        $rootGroup[$members] = [...$choices, self::EXCLUSIVE];
        if ($selector === 'select') {
            $rootGroup['hidden'] = false;
            $visible = [$root, $shared, self::EXCLUSIVE];
            foreach ($groupsByName as $name => &$group) {
                $group['hidden'] = !in_array($name, $visible, true);
            }
            unset($group);
        } else {
            $rootGroup['default'] = $rootGroup[$members][0];
        }
        $groupsByName[$root] = $rootGroup;

        return array_values($groupsByName);
    }

    public function servers(Collection $servers, User $user): Collection
    {
        foreach ($servers as $node) {
            if (in_array('yboard-shared', $node->tags ?? [], true)) {
                $node->makeHidden(['custom_outbounds', 'custom_routes']);
            }
        }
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
