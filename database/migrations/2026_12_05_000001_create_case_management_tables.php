<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprint 4: the full case record (FR-7, FR-8), append-only notes and evidence (FR-10)
     * and response targets by severity, adjustable per client (FR-9).
     */
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->string('title', 200)->nullable()->after('client_id');

            // FR-8: the IT Manager assigns; who and when are recorded (Figure 3.27).
            $table->foreignId('assigned_to')->nullable()->after('status')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->after('assigned_to')->constrained('users')->restrictOnDelete();
            $table->dateTime('assigned_at')->nullable()->after('assigned_by');
            $table->dateTime('acknowledged_at')->nullable()->after('assigned_at');

            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();

            // FR-7: root cause and resolution; lessons learned per Section 3.5.3.2.
            $table->text('root_cause')->nullable();
            $table->text('resolution_summary')->nullable();
            $table->text('lessons_learned')->nullable();

            // FR-7: null = not assessed yet, then yes or no.
            $table->boolean('client_data_involved')->nullable();
            $table->dateTime('client_notified_at')->nullable();
            $table->foreignId('client_notified_by')->nullable()->constrained('users')->restrictOnDelete();

            // D-6: once the IT Manager sets severity by hand, correlation stops recalculating it.
            $table->boolean('severity_manual')->default(false);

            // FR-9: due times fixed when the case opens (or reopens); flags none/near/breached/met.
            $table->dateTime('ack_due_at')->nullable();
            $table->dateTime('resolve_due_at')->nullable();
            $table->string('ack_flag', 10)->default('none');
            $table->string('resolve_flag', 10)->default('none');
            $table->unsignedSmallInteger('reopened_count')->default(0);

            $table->index(['assigned_to', 'status']);
        });

        // Existing cases take their incident's title, then the column becomes required.
        DB::statement('UPDATE cases c JOIN incidents i ON i.id = c.incident_id SET c.title = i.title');
        Schema::table('cases', function (Blueprint $table) {
            $table->string('title', 200)->nullable(false)->change();
        });

        Schema::create('case_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);                    // note, action, return_comment
            $table->text('body');                          // up to 5000 characters (form validation)
            $table->dateTime('created_at')->useCurrent();

            $table->index(['case_id', 'created_at']);
        });

        Schema::create('case_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('original_name', 255);          // shown to people, never used as a path
            $table->string('stored_path', 255)->unique();  // random name on the private disk
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->char('sha256', 64);                    // proves the file is the one uploaded
            $table->dateTime('created_at')->useCurrent();

            $table->index(['case_id', 'created_at']);
        });

        // FR-10: what was written about a case stays written. Same two layers as activity_logs.
        foreach (['case_notes', 'case_evidence'] as $name) {
            DB::unprepared("CREATE TRIGGER {$name}_block_update BEFORE UPDATE ON {$name}
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$name} is append-only'");
            DB::unprepared("CREATE TRIGGER {$name}_block_delete BEFORE DELETE ON {$name}
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$name} is append-only'");
        }

        Schema::create('response_targets', function (Blueprint $table) {
            $table->id();
            // Null = the default for every client; a row with a client is that client's override.
            $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('severity', 10);
            $table->unsignedSmallInteger('ack_value');
            $table->string('ack_unit', 20);                // minutes, hours, working_days
            $table->unsignedSmallInteger('resolve_value');
            $table->string('resolve_unit', 20);
            $table->string('reason', 500)->nullable();     // required for overrides (service rule)
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            // MySQL lets a unique index hold many NULLs, so the defaults are keyed on client 0.
            $table->unsignedBigInteger('client_key')->storedAs('ifnull(client_id, 0)');
            $table->unique(['client_key', 'severity']);
        });

        // FR-9 defaults, word for word.
        $now = now();
        DB::table('response_targets')->insert([
            ['client_id' => null, 'severity' => 'critical', 'ack_value' => 15, 'ack_unit' => 'minutes', 'resolve_value' => 4, 'resolve_unit' => 'hours', 'created_at' => $now, 'updated_at' => $now],
            ['client_id' => null, 'severity' => 'high', 'ack_value' => 1, 'ack_unit' => 'hours', 'resolve_value' => 24, 'resolve_unit' => 'hours', 'created_at' => $now, 'updated_at' => $now],
            ['client_id' => null, 'severity' => 'medium', 'ack_value' => 4, 'ack_unit' => 'hours', 'resolve_value' => 3, 'resolve_unit' => 'working_days', 'created_at' => $now, 'updated_at' => $now],
            ['client_id' => null, 'severity' => 'low', 'ack_value' => 1, 'ack_unit' => 'working_days', 'resolve_value' => 7, 'resolve_unit' => 'working_days', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('response_targets');
        foreach (['case_notes', 'case_evidence'] as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}_block_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}_block_delete");
        }
        Schema::dropIfExists('case_evidence');
        Schema::dropIfExists('case_notes');

        $userColumns = ['assigned_to', 'assigned_by', 'resolved_by', 'closed_by', 'client_notified_by'];
        Schema::table('cases', function (Blueprint $table) use ($userColumns) {
            foreach ($userColumns as $column) {
                $table->dropForeign([$column]);
            }
        });
        Schema::table('cases', function (Blueprint $table) use ($userColumns) {
            $table->dropIndex(['assigned_to', 'status']);
            $table->dropColumn([
                ...$userColumns, 'title', 'assigned_at', 'acknowledged_at', 'resolved_at', 'closed_at', 'root_cause',
                'resolution_summary', 'lessons_learned', 'client_data_involved', 'client_notified_at',
                'severity_manual', 'ack_due_at', 'resolve_due_at', 'ack_flag', 'resolve_flag', 'reopened_count',
            ]);
        });
    }
};
