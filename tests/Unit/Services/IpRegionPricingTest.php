<?php

namespace Tests\Unit\Services;

use App\Http\Controllers\V2\Admin\PlanController;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Plugin\IpExits\Models\FulfillmentPolicy;
use Plugin\IpExits\Plugin;
use Tests\TestCase;

class IpRegionPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_configured_region_price_is_published_and_charged_before_discounts(): void
    {
        foreach (glob(base_path('plugins/IpExits/database/migrations/*.php')) as $migration) {
            (require $migration)->up();
        }
        (new Plugin('ip_exits'))->boot();

        $plan = Plan::create([
            'name' => 'Dedicated', 'transfer_enable' => 10, 'show' => true, 'sell' => true, 'capacity_limit' => null,
            'prices' => ['monthly' => 48, 'quarterly' => 120],
        ]);
        $server = Server::create([
            'name' => 'Entry', 'type' => 'trojan', 'host' => 'entry.example.test',
            'port' => '18522-18525', 'server_port' => 19522, 'rate' => 1,
        ]);
        $policy = FulfillmentPolicy::create([
            'name' => 'Manual IP', 'mode' => FulfillmentPolicy::MANUAL, 'server_id' => $server->id,
        ]);
        $payload = [
            'id' => $plan->id, 'name' => $plan->name, 'transfer_enable' => 10, 'prices' => $plan->prices,
            'hooks' => ['ip_fulfillment_policy_id' => $policy->id, 'ip_countries' => [
                ['code' => 'JP', 'city' => 'Tokyo', 'prices' => ['monthly' => '60.50']],
                ['code' => 'HK', 'city' => 'Hong Kong'],
            ]],
        ];
        $adminUrl = '/' . Route::getRoutes()->getByAction(PlanController::class . '@save')->uri();
        Sanctum::actingAs(new User(['is_admin' => true]));
        $this->postJson($adminUrl, $payload)->assertOk();

        $invalid = $payload;
        $invalid['hooks']['ip_countries'][0]['prices']['monthly'] = '-50';
        $this->postJson($adminUrl, $invalid)->assertStatus(422);

        $this->getJson('/api/v1/guest/plan/fetch')->assertOk()
            ->assertJsonPath('data.0.month_price', 4800)
            ->assertJsonPath('data.0.ip_countries.0.prices.month_price', 6050)
            ->assertJsonMissingPath('data.0.ip_countries.0.city')
            ->assertJsonMissingPath('data.0.ip_countries.1.prices');

        $coupon = Coupon::create([
            'name' => 'Test discount', 'code' => 'test-10-percent', 'type' => 2, 'value' => 10, 'show' => true,
            'started_at' => now()->subDay()->timestamp, 'ended_at' => now()->addDay()->timestamp,
        ]);
        $cases = [
            [null, 'month_price', 0, 0],
            ['XX', 'month_price', 0, 0],
            ['JP', 'month_price', 5445, 605],
            ['HK', 'month_price', 4320, 480],
            ['JP', 'quarter_price', 10800, 1200],
        ];
        foreach ($cases as [$country, $period, $amount, $discount]) {
            $buyer = User::create([
                'email' => Str::uuid() . '@example.test', 'password' => 'fixture',
                'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            ]);
            Sanctum::actingAs($buyer);
            $response = $this->postJson('/api/v1/user/order/save', [
                'plan_id' => $plan->id, 'ip_country' => $country, 'period' => $period, 'coupon_code' => $coupon->code,
                'total_amount' => 1,
            ]);
            if ($country === null || $country === 'XX') {
                $response->assertStatus(422);
                $this->assertDatabaseMissing('v2_order', ['user_id' => $buyer->id]);
                continue;
            }
            $order = Order::where('trade_no', $response->assertOk()->json('data'))->firstOrFail();
            $this->assertEquals($amount, $order->total_amount);
            $this->assertEquals($discount, $order->discount_amount);
            $this->assertDatabaseHas('ip_requests', ['order_id' => $order->id, 'country' => $country]);
        }
    }
}
