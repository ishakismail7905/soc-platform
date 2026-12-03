<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The escalation banner runs on every page an IT Manager or Super Admin opens, and the target
     * monitor every minute; both look for running cases (Open, In Progress) by their flags.
     */
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->index(['status', 'ack_flag', 'resolve_flag']);
        });
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropIndex(['status', 'ack_flag', 'resolve_flag']);
        });
    }
};
