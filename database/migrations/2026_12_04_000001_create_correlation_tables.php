<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprint 3: correlation rules and whitelist (FR-3, FR-4), incidents and their cases (FR-5).
     */
    public function up(): void
    {
        // One row per rule. Thresholds and windows are settings, not hard-coded (wireframe 08).
        Schema::create('correlation_rules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique();
            $table->boolean('enabled')->default(true);
            $table->unsignedSmallInteger('threshold');
            $table->unsignedSmallInteger('window_minutes');
            $table->string('escalate_to', 10)->nullable(); // R2 only: raise to at least this severity
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // Wireframe 08 defaults.
        $now = now();
        DB::table('correlation_rules')->insert([
            ['code' => 'R1', 'enabled' => true, 'threshold' => 2, 'window_minutes' => 15, 'escalate_to' => null, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'R2', 'enabled' => true, 'threshold' => 5, 'window_minutes' => 5, 'escalate_to' => 'high', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'R3', 'enabled' => true, 'threshold' => 2, 'window_minutes' => 30, 'escalate_to' => null, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'R4', 'enabled' => true, 'threshold' => 3, 'window_minutes' => 60, 'escalate_to' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Removal is a flag with who and when, never a delete, so the history stays readable.
        Schema::create('whitelist_entries', function (Blueprint $table) {
            $table->id();
            $table->string('cidr', 49);                   // IPv4 or IPv6, with or without a prefix
            $table->string('label', 100);
            // Null = applies to all clients.
            $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('expires_at')->nullable();    // MYT; null = no expiry
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            // Null only for incidents built from internal platform alerts, which have no client
            // either; the shared scope then shows them to all-client roles only.
            $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('rule', 10);                    // R1-R4 or AUTO
            $table->string('title', 200);
            $table->string('severity', 10);
            $table->string('status', 20)->default('open');
            $table->foreignId('merged_into_id')->nullable()->constrained('incidents')->restrictOnDelete();
            $table->dateTime('first_seen_at');             // MYT, from the alerts' detected_at
            $table->dateTime('last_seen_at');
            $table->timestamps();

            $table->index(['client_id', 'status']);
        });

        // "Case" is a PHP keyword, so the model is IncidentCase. Sprint 4 extends this table.
        Schema::create('cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->unique()->constrained()->restrictOnDelete(); // one case per incident
            $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('severity', 10);
            $table->string('status', 20)->default('open');
            $table->dateTime('opened_at');                 // MYT; response-target timers start here (FR-9)
            $table->timestamps();

            $table->index(['client_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cases');
        Schema::dropIfExists('incidents');
        Schema::dropIfExists('whitelist_entries');
        Schema::dropIfExists('correlation_rules');
    }
};
