<?php

namespace Tests\Unit\Services;

use App\Models\Plan;
use App\Models\Plugin;
use App\Models\User;
use App\Services\Plugin\PluginManager;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Plugin\RealName\Models\Pending;
use Plugin\RealName\Services\RealNameService;
use Tests\TestCase;

class RealNameTrialTest extends TestCase
{
    use RefreshDatabase;

    public function test_trial_is_deferred_until_first_verification(): void
    {
        $trial = $this->configureTrial(true);
        $user = $this->createUser();
        $pending = $this->pendingFor($user);
        $this->assertNull($user->plan_id);
        $this->assertFalse(RealNameService::statusForUser($user->id)['verified']);

        $startedAt = time();
        RealNameService::completePending($pending);
        $user->refresh();
        $firstExpiry = $user->expired_at;

        $this->assertTrue(RealNameService::statusForUser($user->id)['verified']);
        $this->assertSame($trial->id, $user->plan_id);
        $this->assertSame($trial->group_id, $user->group_id);
        $this->assertEquals(10 * 1073741824, $user->transfer_enable);
        $this->assertGreaterThanOrEqual($startedAt + 7 * 86400, $firstExpiry);
        $this->assertLessThanOrEqual(time() + 7 * 86400, $firstExpiry);

        admin_setting(['try_out_hour' => 1]);
        RealNameService::completePending($pending);
        $this->assertSame($firstExpiry, $user->refresh()->expired_at);
    }

    public function test_existing_subscription_is_preserved_at_verification(): void
    {
        $this->configureTrial(true);
        $paid = Plan::create(['name' => 'Paid', 'group_id' => 2, 'transfer_enable' => 30]);
        $expires = time() + 30 * 86400;
        $user = $this->createUser(['plan_id' => $paid->id, 'expired_at' => $expires]);

        RealNameService::completePending($this->pendingFor($user));
        $user->refresh();

        $this->assertSame($paid->id, $user->plan_id);
        $this->assertSame($expires, $user->expired_at);
        $this->assertEquals(30 * 1073741824, $user->transfer_enable);
    }

    public function test_switch_off_keeps_registration_trial(): void
    {
        $trial = $this->configureTrial(false);
        $user = $this->createUser();
        $expires = $user->expired_at;
        $this->assertSame($trial->id, $user->plan_id);

        admin_setting(['try_out_hour' => 1]);
        RealNameService::completePending($this->pendingFor($user));
        $this->assertSame($expires, $user->refresh()->expired_at);
    }

    public function test_verification_succeeds_when_no_trial_plan_is_configured(): void
    {
        $this->configureTrial(true);
        admin_setting(['try_out_plan_id' => 0]);
        $user = $this->createUser();

        RealNameService::completePending($this->pendingFor($user));

        $this->assertTrue(RealNameService::statusForUser($user->id)['verified']);
        $this->assertNull($user->refresh()->plan_id);
    }

    private function configureTrial(bool $deferred): Plan
    {
        $plan = Plan::create(['name' => 'Trial', 'group_id' => 1, 'transfer_enable' => 10]);
        admin_setting(['try_out_plan_id' => $plan->id, 'try_out_hour' => 168]);

        $manager = app(PluginManager::class);
        $manager->install('real_name');
        Plugin::where('code', 'real_name')->update([
            'is_enabled' => true,
            'config' => json_encode(['enabled' => true, 'trial_on_verification' => $deferred]),
        ]);
        $this->app->forgetInstance(PluginManager::class);
        app(PluginManager::class)->initializeEnabledPlugins();

        return $plan;
    }

    private function createUser(array $data = []): User
    {
        $user = app(UserService::class)->createUser($data + ['email' => Str::random(12) . '@example.test']);
        $user->save();

        return $user->refresh();
    }

    private function pendingFor(User $user): Pending
    {
        return Pending::create([
            'verify_id' => Str::random(32),
            'panel_user_id' => $user->id,
            'oauth_state' => (string) Str::uuid(),
            'real_name' => 'Test account',
            'id_number_hash' => hash('sha256', 'fixture-' . $user->id),
            'id_number_mask' => 'fixture',
            'created_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);
    }
}
