<?php

namespace Tests\Unit\Services;

use App\Exceptions\ApiException;
use App\Http\Controllers\V2\Admin\PlanController;
use App\Models\Order;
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
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Plugin\IpExits\Controllers\FulfillmentPolicyController;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Models\PlanOption;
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

    public function test_country_override_reserves_local_stock_while_other_countries_keep_the_default_policy(): void
    {
        $stock = FulfillmentPolicy::firstOrFail();
        $supplier = FulfillmentPolicy::create([
            'name' => 'Default procurement', 'mode' => FulfillmentPolicy::AUTOMATIC, 'machine_id' => $this->ingress->id,
            'source' => FulfillmentPolicy::PROCUREMENT, 'provider_id' => (string) Str::uuid(),
            'country' => 'HK', 'city' => 'Hong Kong', 'days' => 30,
        ]);
        $payload = [
            'id' => $this->plan->id, 'name' => $this->plan->name, 'transfer_enable' => 10, 'capacity_limit' => null, 'prices' => $this->plan->prices,
            'hooks' => ['ip_fulfillment_policy_id' => $supplier->id, 'ip_countries' => [
                ['code' => 'US', 'city' => 'Los Angeles', 'fulfillment_policy_id' => $stock->id],
                ['code' => 'JP', 'city' => 'Tokyo', 'prices' => ['monthly' => '12.50'], 'fulfillment_policy_id' => null],
            ]],
        ];
        $adminUrl = '/' . Route::getRoutes()->getByAction(PlanController::class . '@save')->uri();
        Sanctum::actingAs(new User(['is_admin' => true]));
        $this->postJson($adminUrl, $payload)->assertOk();
        $stored = PlanOption::findOrFail($this->plan->id);
        $this->assertSame($supplier->id, $stored->fulfillment_policy_id);
        $fetchUrl = '/' . Route::getRoutes()->getByAction(PlanController::class . '@fetch')->uri();
        $this->getJson($fetchUrl)->assertOk()
            ->assertJsonPath('data.0.hooks.ip_fulfillment_policy_id', $supplier->id)
            ->assertJsonPath('data.0.hooks.ip_countries.0.fulfillment_policy_id', $stock->id);
        $policies = app(FulfillmentPolicyController::class)->index()->getData(true)['data'];
        $this->assertSame('Stock machine', collect($policies)->firstWhere('id', $stock->id)['egress_name']);
        $this->assertSame(['code' => 'US', 'fulfillment_policy_id' => $stock->id], $stored->countries[0]);
        $this->assertArrayNotHasKey('fulfillment_policy_id', $stored->countries[1]);
        $this->getJson('/api/v1/guest/plan/fetch')->assertOk()
            ->assertJsonPath('data.0.ip_countries.0', ['code' => 'US', 'name' => '美国'])
            ->assertJsonPath('data.0.ip_countries.1.prices.month_price', 1250)
            ->assertJsonMissingPath('data.0.hooks');

        $invalid = $payload;
        $invalid['hooks']['ip_countries'][0]['fulfillment_policy_id'] = 99999;
        $this->postJson($adminUrl, $invalid)->assertStatus(422);
        $invalid = $payload;
        unset($invalid['hooks']['ip_countries'][1]['city']);
        $this->postJson($adminUrl, $invalid)->assertStatus(422);
        $this->assertSame($stored->countries, $stored->fresh()->countries);
        $this->assertSame(409, app(FulfillmentPolicyController::class)->delete($stock->id)->getStatusCode());

        $this->buyer->update(['balance' => 0]);
        Sanctum::actingAs($this->buyer);
        $checkout = function (string $country, int $forgedPolicy) {
            $response = $this->postJson('/api/v1/user/order/save', [
                'plan_id' => $this->plan->id, 'period' => 'month_price', 'ip_country' => $country,
                'fulfillment_policy_id' => $forgedPolicy,
            ])->assertOk();
            return Order::where('trade_no', $response->json('data'))->firstOrFail();
        };
        $japan = $checkout('JP', $stock->id);
        $this->assertEquals(1250, $japan->total_amount);
        $this->assertDatabaseHas('ip_requests', [
            'order_id' => $japan->id, 'policy_id' => $supplier->id, 'source' => 'procurement',
            'provider_id' => $supplier->provider_id, 'country' => 'JP', 'city' => 'Tokyo', 'resource_id' => null,
        ]);
        $this->assertTrue((new OrderService($japan))->cancel());

        $us = $checkout('US', $supplier->id);
        $this->assertEquals(1000, $us->total_amount);
        $this->assertDatabaseHas('ip_requests', [
            'order_id' => $us->id, 'policy_id' => $stock->id, 'source' => 'random_inventory',
            'egress_machine_id' => $this->machineId, 'resource_id' => $this->resourceId,
            'country' => 'US', 'city' => null, 'provider_id' => null,
        ]);
        $this->assertDatabaseHas('ip_resources', ['id' => $this->resourceId, 'status' => 'reserved']);

        // Changing the plan before payment must not reroute a reserved order.
        $payload['hooks']['ip_countries'][0]['fulfillment_policy_id'] = null;
        app(PlanFulfillmentSettings::class)->save([$this->plan, $payload['hooks']]);
        $this->assertTrue((new OrderService($us))->paid($us->trade_no));
        app(FulfillmentService::class)->sweep();
        $this->assertDatabaseHas('ip_fulfillment_jobs', ['order_id' => $us->id, 'status' => 'completed']);
        $this->assertDatabaseHas('ip_resources', ['id' => $this->resourceId, 'status' => 'bound', 'user_id' => $this->buyer->id]);
        $this->assertDatabaseCount('ip_jobs', 0);
        $grant = DB::table('ip_subscription_grants')->where('order_id', $us->id)->firstOrFail();
        $this->assertSame($this->buyer->fresh()->expired_at, strtotime($grant->expires_at));
        Http::assertNothingSent();
    }

    public function test_country_policy_bindings_count_each_plan_once_and_missing_overrides_never_fall_back(): void
    {
        $stock = FulfillmentPolicy::firstOrFail();
        $manual = FulfillmentPolicy::create(['name' => 'Other policy', 'mode' => FulfillmentPolicy::MANUAL]);
        app(PlanFulfillmentSettings::class)->save([$this->plan, [
            'ip_fulfillment_policy_id' => $manual->id,
            'ip_countries' => [
                ['code' => 'US', 'fulfillment_policy_id' => $stock->id],
                ['code' => 'CA', 'fulfillment_policy_id' => $stock->id],
                ['code' => 'JP', 'fulfillment_policy_id' => $manual->id],
            ],
        ]]);
        $this->assertSame(1, PlanOption::policyPlanCounts()[$stock->id]);
        $this->assertSame(1, PlanOption::policyPlanCounts()[$manual->id]);
        $stock->delete();
        try {
            OrderService::createFromRequest($this->buyer, $this->plan, Plan::PERIOD_MONTHLY, options: ['ip_country' => 'US']);
            $this->fail('A missing override must not use the default');
        } catch (ApiException $exception) {
            $this->assertStringContainsString('策略暂不可用', $exception->getMessage());
        }
        $this->assertDatabaseCount('v2_order', 0);
        $this->assertDatabaseCount('ip_requests', 0);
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
