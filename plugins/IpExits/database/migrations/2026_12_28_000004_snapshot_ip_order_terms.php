<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_jobs', function (Blueprint $table) {
            $table->unsignedInteger('attempt')->default(1);
        });
        Schema::table('v2_order', function (Blueprint $table) {
            $table->boolean('ip_fulfillment_snapshotted')->nullable();
        });
        Schema::table('ip_requests', function (Blueprint $table) {
            $table->string('fulfillment_mode', 16)->nullable();
            $table->unsignedBigInteger('ingress_machine_id')->nullable();
            $table->uuid('renewal_resource_id')->nullable();
            $table->dateTime('required_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ip_requests', function (Blueprint $table) {
            $table->dropColumn(['fulfillment_mode', 'ingress_machine_id', 'renewal_resource_id', 'required_until']);
        });
        Schema::table('ip_jobs', function (Blueprint $table) {
            $table->dropColumn('attempt');
        });
        Schema::table('v2_order', function (Blueprint $table) {
            $table->dropColumn('ip_fulfillment_snapshotted');
        });
    }
};
