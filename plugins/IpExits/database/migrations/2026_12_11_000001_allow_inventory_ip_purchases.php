<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_jobs', function (Blueprint $table) {
            $table->string('request_id', 36)->nullable()->change();
        });
    }
};
