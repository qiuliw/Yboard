<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ip_fulfillment_jobs', function (Blueprint $table) {
            $table->string('ingress_host', 191)->nullable();
            $table->unsignedSmallInteger('ingress_server_port')->nullable();
            $table->unique(['ingress_host', 'ingress_port'], 'ip_fulfillment_host_port_unique');
            $table->unique(['ingress_machine_id', 'ingress_server_port'], 'ip_fulfillment_machine_listen_port_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ip_fulfillment_jobs', function (Blueprint $table) {
            $table->dropUnique('ip_fulfillment_host_port_unique');
            $table->dropUnique('ip_fulfillment_machine_listen_port_unique');
            $table->dropColumn(['ingress_host', 'ingress_server_port']);
        });
    }
};
