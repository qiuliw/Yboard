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
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

class SubscriptionVisibility
{
    private const LEGACY_PROTOCOL = 'Plugin\XsideExits\ManagedClashMeta';
    private const COUNTRY_GROUP_SETTING = 'yboard-country-groups';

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
        $countryRouting = $protocol instanceof ClashMeta
            && str_contains($response->getContent(), self::COUNTRY_GROUP_SETTING . ':');
        if (!$exclusive && !$countryRouting) {
            return $response;
        }
        if ($protocol instanceof SingBox) {
            $config = $response->getData(true);
            $outbounds = $config['outbounds'] ?? [];
            $proxyTags = array_column(array_filter($outbounds, fn ($outbound) =>
                !in_array($outbound['type'], ['selector', 'urltest', 'direct', 'dns', 'block'], true)), 'tag');
            $names = array_intersect($exclusive, $proxyTags);
            $root = $config['route']['final'] ?? null;
            $config['outbounds'] = $this->appendExclusiveNodes($outbounds, $names, $proxyTags, 'tag', 'outbounds', 'selector', $root);

            return $response->setData($config);
        }
        $config = Yaml::parse($response->getContent());
        $groups = $config['proxy-groups'] ?? [];
        $present = array_column($config['proxies'] ?? [], 'name');
        $catchAll = collect($config['rules'] ?? [])->first(fn ($rule) => str_starts_with($rule, 'MATCH,'));
        $root = $catchAll ? explode(',', $catchAll, 2)[1] : null;
        $config['proxy-groups'] = $this->appendExclusiveNodes($groups, array_intersect($exclusive, $present), $present, 'name', 'proxies', 'select', $root);
        if ($countryRouting) {
            $automatic = $config[self::COUNTRY_GROUP_SETTING] ?? null;
            unset($config[self::COUNTRY_GROUP_SETTING]);
            if (is_string($automatic) && $root !== null) {
                $config['proxy-groups'] = $this->appendCountryGroups($config['proxy-groups'], $servers, $present, $exclusive, $root, $automatic);
                $config = $this->hideAutomaticGroups($config, $root, $automatic);
            }
        }
        if ($config['proxy-groups'] !== $groups || $countryRouting) {
            $response->setContent(Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE));
        }

        return $response;
    }

    private function appendCountryGroups(array $groups, Collection $servers, array $present, array $exclusive, string $root, string $automatic): array
    {
        $byName = array_column($groups, null, 'name');
        if (($byName[$root]['type'] ?? null) !== 'select' || ($byName[$automatic]['type'] ?? null) !== 'url-test') {
            return $groups;
        }
        $auto = $byName[$automatic];
        $eligible = array_diff(array_intersect($auto['proxies'], $present), $exclusive);
        $nodeIds = $servers->whereIn('name', $eligible)->pluck('id', 'name')->filter();
        if ($nodeIds->isEmpty()) {
            return $groups;
        }
        $countries = DB::table('ip_exit_links as links')
            ->join('ip_resources as resources', 'links.resource_id', '=', 'resources.id')
            ->whereIn('links.node_id', $nodeIds->values())->where('links.enabled', true)
            ->where('resources.status', 'shared')->pluck('resources.country', 'links.node_id');
        $members = [];
        foreach ($nodeIds as $name => $id) {
            $code = strtoupper((string) $countries->get($id));
            $country = PlanFulfillmentSettings::COUNTRY_NAMES[$code] ?? $code;
            if (!preg_match('/^[A-Z]{2}$/D', $code) || isset($byName[$country]) || in_array($country, $present, true)) {
                continue;
            }
            $members[$country][] = $name;
        }
        $rootMembers = $byName[$root]['proxies'];
        $firstNode = array_key_first(array_intersect($rootMembers, $present));
        array_splice($rootMembers, $firstNode ?? count($rootMembers), 0, array_keys($members));
        $byName[$root]['proxies'] = $rootMembers;
        foreach ($members as $country => $nodes) {
            $byName[$country] = [
                'name' => $country,
                'type' => 'select',
                'proxies' => $nodes,
                'default-selected' => $nodes[array_rand($nodes)],
            ];
        }

        return array_values($byName);
    }

    private function hideAutomaticGroups(array $config, string $root, string $automatic): array
    {
        $groups = array_column($config['proxy-groups'], null, 'name');
        if (($groups[$root]['type'] ?? null) !== 'select') {
            return $config;
        }

        $hidden = [];
        foreach ([$automatic => 'url-test', '故障转移' => 'fallback'] as $name => $type) {
            if (($groups[$name]['type'] ?? null) === $type) {
                $hidden[] = $name;
            }
        }
        if (!$hidden) {
            return $config;
        }

        $rootGroup = $groups[$root];
        $choices = $rootGroup['proxies'] ?? [];
        $oldDefault = $rootGroup['default-selected'] ?? ($choices[0] ?? null);
        $visible = array_values(array_diff($choices, $hidden)) ?: ['REJECT'];
        if (in_array($oldDefault, $hidden, true)) {
            $preferred = array_values(array_diff($visible, ['DIRECT']))[0] ?? $visible[0];
            $rootGroup['default-selected'] = $preferred;
            $visible = [$preferred, ...array_values(array_diff($visible, [$preferred]))];
        }
        $rootGroup['proxies'] = $visible;
        $groups[$root] = $rootGroup;

        foreach ($hidden as $name) {
            $remaining = $groups;
            unset($remaining[$name]);
            $otherConfig = array_replace($config, ['proxy-groups' => array_values($remaining)]);
            // Keep the definition hidden if any other configuration still refers to it.
            if (str_contains(json_encode($otherConfig, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), $name)) {
                $groups[$name]['hidden'] = true;
            } else {
                unset($groups[$name]);
            }
        }

        $config['proxy-groups'] = array_values($groups);

        return $config;
    }

    private function appendExclusiveNodes(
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
        if (!$rootGroup || ($rootGroup['type'] ?? null) !== $selector) {
            return $groups;
        }
        $root = $rootGroup[$key];
        $exclusive = array_values(array_unique($exclusive));
        $sharedNodes = array_values(array_diff($proxyNames, $exclusive));

        foreach ($groupsByName as $name => &$group) {
            if ($name === $root || !isset($group[$members])) {
                continue;
            }
            $remaining = array_values(array_diff($group[$members], $exclusive));
            if ($remaining === $group[$members]) {
                continue;
            }
            $group[$members] = $remaining ?: ($sharedNodes ?: [$exclusive[0]]);
            if (isset($group['default']) && !in_array($group['default'], $group[$members], true)) {
                unset($group['default']);
            }
        }
        unset($group);

        $rootGroup[$members] = array_values(array_unique([...($rootGroup[$members] ?? []), ...$exclusive]));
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

        foreach ($exclusive as $node) {
            $node->name = Str::finish(Str::chopStart($node->name, '独享 IP · '), ' · 独享');
        }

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
