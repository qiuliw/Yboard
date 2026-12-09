<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ip_fulfillment_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('ingress_machine_id')->nullable();
            $table->unsignedSmallInteger('ingress_port')->nullable();
            $table->unique(['ingress_machine_id', 'ingress_port'], 'ip_fulfillment_ingress_port_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ip_fulfillment_jobs', function (Blueprint $table) {
            $table->dropUnique('ip_fulfillment_ingress_port_unique');
            $table->dropColumn(['ingress_machine_id', 'ingress_port']);
        });
    }
};
