<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sprint 5, client portal (FR-14, wireframe 17): the client-facing wording of a case (D-1),
     * append-only client comments (D-3) and the settings table that holds their on/off switch.
     */
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            // Null = the neutral default for the incident's main event type. Never the internal title.
            $table->string('client_summary', 300)->nullable()->after('title');
        });

        Schema::create('case_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_id')->constrained('cases')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->text('body');                          // up to 2000 characters (form validation)
            $table->dateTime('created_at')->useCurrent();

            $table->index(['case_id', 'created_at']);
        });

        // What a client wrote stays written, like case_notes (FR-10).
        DB::unprepared("CREATE TRIGGER case_comments_block_update BEFORE UPDATE ON case_comments
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_comments is append-only'");
        DB::unprepared("CREATE TRIGGER case_comments_block_delete BEFORE DELETE ON case_comments
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'case_comments is append-only'");

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        DB::unprepared('DROP TRIGGER IF EXISTS case_comments_block_update');
        DB::unprepared('DROP TRIGGER IF EXISTS case_comments_block_delete');
        Schema::dropIfExists('case_comments');
        Schema::table('cases', fn (Blueprint $table) => $table->dropColumn('client_summary'));
    }
};
