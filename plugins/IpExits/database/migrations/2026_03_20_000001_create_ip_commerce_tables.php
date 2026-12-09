<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_offers', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('name');
            $table->string('region', 64)->nullable();
            $table->unsignedInteger('price_cents')->default(0);
            $table->unsignedInteger('duration_days')->default(30);
            $table->boolean('active')->default(true);
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('ip_resources', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('offer_id', 36)->nullable()->index();
            $table->string('public_ip', 64)->nullable();
            $table->string('status', 32)->default('available');
            $table->timestamp('expires_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('ip_requests', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('offer_id', 36)->nullable();
            $table->string('resource_id', 36)->nullable();
            $table->string('status', 32)->default('pending');
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->json('meta')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_requests');
        Schema::dropIfExists('ip_resources');
        Schema::dropIfExists('ip_offers');
    }
};
