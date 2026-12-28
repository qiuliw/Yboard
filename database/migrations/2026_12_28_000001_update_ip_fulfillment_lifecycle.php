<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (!DB::table('v2_plugins')->where('code', 'ip_exits')->exists()) {
            return;
        }

        $path = base_path('plugins/IpExits/database/migrations');
        app('migrator')->run([
            "$path/2026_12_28_000001_create_ip_exit_machines.php",
            "$path/2026_12_28_000002_add_inventory_allocation.php",
            "$path/2026_12_28_000003_record_ip_fulfillment_source.php",
            "$path/2026_12_28_000004_snapshot_ip_order_terms.php",
        ]);
    }

    public function down(): void
    {
    }
};
