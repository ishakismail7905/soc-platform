<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprint 3 final review, findings F4 and F5. Indexes only (DDL): the append-only triggers on
     * activity_logs refuse UPDATE and DELETE of rows, which adding an index does not do.
     *
     * - activity_logs (event, occurred_at): the platform-abuse detections (D-5) count one event
     *   within the last few minutes; with only `event` indexed they read every such row ever logged.
     * - alert_sources (is_internal): finding the internal SOC Platform source for platform alerts.
     */
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->index(['event', 'occurred_at'], 'activity_logs_event_time_index');
        });
        Schema::table('alert_sources', function (Blueprint $table) {
            $table->index('is_internal', 'alert_sources_internal_index');
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex('activity_logs_event_time_index');
        });
        Schema::table('alert_sources', function (Blueprint $table) {
            $table->dropIndex('alert_sources_internal_index');
        });
    }
};
