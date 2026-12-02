<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * The platform's own source for its security events, such as account lockouts
     * (Section 3.5.3.1). It exists in every environment, has no client (internal alerts
     * are seen by all-client roles only) and its key is random and never shown:
     * events reach it in-process, never over the API.
     */
    public function up(): void
    {
        DB::table('alert_sources')->insert([
            'client_id' => null,
            'name' => 'SOC Platform',
            'type' => 'soc_platform',
            'is_internal' => true,
            'key_prefix' => Str::lower(Str::random(8)),
            'key_hash' => hash('sha256', Str::random(64)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Left in place on rollback: alerts may reference it, and the table's own migration removes it.
    }
};
