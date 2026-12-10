<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds first-class tracking of where a prediction came from (demo engine vs
 * the trained AI model) plus inference metadata.
 *
 * Existing rows were all produced by DemoPredictionEngine, so they are
 * backfilled as "demo". No existing data is modified otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('predictions', function (Blueprint $table) {
            $table->string('source', 10)->default('demo')->after('requested_by');
            $table->string('model_name')->nullable()->after('status');
            $table->unsignedInteger('processing_time_ms')->nullable()->after('error_details');
            $table->uuid('request_id')->nullable()->unique()->after('processing_time_ms');

            $table->index(['company_id', 'source']);
            $table->index(['dataset_id', 'source', 'status']);
        });

        DB::table('predictions')->update(['source' => 'demo']);
    }

    public function down(): void
    {
        Schema::table('predictions', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'source']);
            $table->dropIndex(['dataset_id', 'source', 'status']);
            $table->dropUnique(['request_id']);
            $table->dropColumn(['source', 'model_name', 'processing_time_ms', 'request_id']);
        });
    }
};
