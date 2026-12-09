<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lemon_support_message_state', function (Blueprint $table) {
            $table->integer('message_id')->primary();
            $table->text('content')->nullable();
            $table->boolean('is_read')->default(false);
        });

        Schema::create('lemon_support_attachments', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->index();
            $table->integer('message_id')->nullable()->index();
            $table->string('filename');
            $table->string('path');
            $table->string('mime_type');
            $table->unsignedInteger('file_size');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lemon_support_attachments');
        Schema::dropIfExists('lemon_support_message_state');
    }
};
