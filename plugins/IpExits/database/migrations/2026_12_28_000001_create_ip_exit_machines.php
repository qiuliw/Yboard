<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_exit_machines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->string('host', 45)->unique();
            $table->unsignedInteger('ssh_port');
            $table->string('token_hash', 64);
            $table->string('setup_status', 24);
            $table->json('agent_status')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ip_exit_machine_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('machine_id')->index();
            $table->string('action', 24);
            $table->string('status', 24);
            $table->text('payload')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
        });

        Schema::table('ip_resources', function (Blueprint $table) {
            $table->uuid('egress_machine_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('ip_resources', function (Blueprint $table) {
            $table->dropIndex(['egress_machine_id']);
            $table->dropColumn('egress_machine_id');
        });
        Schema::dropIfExists('ip_exit_machine_tasks');
        Schema::dropIfExists('ip_exit_machines');
    }
};
