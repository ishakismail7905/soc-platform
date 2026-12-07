<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * NFR-7: the retention job may delete expired alerts; everything else stays refused. A delete
     * passes only if all three hold:
     *   1. the connection set @soc_retention_purge (only RetentionService does), so a slip by hand fails;
     *   2. the account is not the website's (soc_app), which could set that variable too;
     *   3. the alert is at least 34 days old by the database's own clock, whatever the settings say
     *      (the lowest setting is 35 days; one day less here absorbs the UTC/MYT difference).
     * So the trigger never has to be dropped for a purge.
     */
    public function up(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_delete');
        DB::unprepared("CREATE TRIGGER alerts_block_delete BEFORE DELETE ON alerts
            FOR EACH ROW BEGIN
                IF @soc_retention_purge IS NULL OR USER() LIKE 'soc\\_app%' OR OLD.received_at > NOW() - INTERVAL 34 DAY THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'alerts are append-only';
                END IF;
            END");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_delete');
        DB::unprepared("CREATE TRIGGER alerts_block_delete BEFORE DELETE ON alerts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'alerts are append-only'");
    }
};
