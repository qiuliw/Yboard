<?php

namespace Tests\Unit\Services;

use App\Exceptions\ApiException;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\PlanFulfillmentSettings;
use Tests\TestCase;

class IpInventoryLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private string $machineId;
    private string $resourceId;
    private ServerMachine $ingress;
    private Plan $plan;
    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        foreach (glob(base_path('plugins/IpExits/database/migrations/*.php')) as $migration) {
            (require $migration)->up();
        }
        Plugin::create(['code' => 'ip_exits', 'name' => 'IP 管理', 'type' => 'feature', 'version' => '0.7.0', 'is_enabled' => true]);
        $this->app->forgetInstance(PluginManager::class);
        app(PluginManager::class)->initializeEnabledPlugins();

        $this->machineId = (string) Str::uuid();
        DB::table('ip_exit_machines')->insert([
            'id' => $this->machineId, 'name' => 'Stock machine', 'host' => '192.0.2.1', 'ssh_port' => 22,
            'setup_status' => 'online', 'last_seen_at' => now(), 'token_hash' => str_repeat('a', 64),
            'agent_status' => json_encode(['service_active' => true, 'listeners' => ['192.0.2.10']], JSON_THROW_ON_ERROR),
        ]);
        $provider = (string) Str::uuid();
        DB::table('ip_providers')->insert(['id' => $provider, 'kind' => 'self_hosted', 'name' => 'Fixture inventory']);
        $this->resourceId = (string) Str::uuid();
        DB::table('ip_resources')->insert([
            'id' => $this->resourceId, 'provider_id' => $provider, 'public_ip' => '192.0.2.10',
            'external_id' => 'fixture', 'country' => 'US', 'protocol' => 'socks5',
            'status' => 'available', 'expires_at' => now()->addMonths(4), 'egress_machine_id' => $this->machineId,
            'meta' => json_encode(['endpoint' => Crypt::encryptString(json_encode([
                'host' => '192.0.2.10', 'port' => 22999, 'username' => 'fixture', 'password' => 'fixture',
            ], JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR),
        ]);

        $this->ingress = ServerMachine::forceCreate([
            'name' => 'Test ingress', 'token' => Str::random(32), 'is_active' => true,
            'ip_ingress' => ['type' => 'trojan', 'host' => 'in.example.test', 'port' => '18510-18519'],
        ]);
        $policy = FulfillmentPolicy::create([
            'name' => 'Stock policy', 'machine_id' => $this->ingress->id, 'mode' => FulfillmentPolicy::AUTOMATIC,
            'source' => FulfillmentPolicy::RANDOM_INVENTORY, 'egress_machine_id' => $this->machineId,
        ]);
        $this->plan = Plan::create(['name' => 'Dedicated', 'transfer_enable' => 10, 'show' => true, 'sell' => true,
            'renew' => true, 'prices' => [Plan::PERIOD_MONTHLY => 10]]);
        app(PlanFulfillmentSettings::class)->save([$this->plan, [
            'ip_fulfillment_policy_id' => $policy->id, 'ip_countries' => [['code' => 'US'], ['code' => 'JP']],
        ]]);

        $this->buyer = User::create([
            'email' => 'buyer@example.test', 'password' => 'fixture', 'uuid' => (string) Str::uuid(),
            'token' => Str::random(32), 'balance' => 5000,
        ]);
    }

    public function test_stock_is_reserved_until_cancelled_and_same_exit_renews_and_returns_to_inventory(): void
    {
        $order = OrderService::createFromRequest($this->buyer, $this->plan, Plan::PERIOD_MONTHLY, options: ['ip_country' => 'US']);
        $this->assertDatabaseHas('ip_resources', ['id' => $this->resourceId, 'status' => 'reserved']);
        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertDatabaseHas('ip_requests', ['order_id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('ip_resources', ['id' => $this->resourceId, 'status' => 'available', 'purchase_request_id' => null]);

        $order = OrderService::createFromRequest($this->buyer, $this->plan, Plan::PERIOD_MONTHLY, options: ['ip_country' => 'US']);
        $this->assertTrue((new OrderService($order))->paid($order->trade_no));
        $service = app(FulfillmentService::class);
        $service->sweep();
        $nodeId = DB::table('ip_exit_links')->where('resource_id', $this->resourceId)->value('node_id');
        $original = DB::table('ip_subscription_grants')->where('resource_id', $this->resourceId)->firstOrFail();
        $this->assertDatabaseHas('ip_fulfillment_jobs', ['order_id' => $order->id, 'status' => 'completed']);
        $this->assertSame((int) $this->buyer->id, (int) $original->user_id);

        $this->buyer->refresh();
        $this->buyer->update(['u' => $this->buyer->transfer_enable]);
        $renewal = OrderService::createFromRequest($this->buyer, $this->plan, Plan::PERIOD_MONTHLY, options: ['ip_country' => 'US']);
        $this->assertTrue((new OrderService($renewal))->paid($renewal->trade_no));
        $service->sweep();
        $this->assertDatabaseHas('ip_requests', ['order_id' => $renewal->id, 'status' => 'active',
            'resource_id' => $this->resourceId, 'renewal_resource_id' => $this->resourceId]);
        $this->assertDatabaseCount('ip_subscription_grants', 1);
        $this->assertSame((int) $nodeId, (int) DB::table('ip_exit_links')->where('resource_id', $this->resourceId)->value('node_id'));
        $this->assertGreaterThan($original->expires_at, DB::table('ip_subscription_grants')->where('id', $original->id)->value('expires_at'));
        Http::assertNothingSent();

        DB::table('ip_exit_links')->where('resource_id', $this->resourceId)->update(['expires_at' => now()->subMinute()]);
        $service->sweep();
        $this->assertDatabaseMissing('v2_server', ['id' => $nodeId]);
        $this->assertDatabaseHas('ip_subscription_grants', ['id' => $original->id, 'status' => 'expired']);
        $this->assertDatabaseHas('ip_resources', ['id' => $this->resourceId, 'status' => 'available',
            'user_id' => null, 'purchase_request_id' => null]);
    }

    public function test_checkout_rejects_an_ip_with_too_little_lease_time(): void
    {
        DB::table('ip_resources')->where('id', $this->resourceId)->update(['expires_at' => now()->addDay()]);

        try {
            OrderService::createFromRequest($this->buyer, $this->plan, Plan::PERIOD_MONTHLY, options: ['ip_country' => 'US']);
            $this->fail('Short leases must not be sold as a full term');
        } catch (ApiException $exception) {
            $this->assertStringContainsString('租期足够', $exception->getMessage());
        }

        $this->assertDatabaseCount('v2_order', 0);
        $this->assertDatabaseHas('ip_resources', ['id' => $this->resourceId, 'status' => 'available']);
    }

    public function test_manual_assignment_uses_the_same_egress_health_check(): void
    {
        $this->buyer->update(['plan_id' => $this->plan->id, 'transfer_enable' => 1 << 30, 'expired_at' => now()->addMonth()->timestamp]);
        DB::table('ip_exit_machines')->where('id', $this->machineId)->update(['last_seen_at' => now()->subMinutes(5)]);

        try {
            app(FulfillmentService::class)->assignInventoryToUser($this->resourceId, $this->buyer->id, $this->ingress->id);
            $this->fail('An offline egress machine must not be assigned');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('不可用', $exception->getMessage());
        }

        $this->assertDatabaseCount('ip_subscription_grants', 0);
        $this->assertSame(0, Server::where('machine_id', $this->ingress->id)->count());
    }
}
