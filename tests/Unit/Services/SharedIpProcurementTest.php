<?php

namespace Tests\Unit\Services;

use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Plugin\IpExits\Plugin;
use Plugin\IpExits\Services\FulfillmentService;
use Plugin\IpExits\Services\ProcurementService;
use Tests\TestCase;

class SharedIpProcurementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        Http::preventStrayRequests();
        foreach (glob(base_path('plugins/IpExits/database/migrations/*.php')) as $migration) {
            (require $migration)->up();
        }
        (new Plugin('ip_exits'))->boot();
        require base_path('plugins/IpExits/routes/api.php');
    }

    public function test_inventory_purchase_can_be_published_to_one_shared_group(): void
    {
        Sanctum::actingAs(new User(['is_admin' => true]));
        $providerId = $this->provider();
        $exit = [
            'proxy_id' => 101, 'proxy_address' => '192.0.2.10', 'port' => 1080,
            'username' => 'fixture', 'password' => 'fixture', 'country_code' => 'JP',
            'city_name' => 'Tokyo', 'proxy_status' => 1, 'expired_at_unix' => now()->addDays(30)->timestamp,
        ];
        Http::fake([
            'https://api.wanzihk.com/api/N1/OpenApiCredit' => Http::response(['Code' => 1000, 'Data' => ['Limit' => 4, 'Used' => 56]]),
            'https://api.wanzihk.com/api/N1/OpenApiPurchase' => Http::response(['Code' => 1000, 'NodeInfos' => [$exit]]),
            'https://api.wanzihk.com/api/N1/OpenApiList' => Http::response(['Code' => 1000, 'Data' => ['count' => 1, 'results' => [$exit]]]),
        ]);

        $purchaseId = (string) Str::uuid();
        $payload = $this->payload($providerId, $purchaseId);
        $this->postJson('/api/v1/ip-exits/inventory/purchase', $payload)->assertOk();
        $this->postJson('/api/v1/ip-exits/inventory/purchase', $payload)->assertOk();
        Http::assertSentCount(3);
        $this->assertDatabaseHas('ip_jobs', ['id' => $purchaseId, 'request_id' => null, 'status' => 'succeeded']);
        $this->assertDatabaseCount('ip_requests', 0);
        $resource = DB::table('ip_resources')->first();
        $this->assertSame('available', $resource->status);

        $machine = ServerMachine::forceCreate([
            'name' => 'Entry server', 'token' => Str::random(32), 'is_active' => true,
            'ip_ingress' => ['type' => 'trojan', 'host' => 'entry.example.test', 'port' => '18510-18512', 'rate' => 1],
        ]);
        Server::create([
            'name' => 'Existing node', 'type' => 'trojan', 'host' => $machine->ip_ingress['host'],
            'port' => '18510', 'server_port' => 19410, 'rate' => 1, 'machine_id' => $machine->id,
            'show' => false, 'enabled' => true,
        ]);
        $group = ServerGroup::forceCreate(['name' => 'Shared']);
        $url = "/api/v1/ip-exits/inventory/{$resource->id}/share";
        $payload = ['machine_id' => $machine->id, 'group_id' => $group->id];
        $response = $this->postJson($url, $payload)->assertOk();
        $node = Server::findOrFail($response->json('data.node_id'));
        $this->assertSame('18511', (string) $node->port);
        $this->assertSame(18511, (int) $node->server_port);
        $this->assertSame($machine->id, $node->machine_id);
        $this->assertSame([(string) $group->id], $node->group_ids);
        $this->assertTrue($node->show);
        $this->assertContains('yboard-shared', $node->tags);
        $this->assertSame('192.0.2.10', $node->custom_outbounds[0]['settings']['servers'][0]['address']);
        $this->assertDatabaseCount('ip_subscription_grants', 0);
        $this->postJson($url, $payload)->assertStatus(409);
        $this->assertDatabaseCount('ip_exit_links', 1);

        app(ProcurementService::class)->sync($providerId);
        $this->assertDatabaseHas('ip_resources', ['id' => $resource->id, 'status' => 'shared']);
        $sharedUser = new User(['group_id' => $group->id, 'uuid' => (string) Str::uuid(), 'transfer_enable' => 1024]);
        $otherUser = new User(['uuid' => (string) Str::uuid(), 'transfer_enable' => 1024]);
        $visible = collect(ServerService::getAvailableServers($sharedUser))->firstWhere('id', $node->id);
        $this->assertNotNull($visible);
        $this->assertArrayNotHasKey('custom_outbounds', $visible);
        $this->assertNotContains($node->id, array_column(ServerService::getAvailableServers($otherUser), 'id'));
        $this->getJson('/api/v1/ip-exits/admin-data')->assertOk()
            ->assertJsonPath('data.requests.0.inventory_purchase', true)
            ->assertJsonPath('data.inventory.0.node_name', $node->name)
            ->assertJsonPath('data.inventory.0.machine_name', $machine->name)
            ->assertJsonPath('data.machines.0.ingress.port', '18510-18512');

        $otherGroup = ServerGroup::forceCreate(['name' => 'Second group']);
        $otherUser->group_id = $otherGroup->id;
        $this->putJson($url, ['node_id' => $node->id, 'revision' => 1, 'machine_id' => null,
            'group_ids' => [$group->id, $otherGroup->id]])->assertOk();
        $this->assertSame('18511', (string) $node->refresh()->port);
        $this->assertContains($node->id, array_column(ServerService::getAvailableServers($otherUser), 'id'));

        $second = ServerMachine::forceCreate([
            'name' => 'Second entry', 'token' => Str::random(32), 'is_active' => true,
            'ip_ingress' => array_replace($machine->ip_ingress, ['port' => '20000-20002']),
        ]);
        $moved = ['node_id' => $node->id, 'revision' => 2, 'machine_id' => $second->id, 'group_ids' => [$otherGroup->id]];
        $this->putJson($url, $moved)->assertOk()->assertJsonPath('data.node_id', $node->id);
        $this->assertSame('20000', (string) $node->refresh()->port);
        $this->assertSame($resource->public_ip, $node->custom_outbounds[0]['settings']['servers'][0]['address']);
        $this->assertNotContains($node->id, array_column(ServerService::getAvailableServers($sharedUser), 'id'));
        $this->deleteJson($url, ['node_id' => $node->id, 'revision' => 2])->assertStatus(409);
        $this->deleteJson($url, ['node_id' => $node->id, 'revision' => 3])->assertOk();
        $this->assertDatabaseHas('ip_resources', ['id' => $resource->id, 'status' => 'available']);
        $this->assertDatabaseMissing('v2_server', ['id' => $node->id]);
        $this->assertDatabaseMissing('ip_exit_links', ['resource_id' => $resource->id]);

        $response = $this->postJson($url, ['machine_id' => $second->id, 'group_ids' => [$group->id, $otherGroup->id]])->assertOk();
        $node = Server::findOrFail($response->json('data.node_id'));
        $this->assertSame('20000', (string) $node->port);
        Http::assertSentCount(4);

        $this->travel(31)->days();
        app(FulfillmentService::class)->sweep();
        $this->assertDatabaseHas('ip_resources', ['id' => $resource->id, 'status' => 'expired']);
        $this->assertDatabaseMissing('v2_server', ['id' => $node->id]);
    }

    public static function purchaseFailures(): array
    {
        return [
            'vendor rejected purchase' => [
                ['Code' => 2001, 'Message' => 'Insufficient credit. token=fixture'], 200,
                ['message' => '供应商额度不足 · Insufficient credit. token=[已隐藏]', 'vendor_code' => 2001, 'http_status' => 200],
                'failed',
            ],
            'vendor returned a server error' => [
                null, 503, ['message' => '供应商请求失败', 'http_status' => 503], 'unknown',
            ],
        ];
    }

    public function test_available_inventory_can_be_assigned_to_one_user(): void
    {
        Sanctum::actingAs(new User(['is_admin' => true]));
        $group = ServerGroup::forceCreate(['name' => 'Shared']);
        $plan = Plan::create(['name' => 'Regular', 'group_id' => $group->id, 'transfer_enable' => 10]);
        $owner = User::create(['email' => 'owner@example.test', 'password' => 'fixture',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32), 'plan_id' => $plan->id,
            'group_id' => $group->id, 'expired_at' => now()->addDay()->timestamp, 'transfer_enable' => 1024]);
        $other = $owner->replicate()->forceFill(['email' => 'other@example.test', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32)]);
        $other->save();
        $machine = ServerMachine::forceCreate([
            'name' => 'Entry server', 'token' => Str::random(32), 'is_active' => true,
            'ip_ingress' => ['type' => 'trojan', 'host' => 'entry.example.test', 'port' => '18520-18521', 'rate' => 1],
        ]);
        $resource = (string) Str::uuid();
        $endpoint = Crypt::encryptString(json_encode(['host' => '192.0.2.20', 'port' => 1080, 'username' => 'fixture', 'password' => 'fixture']));
        $providerId = $this->provider();
        DB::table('ip_resources')->insert(['id' => $resource, 'status' => 'available',
            'provider_id' => $providerId, 'external_id' => '102', 'public_ip' => '192.0.2.20', 'expires_at' => now()->addDays(2),
            'meta' => json_encode(['endpoint' => $endpoint])]);

        $url = "/api/v1/ip-exits/inventory/{$resource}/assign-user";
        $payload = ['email' => 'OWNER@example.test', 'machine_id' => $machine->id];
        $response = $this->postJson($url, $payload)->assertOk();
        $node = Server::findOrFail($response->json('data.node_id'));
        $this->assertSame((int) $node->port, (int) $node->server_port);
        $this->postJson($url, ['email' => $other->email, 'machine_id' => $machine->id])->assertStatus(409);
        $this->assertDatabaseHas('ip_subscription_grants', ['resource_id' => $resource, 'user_id' => $owner->id, 'order_id' => null]);
        $this->assertDatabaseCount('ip_subscription_grants', 1);
        $this->assertDatabaseCount('ip_requests', 0);
        $this->assertSame($group->id, $owner->refresh()->group_id);
        $this->assertSame([$owner->id], ServerService::getAvailableUsers($node)->pluck('id')->all());
        $this->assertContains($node->id, array_column(ServerService::getAvailableServers($owner), 'id'));
        $this->assertNotContains($node->id, array_column(ServerService::getAvailableServers($other), 'id'));
        Http::assertNothingSent();

        $this->getJson('/api/v1/ip-exits/admin-data')->assertOk()
            ->assertJsonPath('data.inventory.0.status', 'bound')
            ->assertJsonPath('data.inventory.0.owner_email', $owner->email)
            ->assertJsonPath('data.inventory.0.node_name', $node->name)
            ->assertJsonPath('data.inventory.0.access_expires_at', now()->setTimestamp($owner->expired_at)->toDateTimeString())
            ->assertJsonPath('data.inventory.0.can_manage_share', false);

        $extendedLease = now()->addDays(30);
        Http::fake(['https://api.wanzihk.com/api/N1/OpenApiList' => Http::response([
            'Code' => 1000, 'Data' => ['count' => 1, 'results' => [[
                'proxy_id' => 102, 'proxy_address' => '192.0.2.20', 'port' => 1080,
                'username' => 'fixture', 'password' => 'fixture', 'country_code' => 'JP',
                'proxy_status' => 1, 'expired_at_unix' => $extendedLease->timestamp,
            ]]],
        ])]);
        app(ProcurementService::class)->sync($providerId);
        $this->assertDatabaseHas('ip_resources', ['id' => $resource, 'status' => 'bound', 'expires_at' => $extendedLease->toDateTimeString()]);
        $this->assertDatabaseHas('ip_exit_links', ['resource_id' => $resource,
            'expires_at' => now()->setTimestamp($owner->expired_at)->toDateTimeString()]);

        $this->travel(2)->days();
        app(FulfillmentService::class)->sweep();
        $this->assertDatabaseHas('ip_subscription_grants', ['resource_id' => $resource, 'status' => 'expired']);
        $this->assertDatabaseMissing('v2_server', ['id' => $node->id]);
        $this->assertDatabaseHas('ip_resources', ['id' => $resource, 'status' => 'available']);
    }

    public function test_existing_ingress_moves_to_its_machine_and_allocates_a_single_port(): void
    {
        $migration = require base_path('plugins/IpExits/database/migrations/2026_12_16_000002_bind_ip_port_pools_to_machines.php');
        $migration->down();
        $machine = ServerMachine::create(['name' => 'Entry server', 'token' => Str::random(32), 'is_active' => true]);
        $legacy = Server::create(['name' => 'Old entry', 'host' => 'entry.example.test', 'type' => 'trojan',
            'port' => '18520-18523', 'server_port' => 19520, 'rate' => 1, 'machine_id' => $machine->id, 'show' => false, 'enabled' => false]);
        $existing = Server::create(['name' => 'Published node', 'host' => $legacy->host, 'type' => 'trojan',
            'port' => '18520', 'server_port' => 19520, 'rate' => 1, 'machine_id' => $machine->id, 'show' => true, 'enabled' => true]);
        $policyId = DB::table('ip_fulfillment_policies')->insertGetId(['name' => 'Migrated policy', 'server_id' => $legacy->id]);
        $migration->up();
        (require base_path('plugins/IpExits/database/migrations/2026_12_16_000003_remove_ingress_listen_offset.php'))->up();

        $this->assertDatabaseHas('ip_fulfillment_policies', ['id' => $policyId, 'machine_id' => $machine->id]);
        $this->assertSame('18520-18523', $machine->refresh()->ip_ingress['port']);
        $this->assertArrayNotHasKey('server_port', $machine->ip_ingress);
        $this->assertSame('18520', (string) $existing->refresh()->port);
        $this->assertSame(19520, (int) $existing->server_port);
        $this->assertContains('yboard-retired-ingress-template', $legacy->refresh()->tags);
        DB::table('ip_fulfillment_jobs')->insert(['id' => (string) Str::uuid(), 'user_id' => 1, 'plan_id' => 1,
            'order_id' => 100, 'status' => 'pending', 'ingress_host' => $legacy->host, 'ingress_machine_id' => $machine->id,
            'ingress_port' => 18521, 'ingress_server_port' => 19521]);
        Server::create(['name' => 'Existing listener', 'host' => $legacy->host, 'type' => 'trojan',
            'port' => '18600', 'server_port' => 18522, 'rate' => 1, 'machine_id' => $machine->id, 'show' => true, 'enabled' => true]);

        $group = ServerGroup::forceCreate(['name' => 'Shared']);
        $resource = (string) Str::uuid();
        $endpoint = Crypt::encryptString(json_encode(['host' => '192.0.2.22', 'port' => 1080, 'username' => '', 'password' => '']));
        DB::table('ip_resources')->insert(['id' => $resource, 'status' => 'available', 'public_ip' => '192.0.2.22',
            'expires_at' => now()->addDay(), 'meta' => json_encode(['endpoint' => $endpoint])]);
        $allocated = Server::findOrFail(app(FulfillmentService::class)->shareInventory($resource, $machine->id, $group->id));
        $this->assertSame('18523', (string) $allocated->port);
        $this->assertSame(18523, (int) $allocated->server_port);
        $this->assertSame($machine->id, $allocated->machine_id);
    }

    public function test_machine_port_pools_cannot_overlap_on_the_same_public_address(): void
    {
        Sanctum::actingAs(new User(['is_admin' => true]));
        $first = ServerMachine::create(['name' => 'First', 'token' => Str::random(32), 'is_active' => true]);
        $second = ServerMachine::create(['name' => 'Second', 'token' => Str::random(32), 'is_active' => true]);
        $config = ['host' => 'entry.example.test', 'port_start' => 20000, 'port_end' => 20100];

        $this->putJson("/api/v1/ip-exits/machines/{$first->id}/ingress", $config)->assertOk();
        $this->assertArrayNotHasKey('server_port', $first->refresh()->ip_ingress);
        $this->putJson("/api/v1/ip-exits/machines/{$second->id}/ingress", $config)->assertUnprocessable();
        $this->assertNull($second->refresh()->ip_ingress);
        $this->putJson("/api/v1/ip-exits/machines/{$second->id}/ingress", array_replace($config, [
            'port_start' => 20101, 'port_end' => 20200,
        ]))->assertOk();
        $this->assertSame('20101-20200', $second->refresh()->ip_ingress['port']);
    }

    #[DataProvider('purchaseFailures')]
    public function test_inventory_purchase_failure_is_recorded_and_never_repeated_on_retry(
        ?array $response,
        int $status,
        array $failure,
        string $expectedStatus,
    ): void {
        Sanctum::actingAs(new User(['is_admin' => true]));
        Http::fake([
            'https://api.wanzihk.com/api/N1/OpenApiCredit' => Http::response(['Code' => 1000, 'Data' => ['Limit' => 4, 'Used' => 56]]),
            'https://api.wanzihk.com/api/N1/OpenApiPurchase' => Http::response($response, $status),
        ]);
        $purchaseId = (string) Str::uuid();
        $payload = $this->payload($this->provider(), $purchaseId);
        $this->postJson('/api/v1/ip-exits/inventory/purchase', $payload)->assertStatus(409);
        $this->postJson('/api/v1/ip-exits/inventory/purchase', $payload)->assertStatus(409);
        $this->assertDatabaseHas('ip_jobs', ['id' => $purchaseId, 'status' => $expectedStatus]);
        $result = DB::table('ip_jobs')->where('id', $purchaseId)->value('result');
        $this->assertSame($failure, json_decode($result, true, flags: JSON_THROW_ON_ERROR));
        $this->getJson('/api/v1/ip-exits/admin-data')->assertOk()
            ->assertJsonPath('data.requests.0.purchase.status', $expectedStatus)
            ->assertJsonPath('data.requests.0.purchase.failure', $failure)
            ->assertJsonPath('data.requests.0.purchase.channel_metadata.credit_snapshots.before.balance_cents', 400);
        if ($expectedStatus === 'failed') {
            DB::table('ip_jobs')->where('id', $purchaseId)->update(['status' => 'unknown']);
            $this->getJson('/api/v1/ip-exits/admin-data')->assertOk()
                ->assertJsonPath('data.requests.0.status', 'failed')
                ->assertJsonPath('data.requests.0.purchase.status', 'failed');
        }
        $this->assertDatabaseCount('ip_resources', 0);
        Http::assertSentCount(3);
    }

    private function provider(): string
    {
        $id = (string) Str::uuid();
        DB::table('ip_providers')->insert(['id' => $id, 'name' => 'Fixture', 'user_id' => 'fixture', 'token' => 'fixture']);

        return $id;
    }

    private function payload(string $providerId, string $purchaseId): array
    {
        return [
            'purchase_id' => $purchaseId, 'provider_id' => $providerId, 'product' => 'native',
            'business' => 'other', 'country' => 'JP', 'city' => 'Tokyo', 'days' => 30,
        ];
    }
}
