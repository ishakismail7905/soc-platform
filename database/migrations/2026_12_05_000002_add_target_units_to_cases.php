<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The units a case's due times were worked out in (FR-9). Targets can change later and only
     * apply to new cases, so the monitor needs the case's own units to know whether to count
     * weekend time when it works out how much of a target is used.
     */
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->string('ack_unit', 20)->nullable()->after('ack_due_at');
            $table->string('resolve_unit', 20)->nullable()->after('resolve_due_at');
        });
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropColumn(['ack_unit', 'resolve_unit']);
        });
    }
};
