<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registered alert sources, one API key each (FR-1, Table 3.7).
     * Only the SHA-256 hash of a key is kept; the prefix identifies it on screen.
     */
    public function up(): void
    {
        Schema::create('alert_sources', function (Blueprint $table) {
            $table->id();
            // Null only for the internal "SOC Platform" source (platform security events).
            $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('type', 30);
            $table->boolean('is_internal')->default(false);
            $table->char('key_prefix', 8)->unique();
            $table->char('key_hash', 64);
            $table->dateTime('key_rotated_at')->nullable();
            $table->dateTime('revoked_at')->nullable(); // revocation is permanent
            $table->dateTime('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_sources');
    }
};
