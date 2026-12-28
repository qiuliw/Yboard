<?php

namespace Tests\Unit\Services;

use App\Models\Plugin;
use App\Models\Server;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DedicatedIpPluginUpgradeTest extends TestCase
{
    use RefreshDatabase;

    public static function legacyInstallations(): array
    {
        return [
            'both enabled' => [true, true],
            'purchases disabled' => [true, false],
            'fulfillment only' => [true, null],
            'purchases only' => [null, true],
            'fulfillment disabled' => [false, true],
        ];
    }

    #[DataProvider('legacyInstallations')]
    public function test_existing_installations_merge_without_losing_business_data(?bool $exits, ?bool $commerce): void
    {
        $pluginMigrations = glob(base_path('plugins/IpExits/database/migrations/*.php'));
        $legacyMigrations = array_filter($pluginMigrations, fn (string $path) =>
            basename($path) <= '2026_03_20_000003_scope_reserved_ports_to_normal_node_templates.php'
        );
        $purchaseMigrations = array_filter($legacyMigrations, fn (string $path) =>
            str_contains(basename($path), 'ip_commerce') || str_contains(basename($path), 'guard_paid_ip_purchases')
        );
        $migrator = app('migrator');
        $legacyPlugins = ['ip_exits' => $exits, 'ip_commerce' => $commerce];
        foreach ($legacyPlugins as $code => $enabled) {
            if ($enabled === null) {
                continue;
            }
            $paths = $code === 'ip_commerce' ? $purchaseMigrations : array_diff($legacyMigrations, $purchaseMigrations);
            $migrator->run($paths);
            Plugin::create([
                'code' => $code, 'name' => $code, 'version' => '0.2.0', 'is_enabled' => $enabled,
                'config' => $code === 'ip_exits' ? '{"auto_fulfill":true,"provider_id":"provider"}' : '{}',
            ]);
        }

        if ($exits !== null) {
            $node = Server::create([
                'name' => 'IEPL', 'type' => 'trojan', 'host' => '192.0.2.10', 'port' => '443', 'server_port' => 443, 'rate' => 1,
            ]);
            DB::table('ip_plan_options')->insert(['plan_id' => 1, 'link_exclusive' => true, 'ingress_template_id' => (string) $node->id]);
            DB::table('ip_fulfillment_jobs')->insert(['id' => 'delivery', 'order_id' => 2, 'user_id' => 1, 'plan_id' => 1]);
        }
        if ($commerce !== null) {
            DB::table('ip_resources')->insert(['id' => 'stock', 'public_ip' => '192.0.2.10']);
            DB::table('ip_requests')->insert(['id' => 'purchase', 'order_id' => 2, 'user_id' => 1, 'status' => 'paid']);
        }

        // Laravel boots installed plugin classes before running the application's migration command.
        (new PluginManager())->initializeEnabledPlugins();
        $this->assertDatabaseCount('v2_plugins', count(array_filter($legacyPlugins, fn ($value) => $value !== null)));
        $migrations = [
            '2026_12_07_000001_merge_dedicated_ip_plugins',
            '2026_12_07_000002_enable_ip_fulfillment_policies',
            '2026_12_07_000003_update_plugin_display_names',
            '2026_12_07_000004_enable_policy_procurement',
            '2026_12_07_000005_retire_legacy_ip_workflow',
        ];
        DB::table('migrations')->whereIn('migration', $migrations)->delete();
        $migrator->run(array_map(fn ($migration) => database_path("migrations/$migration.php"), $migrations));
        $migrator->run(array_filter($pluginMigrations, fn (string $path) => basename($path) < '2026_12_28'));

        $lifecycle = '2026_12_28_000001_update_ip_fulfillment_lifecycle';
        DB::table('migrations')->where('migration', $lifecycle)->delete();
        $migrator->run([database_path("migrations/$lifecycle.php")]);
        $this->assertTrue(Schema::hasColumn('v2_order', 'ip_fulfillment_snapshotted'));
        $this->assertTrue(Schema::hasColumn('ip_requests', 'required_until'));

        $this->assertDatabaseCount('v2_plugins', 1);
        $plugin = Plugin::where('code', 'ip_exits')->sole();
        $this->assertSame('IP 管理', $plugin->name);
        $this->assertSame('0.7.0', $plugin->version);
        $this->assertSame($exits ?? $commerce, $plugin->is_enabled);
        foreach (['ip_plan_options', 'ip_jobs', 'ip_resources', 'ip_fulfillment_jobs'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        foreach ($pluginMigrations as $file) {
            $this->assertDatabaseHas('migrations', ['migration' => basename($file, '.php')]);
        }
        $this->assertFalse(Schema::hasColumn('ip_plan_options', 'link_exclusive'));
        $this->assertFalse(Schema::hasColumn('ip_plan_options', 'exclusive_offer_id'));
        $this->assertFalse(Schema::hasColumn('ip_plan_options', 'ingress_template_id'));
        if ($exits !== null) {
            $config = json_decode($plugin->config, true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('provider_id', $config);
            $this->assertArrayNotHasKey('auto_fulfill', $config);
            $policy = DB::table('ip_fulfillment_policies')->where('server_id', $node->id)->sole();
            $this->assertSame($commerce === true ? 'automatic' : 'manual', $policy->mode);
            $this->assertDatabaseHas('ip_plan_options', ['plan_id' => 1, 'fulfillment_policy_id' => $policy->id]);
            $this->assertDatabaseHas('ip_fulfillment_jobs', ['id' => 'delivery', 'status' => 'pending']);
        }
        if ($commerce !== null) {
            $this->assertDatabaseHas('ip_resources', ['id' => 'stock', 'public_ip' => '192.0.2.10']);
            $this->assertDatabaseHas('ip_requests', ['id' => 'purchase', 'status' => 'paid']);
        }
    }

    public function test_shared_legacy_policies_keep_each_plans_purchase_region_and_paid_request_terms(): void
    {
        $path = base_path('plugins/IpExits/database/migrations');
        $upgrade = "$path/2026_12_07_000002_move_procurement_into_ip_policies.php";
        $retirement = "$path/2026_12_07_000003_retire_legacy_ip_configuration.php";
        $migrator = app('migrator');
        $migrator->run(array_filter(glob("$path/*.php"), fn (string $file) =>
            basename($file) <= '2026_12_07_000001_create_ip_fulfillment_policies.php'
        ));
        Plugin::create([
            'code' => 'ip_exits', 'name' => 'IP 管理', 'version' => '0.5.0', 'is_enabled' => true,
            'config' => '{"provider_id":"supplier","product":"broadcast","business":"website"}',
        ]);
        DB::table('ip_providers')->insert(['id' => 'supplier', 'name' => 'Existing supplier']);
        $shared = DB::table('ip_fulfillment_policies')->insertGetId(['name' => 'Shared node', 'server_id' => 5]);
        foreach ([1 => 'Seattle', 2 => 'Chicago'] as $plan => $city) {
            DB::table('ip_offers')->insert([
                'id' => "offer-$plan", 'name' => "Legacy $city", 'plan_id' => $plan,
                'country' => 'US', 'city' => $city, 'days' => $plan * 15,
            ]);
            DB::table('ip_plan_options')->insert([
                'plan_id' => $plan, 'link_exclusive' => true, 'fulfillment_policy_id' => $shared,
                'exclusive_offer_id' => "offer-$plan",
            ]);
            DB::table('ip_fulfillment_jobs')->insert(['id' => "job-$plan", 'order_id' => $plan, 'user_id' => 1, 'plan_id' => $plan]);
            DB::table('ip_requests')->insert([
                'id' => "request-$plan", 'order_id' => $plan, 'offer_id' => "offer-$plan", 'user_id' => 1,
                'status' => 'paid', 'country' => 'US', 'city' => $city, 'days' => 7,
            ]);
        }

        DB::table('ip_jobs')->insert(['id' => 'historical-purchase', 'request_id' => 'request-2', 'provider_id' => 'supplier', 'status' => 'unknown']);
        $migrator->run([$upgrade, $retirement]);

        $this->assertDatabaseCount('ip_fulfillment_policies', 2);
        $this->assertDatabaseCount('ip_offers', 2);
        $this->assertDatabaseHas('ip_jobs', ['id' => 'historical-purchase', 'provider_id' => 'supplier', 'status' => 'unknown']);
        foreach ([1 => 'Seattle', 2 => 'Chicago'] as $plan => $city) {
            $policyId = DB::table('ip_plan_options')->where('plan_id', $plan)->value('fulfillment_policy_id');
            $this->assertDatabaseHas('ip_fulfillment_policies', [
                'id' => $policyId, 'server_id' => 5, 'provider_id' => 'supplier', 'mode' => 'manual',
                'city' => $city, 'days' => $plan * 15, 'product' => 'broadcast', 'business' => 'website',
            ]);
            $this->assertDatabaseHas('ip_requests', [
                'id' => "request-$plan", 'policy_id' => $policyId, 'provider_id' => $plan === 1 ? 'supplier' : null,
                'city' => $city, 'days' => 7,
            ]);
        }
    }
}
