<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $plugins = DB::table('v2_plugins')->where('code', 'ip_exits');
        if ($plugins->exists()) {
            app('migrator')->run([base_path('plugins/IpExits/database/migrations/2026_12_07_000002_move_procurement_into_ip_policies.php')]);
            $plugins->where('version', '0.5.0')->update(['version' => '0.6.0', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
    }
};
