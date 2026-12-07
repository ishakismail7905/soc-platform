<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What triage and correlation may change (2026_12_04_000002). Every other column is locked. */
    private const CHANGEABLE = [
        'status', 'severity', 'updated_at',
        'incident_id', 'correlation_rule', 'triage_reason', 'triaged_by', 'triaged_at',
    ];

    /**
     * Sprint 2 review: M-4, the prefix of the API key an alert came in with (the source's own prefix
     * changes at every rotation; null for older alerts and other channels), and M-7, the index behind
     * the duplicate check of uploaded files.
     */
    public function up(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_raw_update');
        Schema::table('alerts', function (Blueprint $table) {
            $table->char('key_prefix', 8)->nullable()->after('alert_source_id');
            $table->index(['client_id', 'source_tool', 'external_id']);
        });
        $this->createGuard();
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_raw_update');
        Schema::table('alerts', function (Blueprint $table) {
            $table->dropIndex(['client_id', 'source_tool', 'external_id']);
            $table->dropColumn('key_prefix');
        });
        $this->createGuard();
    }

    private function createGuard(): void
    {
        $locked = array_diff(Schema::getColumnListing('alerts'), self::CHANGEABLE);
        $changed = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $locked));

        DB::unprepared("CREATE TRIGGER alerts_block_raw_update BEFORE UPDATE ON alerts
            FOR EACH ROW BEGIN
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'alerts raw payload is immutable';
                END IF;
            END");
    }
};
