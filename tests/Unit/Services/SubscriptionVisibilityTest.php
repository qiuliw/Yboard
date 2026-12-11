<?php

namespace Tests\Unit\Services;

use App\Protocols\ClashMeta;
use App\Protocols\SingBox;
use Plugin\IpExits\Services\SubscriptionVisibility;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class SubscriptionVisibilityTest extends TestCase
{
    private const SHARED = '共享节点';

    private const PRIVATE = '独享节点';

    private function servers(): array
    {
        return [
            ['name' => self::SHARED, 'type' => 'shadowsocks'],
            ['name' => self::PRIVATE, 'type' => 'shadowsocks', 'tags' => ['yboard-exclusive']],
        ];
    }

    public function test_clash_keeps_template_group_order_and_visibility(): void
    {
        $root = ['name' => 'waf', 'type' => 'select', 'proxies' => ['自动选择', '故障转移', 'DIRECT', self::SHARED]];
        $automatic = ['name' => '自动选择', 'type' => 'url-test', 'interval' => 300, 'proxies' => [self::SHARED]];
        $fallback = ['name' => '故障转移', 'type' => 'fallback', 'hidden' => false, 'proxies' => [self::SHARED]];
        $hidden = ['name' => '辅助组', 'type' => 'select', 'hidden' => true, 'proxies' => [self::SHARED]];
        $groups = [$root, $automatic, $fallback, $hidden];
        $servers = $this->servers();
        $config = ['proxies' => $servers, 'proxy-groups' => $groups, 'rules' => ['MATCH,waf']];
        $groups = array_map(fn ($group) => array_replace($group, [
            'proxies' => [...$group['proxies'], self::PRIVATE],
        ]), $groups);
        $rendered = array_replace($config, ['proxy-groups' => $groups]);

        $service = new SubscriptionVisibility();
        $ordinary = response(Yaml::dump($config));
        $this->assertSame($ordinary->getContent(), $service->includeManagedGroups(
            $ordinary, new ClashMeta([], [$servers[0]]), ['servers' => [$servers[0]]]
        )->getContent());

        $result = $service->includeManagedGroups(
            response(Yaml::dump($rendered)), new ClashMeta([], $servers), ['servers' => $servers]
        );
        $root['proxies'][] = self::PRIVATE;
        $config['proxy-groups'] = [$root, $automatic, $fallback, $hidden];
        $this->assertSame($config, Yaml::parse($result->getContent()));
    }

    public function test_sing_box_keeps_the_template_default_selection(): void
    {
        $servers = $this->servers();
        $root = [
            'tag' => '节点选择', 'type' => 'selector', 'default' => '自动选择',
            'outbounds' => ['自动选择', self::SHARED, self::PRIVATE],
        ];
        $automatic = ['tag' => '自动选择', 'type' => 'urltest', 'outbounds' => [self::SHARED, self::PRIVATE]];
        $proxies = [
            ['tag' => self::SHARED, 'type' => 'shadowsocks'],
            ['tag' => self::PRIVATE, 'type' => 'shadowsocks'],
        ];
        $config = ['outbounds' => [$root, $automatic, ...$proxies], 'route' => ['final' => '节点选择']];

        $result = (new SubscriptionVisibility())->includeManagedGroups(
            response()->json($config), new SingBox([], $servers), ['servers' => $servers]
        );
        $expected = [$root, $automatic, ...$proxies];
        $expected[1]['outbounds'] = [self::SHARED];
        $this->assertSame(['outbounds' => $expected, 'route' => $config['route']], $result->getData(true));
    }

    public function test_clash_keeps_a_usable_fallback_for_an_exclusive_only_subscription(): void
    {
        $servers = [$this->servers()[1]];
        $root = ['name' => 'waf', 'type' => 'select', 'proxies' => ['自动选择']];
        $automatic = ['name' => '自动选择', 'type' => 'url-test', 'proxies' => [self::PRIVATE]];
        $config = ['proxies' => $servers, 'proxy-groups' => [$root, $automatic], 'rules' => ['MATCH,waf']];

        $result = (new SubscriptionVisibility())->includeManagedGroups(
            response(Yaml::dump($config)), new ClashMeta([], $servers), ['servers' => $servers]
        );
        $root['proxies'][] = self::PRIVATE;
        $config['proxy-groups'] = [$root, $automatic];
        $this->assertSame($config, Yaml::parse($result->getContent()));
    }
}
