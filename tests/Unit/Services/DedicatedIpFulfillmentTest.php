<?php

namespace Tests\Unit\Services;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\IpExits\Controllers\AdminPageController;
use Plugin\IpExits\Controllers\FulfillmentController;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Models\PlanOption;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\ProcurementService;
use Plugin\IpExits\Services\WanzihkRequestException;
use Tests\TestCase;

class DedicatedIpFulfillmentTest extends TestCase
{
    use RefreshDatabase;

    public static function existingPortBindings(): array
    {
        return [
            'existing node without a machine' => [false, false],
            'existing node on the same machine' => [true, false],
            'manual policy' => [false, true],
            'successful purchase with unavailable credit lookup' => [false, false, true],
            'explicit retry after insufficient credit' => [false, false, false, true],
        ];
    }

    #[DataProvider('existingPortBindings')]
    public function test_payment_purchase_assignment_and_expiration_share_one_authorization(
        bool $hasMachine,
        bool $manual,
        bool $creditUnavailable = false,
        bool $retryCreditFailure = false,
    ): void
    {
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        Http::preventStrayRequests();
        foreach (['IpExits', 'RealName'] as $plugin) {
            foreach (glob(base_path("plugins/{$plugin}/database/migrations/*.php")) as $migration) {
                (require $migration)->up();
            }
        }

        Plugin::create([
            'code' => 'ip_exits', 'name' => 'IP 管理', 'type' => 'feature', 'version' => '0.7.0', 'is_enabled' => true,
        ]);
        Plugin::create([
            'code' => 'real_name', 'name' => 'real_name', 'type' => 'feature', 'version' => '0.1.0',
            'is_enabled' => true, 'config' => json_encode(['enabled' => true, 'force_on_exclusive' => true]),
        ]);
        $this->app->forgetInstance(PluginManager::class);
        app(PluginManager::class)->initializeEnabledPlugins();

        $buyer = $this->user();
        $buyer->update(['expired_at' => null]);
        $other = $this->user();
        $plan = Plan::create([
            'name' => 'Dedicated', 'transfer_enable' => 10, 'show' => true, 'sell' => true, 'capacity_limit' => null,
            'prices' => [Plan::PERIOD_MONTHLY => 10, Plan::PERIOD_RESET_TRAFFIC => 10],
        ]);
        $regular = Plan::create([
            'name' => 'Regular', 'transfer_enable' => 10, 'show' => true, 'sell' => true, 'capacity_limit' => null,
            'prices' => [Plan::PERIOD_MONTHLY => 10],
        ]);

        $machine = ServerMachine::forceCreate([
            'name' => 'Test machine', 'token' => Str::random(32), 'is_active' => true,
            'ip_ingress' => [
                'type' => 'trojan', 'host' => 'entrance.example.com',
                'port' => '18510-18519', 'rate' => 1, 'tags' => ['test-template'],
                'custom_routes' => [
                    ['type' => 'field', 'domain' => ['domain:example.net'], 'outboundTag' => 'direct'],
                    ['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => 'direct'],
                ],
            ],
        ]);
        Server::create([
            'name' => 'Existing node', 'type' => 'trojan', 'host' => $machine->ip_ingress['host'],
            'port' => '18510', 'server_port' => 19410, 'rate' => 1, 'machine_id' => $hasMachine ? $machine->id : null,
            'show' => false, 'enabled' => true,
        ]);
        $providerId = (string) Str::uuid();
        $otherProviderId = (string) Str::uuid();
        DB::table('ip_providers')->insert(['id' => $providerId, 'name' => 'Fixture', 'user_id' => 'fixture', 'token' => 'fixture']);
        DB::table('ip_providers')->insert(['id' => $otherProviderId, 'name' => 'Other', 'user_id' => 'other', 'token' => 'fixture']);
        $policy = FulfillmentPolicy::create([
            'name' => 'Fixture policy', 'machine_id' => $machine->id,
            'mode' => $manual ? FulfillmentPolicy::MANUAL : FulfillmentPolicy::AUTOMATIC,
            'provider_id' => $providerId, 'product' => 'broadcast', 'business' => 'policy-use',
            'country' => 'US', 'city' => 'Seattle', 'days' => 12,
        ]);
        PlanOption::create([
            'plan_id' => $plan->id, 'fulfillment_policy_id' => $policy->id,
        ]);

        $order = $this->createOrder($buyer, $plan, 'month_price');
        if ($manual) {
            $this->assertDatabaseMissing('ip_fulfillment_jobs', ['order_id' => $order->id]);
        } else {
            $this->assertDatabaseHas('ip_fulfillment_jobs', [
                'order_id' => $order->id, 'status' => 'awaiting_payment', 'ingress_port' => 18511,
            ]);
        }
        $this->assertDatabaseHas('ip_requests', ['order_id' => $order->id, 'status' => 'awaiting_payment',
            'provider_id' => $providerId, 'ingress_machine_id' => $machine->id]);
        Http::assertNothingSent();

        $regularOrder = $this->createOrder($other, $regular, 'month_price');
        PlanOption::create(['plan_id' => $regular->id, 'fulfillment_policy_id' => $policy->id]);
        $this->payOrder($other, $regularOrder);
        $this->assertDatabaseMissing('ip_fulfillment_jobs', ['order_id' => $regularOrder->id]);

        $before = ['Code' => 1000, 'Data' => ['Limit' => 4, 'Used' => 56]];
        $credits = Http::sequence()->push($before);
        $purchases = Http::sequence();
        if ($retryCreditFailure) {
            $credits->push($before)->push($before);
            $purchases->push(['Code' => WanzihkRequestException::INSUFFICIENT_CREDIT]);
        }
        Http::fake([
            'https://api.wanzihk.com/api/N1/OpenApiCredit' => $credits
                ->push(['Code' => 1000, 'Data' => ['Limit' => 1.5, 'Used' => 58.5]], $creditUnavailable ? 503 : 200),
            'https://api.wanzihk.com/api/N1/OpenApiPurchase' => $purchases->push([
                'Code' => 1000, 'NodeInfos' => [[
                    'proxy_id' => 101, 'proxy_address' => '192.0.2.10', 'port' => 1080,
                    'username' => 'fixture', 'password' => 'fixture', 'country_code' => 'US', 'city_name' => 'Seattle', 'proxy_status' => 1, 'expired_at_unix' => now()->addDays(45)->timestamp,
                ]],
            ]),
        ]);

        // The offer can change before payment without changing what this customer bought.
        $policy->update(['provider_id' => $otherProviderId, 'city' => 'Chicago', 'days' => 45]);
        PlanOption::whereKey($plan->id)->delete();
        $this->payOrder($buyer, $order);
        Http::assertNothingSent();
        $this->assertDatabaseHas('ip_fulfillment_jobs', ['order_id' => $order->id, 'status' => 'pending']);
        $this->assertDatabaseHas('ip_requests', [
            'order_id' => $order->id, 'status' => 'paid',
            'policy_id' => $policy->id, 'offer_id' => null, 'city' => 'Seattle',
            'provider_id' => $providerId,
        ]);

        $service = app(FulfillmentService::class);
        if ($retryCreditFailure) {
            $service->sweep();
            $service->sweep();
            Http::assertSentCount(3);
            $jobId = DB::table('ip_fulfillment_jobs')->where('order_id', $order->id)->value('id');
            $this->assertDatabaseHas('ip_fulfillment_jobs', ['id' => $jobId, 'status' => 'failed']);
            $this->assertSame(200, app(FulfillmentController::class)->retry($jobId)->getStatusCode());
        }
        if ($manual) {
            $service->sweep();
            $jobId = DB::table('ip_fulfillment_jobs')->where('order_id', $order->id)->value('id');
            $controller = app(FulfillmentController::class);
            $this->assertSame(409, $controller->provision($jobId)->getStatusCode());
            Http::assertNothingSent();
            $requestId = DB::table('ip_requests')->where('order_id', $order->id)->value('id');
            app(ProcurementService::class)->begin($requestId);
            $this->assertSame(200, $controller->provision($jobId)->getStatusCode());
        } else {
            $service->sweep();
        }
        $service->sweep();
        $this->assertDatabaseCount('ip_jobs', $retryCreditFailure ? 2 : 1);
        $this->assertDatabaseHas('ip_jobs', ['provider_id' => $providerId, 'status' => 'succeeded',
            'attempt' => $retryCreditFailure ? 2 : 1]);
        $operation = json_decode(DB::table('ip_jobs')->where('status', 'succeeded')->value('operation'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('broadcast', $operation['product']);
        $this->assertSame('policy-use', $operation['business']);
        $snapshots = $operation['channel_metadata']['credit_snapshots'];
        $this->assertSame('USD', $snapshots['before']['currency']);
        $this->assertSame(400, $snapshots['before']['balance_cents']);
        $this->assertSame(5600, $snapshots['before']['used_cents']);
        $this->assertSame($creditUnavailable ? null : 150, $snapshots['after']['balance_cents'] ?? null);
        $this->assertSame($creditUnavailable ? null : 5850, $snapshots['after']['used_cents'] ?? null);
        $this->assertNotEmpty($snapshots['after']['captured_at']);
        $requests = app(AdminPageController::class)->data()->getData(true)['data']['requests'];
        $this->assertSame($snapshots, collect($requests)->firstWhere('trade_no', $order->trade_no)['purchase']['channel_metadata']['credit_snapshots']);
        if ($retryCreditFailure) {
            $this->assertSame(WanzihkRequestException::INSUFFICIENT_CREDIT,
                collect($requests)->firstWhere('trade_no', $order->trade_no)['purchase']['previous_attempts'][0]['failure']['vendor_code']);
        }
        Http::assertSentCount($retryCreditFailure ? 6 : 3);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/OpenApiPurchase')
            && $request['UserId'] === 'fixture'
            && $request['city_name'] === 'Seattle'
            && $request['TimePeriod'] >= 28 && $request['TimePeriod'] <= 31
            && $request['proxies_type'] === 'Broadcast'
            && $request['purpose_web'] === 'policy-use');
        $this->assertDatabaseHas('ip_fulfillment_jobs', ['order_id' => $order->id, 'status' => 'completed']);
        $owned = Server::findOrFail(DB::table('ip_exit_links')->value('node_id'));
        $this->assertEquals([], $owned->group_ids);
        $this->assertSame($machine->ip_ingress['host'], $owned->host);
        $this->assertSame($machine->id, $owned->machine_id);
        $this->assertSame('18511', (string) $owned->port);
        $this->assertSame(18511, (int) $owned->server_port);
        $this->assertContains('test-template', $owned->tags);
        $this->assertCount(2, $owned->custom_routes);
        $this->assertSame(['domain:example.net'], $owned->custom_routes[0]['domain']);
        $this->assertSame('yboard-egress', $owned->custom_routes[1]['outboundTag']);
        $this->assertSame('192.0.2.10', $owned->custom_outbounds[0]['settings']['servers'][0]['address']);
        $this->assertSame([$buyer->id], \App\Services\ServerService::getAvailableUsers($owned)->pluck('id')->all());
        $subscription = \App\Services\ServerService::getAvailableServers($buyer);
        $this->assertSame([$owned->id], array_column($subscription, 'id'));
        $this->assertSame('192.0.2.10 · 独享', $subscription[0]['name']);
        $this->assertSame('独享 IP · 192.0.2.10', $owned->fresh()->name);
        $this->assertArrayNotHasKey('custom_outbounds', $subscription[0]);
        $this->assertEmpty(\App\Services\ServerService::getAvailableServers($other));
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/user/server/fetch')
            ->assertOk()
            ->assertJsonPath('data.0.id', $owned->id)
            ->assertJsonPath('data.0.name', '192.0.2.10 · 独享');
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/user/server/fetch')->assertOk()->assertJsonPath('data', []);
        $resetOrder = $this->createOrder($buyer->refresh(), $plan, 'reset_price');
        $this->payOrder($buyer, $resetOrder);
        $this->assertDatabaseMissing('ip_fulfillment_jobs', ['order_id' => $resetOrder->id]);
        Http::assertSentCount($retryCreditFailure ? 6 : 3);

        DB::table('ip_exit_links')->update(['expires_at' => now()->subMinute()]);
        $this->assertEmpty(\App\Services\ServerService::getAvailableUsers($owned));
        $this->assertEmpty(\App\Services\ServerService::getAvailableServers($buyer));
        $service->sweep();
        $this->assertDatabaseMissing('v2_server', ['id' => $owned->id]);
    }

    private function createOrder(User $user, Plan $plan, string $period): Order
    {
        $user->forceFill(['balance' => 1000])->save();
        Sanctum::actingAs($user);
        $response = $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => $period]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return Order::where('trade_no', $response->json('data'))->firstOrFail();
    }

    private function payOrder(User $user, Order $order): void
    {
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $order->trade_no])
            ->assertOk()
            ->assertJson(['type' => -1, 'data' => true]);
        $this->assertEquals(Order::STATUS_COMPLETED, $order->refresh()->status);
    }

    private function user(): User
    {
        return User::create([
            'email' => Str::random(12) . '@example.com', 'password' => 'fixture',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'transfer_enable' => 10737418240, 'expired_at' => now()->addDays(30)->timestamp,
        ]);
    }
}
