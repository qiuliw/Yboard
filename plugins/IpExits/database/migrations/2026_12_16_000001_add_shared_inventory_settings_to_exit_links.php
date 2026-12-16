<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_exit_links', function (Blueprint $table) {
            $table->unsignedBigInteger('shared_template_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ip_exit_links', function (Blueprint $table) {
            $table->dropColumn('shared_template_id');
        });
    }
};
