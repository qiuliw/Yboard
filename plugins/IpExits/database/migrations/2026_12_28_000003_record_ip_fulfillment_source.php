<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_requests', function (Blueprint $table) {
            $table->string('source', 24)->nullable();
            $table->uuid('egress_machine_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ip_requests', function (Blueprint $table) {
            $table->dropColumn(['source', 'egress_machine_id']);
        });
    }
};
