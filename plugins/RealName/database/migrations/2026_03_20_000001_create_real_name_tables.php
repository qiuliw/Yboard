<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('real_name_identities', function (Blueprint $table) {
            $table->unsignedBigInteger('panel_user_id')->primary();
            $table->string('real_name');
            $table->string('id_number_hash', 128)->index();
            $table->string('id_number_mask', 32);
            $table->timestamp('verified_at')->useCurrent();
        });

        Schema::create('real_name_pending', function (Blueprint $table) {
            $table->string('verify_id', 64)->primary();
            $table->unsignedBigInteger('panel_user_id')->unique();
            $table->string('oauth_state', 128);
            $table->string('real_name');
            $table->string('id_number_hash', 128);
            $table->string('id_number_mask', 32);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_name_pending');
        Schema::dropIfExists('real_name_identities');
    }
};
