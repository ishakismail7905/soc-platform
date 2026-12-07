<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Sprint 5: generated PDF reports (FR-16, wireframe 16). The file is on the private disk. */
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);                    // incident, daily, weekly, monthly_client
            // Null for daily and weekly summaries (all clients) and for an internal case.
            $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('case_id')->nullable()->constrained('cases')->restrictOnDelete();
            $table->date('period_start')->nullable();      // first and last day, both included (MYT)
            $table->date('period_end')->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->restrictOnDelete(); // null = scheduled
            $table->string('stored_path', 255)->unique();  // random name, never shown
            $table->unsignedInteger('size');
            $table->char('sha256', 64);                    // proves the file is the one generated
            $table->dateTime('created_at')->useCurrent();

            $table->index(['client_id', 'type', 'period_start']);

            // One scheduled report per type, client and period, even if two schedulers run at once.
            // Null (no limit) for reports a person generated.
            $table->string('scheduled_key', 60)->nullable()
                ->storedAs("if(generated_by is null, concat(type, ':', ifnull(client_id, 0), ':', period_start), null)");
            $table->unique('scheduled_key');
        });

        // What was reported stays as it was, like case_evidence (FR-10).
        DB::unprepared("CREATE TRIGGER reports_block_update BEFORE UPDATE ON reports
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'reports is append-only'");
        DB::unprepared("CREATE TRIGGER reports_block_delete BEFORE DELETE ON reports
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'reports is append-only'");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS reports_block_update');
        DB::unprepared('DROP TRIGGER IF EXISTS reports_block_delete');
        Schema::dropIfExists('reports');
    }
};
