<?php

namespace Tests\Unit\Console;

use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Support\Setting;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class CheckExpiredCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        $this->app->forgetInstance(Setting::class);
        Cache::flush();
        admin_setting([
            'expiry_remove_enable' => 1,
            'expiry_grace_seconds' => 60,
        ]);
    }

    public function test_it_removes_expired_users_from_online_nodes_and_deduplicates(): void
    {
        $user = $this->createUser(time() - 3600, 2);
        $server = $this->createServer();

        Cache::put("node_ws_alive:{$server->id}", true);

        Redis::shouldReceive('publish')
            ->once()
            ->with('node:push', \Mockery::on(function (string $json) use ($server, $user): bool {
                $message = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                return $message === [
                    'node_id' => $server->id,
                    'event' => 'sync.user.delta',
                    'data' => ['action' => 'remove', 'users' => [['id' => $user->id]]],
                ];
            }))
            ->andReturn(1);

        $this->artisan('check:expired')
            ->expectsOutputToContain('1 notified')
            ->assertExitCode(0);

        $this->assertTrue(Cache::has($this->notifiedKey($user)));

        $this->artisan('check:expired')
            ->expectsOutputToContain('0 notified, 1 already notified')
            ->assertExitCode(0);
    }

    public function test_it_ignores_active_users_and_users_without_group(): void
    {
        $active = $this->createUser(time() + 3600, 2);
        $withoutGroup = $this->createUser(time() - 3600, null);

        $this->artisan('check:expired')->assertExitCode(0);

        $this->assertFalse(Cache::has($this->notifiedKey($active)));
        $this->assertFalse(Cache::has($this->notifiedKey($withoutGroup)));
    }

    public function test_it_retries_when_no_worker_receives_the_removal(): void
    {
        $user = $this->createUser(time() - 3600, 2);
        $server = $this->createServer();
        Cache::put("node_ws_alive:{$server->id}", true);
        Redis::shouldReceive('publish')->twice()->andReturn(0, 1);

        $this->artisan('check:expired')->expectsOutputToContain('retry later')->assertExitCode(0);
        $this->assertFalse(Cache::has($this->notifiedKey($user)));

        $this->artisan('check:expired')->expectsOutputToContain('1 notified')->assertExitCode(0);
        $this->assertTrue(Cache::has($this->notifiedKey($user)));
    }

    public function test_it_restores_a_user_who_renews_during_removal(): void
    {
        $user = $this->createUser(time() - 3600, 2);
        $plan = Plan::create(['name' => 'Monthly', 'group_id' => 2, 'transfer_enable' => 1]);
        $user->update(['plan_id' => $plan->id]);
        $server = $this->createServer();
        Cache::put("node_ws_alive:{$server->id}", true);

        $deltaActions = [];
        Redis::shouldReceive('publish')->twice()->andReturnUsing(
            function (string $channel, string $json) use ($user, &$deltaActions): int {
                $this->assertSame('node:push', $channel);
                $event = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($user->id, $event['data']['users'][0]['id']);
                $action = $event['data']['action'];
                $deltaActions[] = $action;
                if ($action === 'remove') {
                    User::whereKey($user->id)->update(['expired_at' => time() + 3600]);
                }

                return 1;
            }
        );

        $this->artisan('check:expired')->assertExitCode(0);
        $this->assertSame(['remove', 'add'], $deltaActions);
    }

    private function createUser(int $expiredAt, ?int $groupId): User
    {
        return User::query()->create([
            'email' => 'user' . uniqid() . '@example.com',
            'password' => password_hash('password', PASSWORD_DEFAULT),
            'uuid' => Helper::guid(true),
            'token' => Helper::guid(true),
            'group_id' => $groupId,
            'expired_at' => $expiredAt,
            'transfer_enable' => 1073741824,
            'u' => 0,
            'd' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function createServer(): Server
    {
        return Server::query()->create([
            'type' => 'vmess',
            'name' => 'test-node',
            'rate' => 1,
            'host' => '127.0.0.1',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => ['2'],
            'show' => true,
            'enabled' => true,
        ]);
    }

    private function notifiedKey(User $user): string
    {
        return 'expiry_removed:' . $user->id . ':' . $user->expired_at;
    }
}
