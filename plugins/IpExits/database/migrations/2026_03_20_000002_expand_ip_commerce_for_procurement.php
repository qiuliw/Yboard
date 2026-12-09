<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_offers', function (Blueprint $table) {
            $table->string('country', 8)->nullable()->after('name');
            $table->string('city', 128)->nullable()->after('country');
            $table->unsignedInteger('days')->default(30)->after('duration_days');
            $table->unsignedBigInteger('plan_id')->nullable()->index()->after('id');
            $table->unsignedInteger('sort')->default(0)->after('active');
            $table->text('description')->nullable()->after('name');
        });

        Schema::table('ip_requests', function (Blueprint $table) {
            $table->string('country', 8)->nullable()->after('offer_id');
            $table->string('city', 128)->nullable()->after('country');
            $table->unsignedInteger('days')->nullable()->after('city');
            $table->unsignedInteger('amount_cents')->nullable()->after('days');
            $table->string('trade_no', 64)->nullable()->index()->after('order_id');
        });

        Schema::table('ip_resources', function (Blueprint $table) {
            $table->string('provider_id', 36)->nullable()->index()->after('offer_id');
            $table->string('external_id', 128)->nullable()->after('provider_id');
            $table->string('country', 8)->nullable()->after('public_ip');
            $table->string('city', 128)->nullable()->after('country');
            $table->string('protocol', 32)->nullable()->after('city');
        });

        Schema::create('ip_providers', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('kind', 32)->default('wanzihk');
            $table->string('name');
            $table->string('user_id')->nullable();
            $table->text('token')->nullable();
            $table->boolean('enabled')->default(true);
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('ip_jobs', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('request_id', 36)->index();
            $table->string('provider_id', 36)->index();
            $table->json('operation')->nullable();
            $table->string('status', 32)->default('pending');
            $table->json('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_jobs');
        Schema::dropIfExists('ip_providers');

        Schema::table('ip_resources', function (Blueprint $table) {
            $table->dropColumn(['provider_id', 'external_id', 'country', 'city', 'protocol']);
        });
        Schema::table('ip_requests', function (Blueprint $table) {
            $table->dropColumn(['country', 'city', 'days', 'amount_cents', 'trade_no']);
        });
        Schema::table('ip_offers', function (Blueprint $table) {
            $table->dropColumn(['country', 'city', 'days', 'plan_id', 'sort', 'description']);
        });
    }
};
