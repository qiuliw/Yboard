<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lemon_support_messages', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id');
            $table->integer('agent_id')->nullable();
            $table->text('content');
            $table->boolean('is_read')->default(false);
            $table->bigInteger('telegram_chat_id')->nullable();
            $table->bigInteger('telegram_message_id')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'id']);
            $table->unique(['telegram_chat_id', 'telegram_message_id']);
        });

        Schema::create('lemon_support_chat_attachments', function (Blueprint $table) {
            $table->id();
            $table->integer('user_id')->index();
            $table->unsignedBigInteger('message_id')->nullable()->index();
            $table->string('filename');
            $table->string('path');
            $table->string('mime_type');
            $table->unsignedInteger('file_size');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lemon_support_chat_attachments');
        Schema::dropIfExists('lemon_support_messages');
    }
};
