<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the response-target timers started (FR-9). Usually the open time, but a reopened case
     * gets fresh targets from the reopen time (D-5) while opened_at stays the original record,
     * so the two need separate columns. Existing cases count from when they opened.
     */
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dateTime('timers_started_at')->nullable()->after('opened_at');
        });

        DB::table('cases')->update(['timers_started_at' => DB::raw('opened_at')]);
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropColumn('timers_started_at');
        });
    }
};
