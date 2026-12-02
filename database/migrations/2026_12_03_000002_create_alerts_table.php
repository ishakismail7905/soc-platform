<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The alert record (FR-2): time (UTC+8), source, client, asset, severity, IPs, raw log, status.
     */
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            // Null = internal platform alert (e.g. a staff account lockout): all-client roles only.
            $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            // Null for uploaded files, which come from tools without an API key.
            $table->foreignId('alert_source_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('channel', 20);
            $table->string('source_tool', 100);
            $table->string('external_id', 100)->nullable();
            $table->string('severity', 10)->index();
            $table->string('severity_reported', 20)->nullable();
            $table->string('status', 20)->default('new')->index();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('event_type', 30);
            $table->string('category', 50)->nullable();
            $table->string('asset', 255);
            $table->string('asset_type', 20)->nullable();
            $table->string('source_ip', 45)->nullable();
            $table->string('destination_ip', 45)->nullable();
            $table->unsignedSmallInteger('destination_port')->nullable();
            $table->string('username', 255)->nullable();
            $table->dateTime('detected_at');                       // MYT
            $table->string('detected_at_reported', 40)->nullable(); // as the source sent it
            $table->dateTime('received_at');                       // MYT
            $table->longText('raw_payload');                       // stored unchanged (NFR-3)
            $table->char('raw_hash', 64);
            $table->timestamps();

            // A source re-sending the same alert after a timeout does not create a second one.
            $table->unique(['alert_source_id', 'external_id']);
            $table->index(['client_id', 'received_at']);
            $table->index(['source_ip', 'detected_at']); // Sprint 3 correlation by IP and time window
        });

        // The database itself refuses to change what was received, or to delete an alert (NFR-3).
        // Status and severity stay changeable for Sprint 3 triage.
        $locked = ['raw_payload', 'raw_hash', 'client_id', 'alert_source_id', 'channel', 'source_tool',
            'severity_reported', 'detected_at', 'detected_at_reported', 'received_at'];
        $changed = implode(' OR ', array_map(fn ($c) => "NOT (OLD.{$c} <=> NEW.{$c})", $locked));

        DB::unprepared("CREATE TRIGGER alerts_block_raw_update BEFORE UPDATE ON alerts
            FOR EACH ROW BEGIN
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'alerts raw payload is immutable';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER alerts_block_delete BEFORE DELETE ON alerts
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'alerts are append-only'");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_raw_update');
        DB::unprepared('DROP TRIGGER IF EXISTS alerts_block_delete');
        Schema::dropIfExists('alerts');
    }
};
