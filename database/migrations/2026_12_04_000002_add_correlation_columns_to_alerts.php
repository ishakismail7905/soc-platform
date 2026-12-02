<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What correlation and triage write onto an alert after it is stored. Everything else
     * stays evidence (NFR-3). whitelist_entry_id is decided once, at ingestion, and is
     * locked like the raw log, so a later whitelist change cannot rewrite why an alert was suppressed.
     */
    private const CHANGEABLE = [
        'status', 'severity', 'updated_at',
        'incident_id', 'correlation_rule', 'triage_reason', 'triaged_by', 'triaged_at',
    ];

    /** The allowlist before this migration (2026_12_03_000004). */
    private const CHANGEABLE_BEFORE = ['status', 'severity', 'updated_at'];

    public function up(): void
    {
        // Drop the guard first so it never refers to a column that is being added or removed.
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_raw_update');

        Schema::table('alerts', function (Blueprint $table) {
            $table->foreignId('incident_id')->nullable()->after('status')->constrained()->restrictOnDelete();
            $table->string('correlation_rule', 10)->nullable()->after('incident_id');
            $table->foreignId('whitelist_entry_id')->nullable()->after('correlation_rule')->constrained()->restrictOnDelete();
            $table->string('triage_reason', 500)->nullable()->after('whitelist_entry_id');
            $table->foreignId('triaged_by')->nullable()->after('triage_reason')->constrained('users')->restrictOnDelete();
            $table->dateTime('triaged_at')->nullable()->after('triaged_by');
        });

        $this->createGuard(self::CHANGEABLE);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_raw_update');

        Schema::table('alerts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('incident_id');
            $table->dropConstrainedForeignId('whitelist_entry_id');
            $table->dropConstrainedForeignId('triaged_by');
            $table->dropColumn(['correlation_rule', 'triage_reason', 'triaged_at']);
        });

        $this->createGuard(self::CHANGEABLE_BEFORE);
    }

    /** Lock every column of alerts except the allowlist (same approach as 2026_12_03_000004). */
    private function createGuard(array $changeable): void
    {
        $locked = array_diff(Schema::getColumnListing('alerts'), $changeable);
        $changed = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $locked));

        DB::unprepared("CREATE TRIGGER alerts_block_raw_update BEFORE UPDATE ON alerts
            FOR EACH ROW BEGIN
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'alerts raw payload is immutable';
                END IF;
            END");
    }
};
