<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The only columns triage may change. Everything else on an alert is evidence. */
    private const CHANGEABLE = ['status', 'severity', 'updated_at'];

    /**
     * NFR-3. The first trigger locked a list of columns; anything not on the list (source IP,
     * title, external_id...) could still be edited, so correlation could act on altered data
     * while the raw log looked intact. This one locks every column except the allowlist.
     *
     * A later migration that adds a column to alerts must recreate this trigger
     * (run up() again), or the new column will not be covered.
     */
    public function up(): void
    {
        $locked = array_diff(Schema::getColumnListing('alerts'), self::CHANGEABLE);
        $changed = implode(' OR ', array_map(fn ($c) => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $locked));

        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_raw_update');
        DB::unprepared("CREATE TRIGGER alerts_block_raw_update BEFORE UPDATE ON alerts
            FOR EACH ROW BEGIN
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'alerts raw payload is immutable';
                END IF;
            END");
    }

    public function down(): void
    {
        // The earlier migration's trigger is replaced, not restored: a narrower guard is never wanted back.
    }
};
