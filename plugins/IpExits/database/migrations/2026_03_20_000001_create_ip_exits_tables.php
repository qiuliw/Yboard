<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_plan_options', function (Blueprint $table) {
            $table->unsignedBigInteger('plan_id')->primary();
            $table->boolean('link_exclusive')->default(false);
            $table->string('exclusive_offer_id', 36)->nullable();
            $table->string('ingress_template_id', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('ip_exit_links', function (Blueprint $table) {
            $table->string('resource_id', 36)->primary();
            $table->unsignedBigInteger('node_id')->unique();
            $table->unsignedBigInteger('revision')->default(0);
            $table->string('payload_hash', 64)->nullable();
            $table->json('ingress_config')->nullable();
            $table->boolean('enabled')->default(true);
            $table->json('grants')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ip_subscription_grants', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('plan_id')->index();
            $table->unsignedBigInteger('order_id')->nullable()->unique();
            $table->string('resource_id', 36)->nullable()->index();
            $table->string('status', 32)->default('pending');
            $table->json('meta')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ip_fulfillment_jobs', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('status', 32)->default('pending');
            $table->text('last_error')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_fulfillment_jobs');
        Schema::dropIfExists('ip_subscription_grants');
        Schema::dropIfExists('ip_exit_links');
        Schema::dropIfExists('ip_plan_options');
    }
};
