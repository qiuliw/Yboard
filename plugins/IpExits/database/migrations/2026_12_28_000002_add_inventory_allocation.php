<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_fulfillment_policies', function (Blueprint $table) {
            $table->string('source', 24)->default('procurement');
            $table->uuid('egress_machine_id')->nullable();
        });
        Schema::table('ip_exit_machine_tasks', function (Blueprint $table) {
            $table->mediumText('payload')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('ip_fulfillment_policies', function (Blueprint $table) {
            $table->dropColumn(['source', 'egress_machine_id']);
        });
        Schema::table('ip_exit_machine_tasks', function (Blueprint $table) {
            $table->text('payload')->nullable()->change();
        });
    }
};
