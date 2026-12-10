<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Database copy of uploaded files (datasets, evidence, profile photos) for
 * hosts without a persistent disk (e.g. Render free + Neon Postgres).
 * Used only when FILES_IN_DATABASE=true; see `php artisan qualiforge:files`.
 * Contents are base64 text so the column is portable across MySQL, Postgres
 * and SQLite without driver-specific binary bindings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table) {
            $table->id();
            $table->string('path', 512)->unique();
            $table->unsignedBigInteger('size');
            $table->string('sha256', 64);
            $table->longText('contents');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stored_files');
    }
};
