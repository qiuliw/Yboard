<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_operation_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->uuid('purchase_job_id')->nullable()->index();
            $table->string('stage', 16);
            $table->string('status', 32);
            $table->text('message')->nullable();
            $table->bigInteger('vendor_code')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_operation_history');
    }
};
