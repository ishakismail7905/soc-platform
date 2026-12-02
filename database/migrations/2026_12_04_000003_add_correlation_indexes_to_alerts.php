<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The correlation rules (FR-3) look for alerts of one client within a window on detected_at,
     * by source IP (R1, R2's successful login), asset (R3) or event type (R2, R4). Without these
     * indexes every incoming alert would scan the client's whole history (NFR-4).
     * Indexes only: the lock trigger on alerts is not affected.
     */
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->index(['client_id', 'source_ip', 'detected_at'], 'alerts_corr_ip_index');
            $table->index(['client_id', 'asset', 'detected_at'], 'alerts_corr_asset_index');
            $table->index(['client_id', 'event_type', 'detected_at'], 'alerts_corr_event_index');
            $table->index(['client_id', 'detected_at'], 'alerts_corr_time_index');
        });
    }

    public function down(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->dropIndex('alerts_corr_ip_index');
            $table->dropIndex('alerts_corr_asset_index');
            $table->dropIndex('alerts_corr_event_index');
            $table->dropIndex('alerts_corr_time_index');
        });
    }
};
