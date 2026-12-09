<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('v2_plugins')->where('code', 'ip_exits')->update(['name' => 'IP 管理']);
        DB::table('v2_plugins')->where('code', 'real_name')->update(['name' => '会话策略']);
        DB::table('v2_plugins')->where('code', 'support_stub')->delete();
    }

    public function down(): void
    {
        DB::table('v2_plugins')->where('code', 'ip_exits')->update(['name' => '独享 IP']);
        DB::table('v2_plugins')->where('code', 'real_name')->update(['name' => '支付宝实名']);
    }
};
