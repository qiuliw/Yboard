<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('v2_plugins')->where('code', 'lemon_support')->update([
            'code' => 'customer_support',
            'name' => '客服支持',
        ]);
    }

    public function down(): void
    {
        DB::table('v2_plugins')->where('code', 'customer_support')->update([
            'code' => 'lemon_support',
            'name' => 'Lemon 客服适配',
        ]);
    }
};
