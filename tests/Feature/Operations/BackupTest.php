<?php

namespace Tests\Feature\Operations;

use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\IncidentCase;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Backups and the restore check (NFR-10, Plan 6 Review Focus 5). mysqldump cannot see rows inside a
 * test's open transaction, so these tests use a database of their own with committed rows.
 */
class BackupTest extends TestCase
{
    private const SOURCE = 'testing_backup';

    private const SCRATCH = 'testing_restore';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        DB::connection('mysql_admin')->statement('DROP DATABASE IF EXISTS '.self::SOURCE);
        DB::connection('mysql_admin')->statement('CREATE DATABASE '.self::SOURCE);
        config([
            'database.connections.backup_source' => [...config('database.connections.mysql'), 'database' => self::SOURCE],
            'soc.admin_connection' => 'backup_source',
            'soc.backup_key' => base64_encode(random_bytes(32)),
            'soc.restore_database' => self::SCRATCH,
        ]);
        Artisan::call('migrate', ['--database' => 'backup_source', '--force' => true]);
        DB::setDefaultConnection('backup_source');
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('mysql');
        foreach ([self::SOURCE, self::SCRATCH] as $database) {
            DB::connection('mysql_admin')->statement("DROP DATABASE IF EXISTS {$database}");
        }
        parent::tearDown();
    }

    public function test_backup_restores_with_the_same_rows_files_and_a_whole_audit_chain(): void
    {
        for ($i = 0; $i < 5; $i++) {
            app(ActivityLogger::class)->log(AuditEvent::AUTH_LOGIN, null, ['note' => "it's \"quoted\" \\ \n ü {$i}"]);
        }
        Alert::factory()->count(3)->create(['raw_payload' => 'ZQSECRETMARKER']);
        DB::table('sessions')->insert(['id' => 'live-session', 'payload' => 'x', 'last_activity' => time()]);
        Storage::disk('local')->put('evidence/1/file.bin', 'ZQSECRETMARKER evidence');
        $this->artisan('soc:audit-anchor');

        $this->artisan('soc:backup')->assertSuccessful();

        $folder = $this->backups()[0];
        foreach (Storage::disk('local')->files($folder) as $file) {
            $this->assertStringNotContainsString('ZQSECRETMARKER', Storage::disk('local')->get($file));
            $this->assertStringNotContainsString('CREATE TABLE', Storage::disk('local')->get($file));
        }
        $created = ActivityLog::where('event', 'BACKUP_CREATED')->sole();
        $manifest = json_decode(Storage::disk('local')->get("{$folder}/manifest.json"), true);
        $this->assertSame(hash('sha256', Storage::disk('local')->get("{$folder}/database.sql.gz.enc")), $manifest['files']['database.sql.gz.enc']['sha256']);
        $this->assertSame($manifest['files']['database.sql.gz.enc']['sha256'], $created->properties['database_sha256']);

        // Life goes on after the backup: later rows and anchors must not fail the check of an older copy.
        app(ActivityLogger::class)->log(AuditEvent::AUTH_LOGOUT);
        $this->artisan('soc:audit-anchor');

        $this->artisan('soc:restore', ['backup' => basename($folder), '--keep' => true])
            ->expectsOutputToContain('Restore check passed')->assertSuccessful();

        $scratch = DB::connection('mysql_admin');
        $this->assertSame(3, $scratch->table(self::SCRATCH.'.alerts')->where('raw_payload', 'ZQSECRETMARKER')->count());
        $this->assertSame(6, $scratch->table(self::SCRATCH.'.activity_logs')->count());
        $this->assertSame(0, $scratch->table(self::SCRATCH.'.sessions')->count()); // sessions never come back
        $this->assertNotEmpty($scratch->select('SELECT 1 FROM information_schema.triggers WHERE trigger_schema = ? AND trigger_name = ?', [self::SCRATCH, 'activity_logs_block_delete']));
        $this->assertSame(1, ActivityLog::where('event', 'BACKUP_RESTORED')->count());

        // Without --keep no second copy of client data is left behind.
        $this->artisan('soc:restore', ['backup' => basename($folder)])->assertSuccessful();
        $this->assertSame([], $scratch->select('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', [self::SCRATCH]));
    }

    public function test_restore_check_notices_a_missing_evidence_file(): void
    {
        $case = IncidentCase::factory()->create();
        $user = User::factory()->create();
        DB::table('case_evidence')->insert(['case_id' => $case->id, 'user_id' => $user->id, 'original_name' => 'log.txt',
            'stored_path' => 'evidence/1/log.txt', 'mime' => 'text/plain', 'size' => 3, 'sha256' => hash('sha256', 'abc')]);
        Storage::disk('local')->put('evidence/1/log.txt', 'abc');
        $this->artisan('soc:backup');
        $this->artisan('soc:restore', ['backup' => basename($this->backups()[0])])->assertSuccessful();

        Storage::disk('local')->put('evidence/1/log.txt', 'changed');
        $this->travel(1)->minutes();
        $this->artisan('soc:backup');
        $this->artisan('soc:restore', ['backup' => basename($this->backups()[1])])
            ->expectsOutputToContain('evidence/1/log.txt')->assertFailed();
    }

    /** docs/operations/backup-and-restore.md, "Recover for real": the app already points at a new, empty database. */
    public function test_recovery_into_a_new_empty_database(): void
    {
        app(ActivityLogger::class)->log(AuditEvent::AUTH_LOGIN);
        Storage::disk('local')->put('evidence/1/log.txt', 'abc');
        $this->artisan('soc:backup');
        $name = basename($this->backups()[0]);

        DB::connection('mysql_admin')->statement('CREATE DATABASE '.self::SCRATCH);
        config(['database.connections.backup_source.database' => self::SCRATCH, 'soc.restore_database' => 'testing_unused']);
        DB::purge('backup_source');
        $folder = Storage::disk('local')->path('recovered');

        $this->artisan('soc:restore', ['backup' => $name, '--into' => self::SCRATCH, '--files-to' => $folder])->assertFailed();
        $this->artisan('soc:restore', ['backup' => $name, '--from' => self::SOURCE, '--into' => self::SCRATCH, '--files-to' => $folder])
            ->assertSuccessful();

        $this->assertSame('abc', file_get_contents("{$folder}/evidence/1/log.txt"));
        $this->assertSame(['LOGIN', 'BACKUP_RESTORED'], ActivityLog::orderBy('id')->pluck('event')->all()); // in the recovered database
        $this->artisan('soc:audit-verify')->assertSuccessful();
    }

    public function test_damaged_backup_is_refused_and_live_data_is_never_a_target(): void
    {
        $this->artisan('soc:backup')->assertSuccessful();
        $name = basename($this->backups()[0]);

        $this->artisan('soc:restore', ['backup' => $name, '--into' => self::SOURCE])->expectsOutputToContain('not empty')->assertFailed();
        $this->artisan('soc:restore', ['backup' => $name, '--into' => 'bad`name'])->assertFailed();
        $this->artisan('soc:restore', ['backup' => '../'.$name])->assertFailed();

        $file = $this->backups()[0].'/database.sql.gz.enc';
        Storage::disk('local')->put($file, substr(Storage::disk('local')->get($file), 0, -10));
        $this->artisan('soc:restore', ['backup' => $name])->assertFailed();
        $this->assertSame(0, ActivityLog::where('event', 'BACKUP_RESTORED')->count());
    }

    public function test_no_backup_without_a_key_or_after_a_failed_dump(): void
    {
        config(['soc.backup_key' => null]);
        $this->artisan('soc:backup')->expectsOutputToContain('BACKUP_KEY')->assertFailed();

        config(['soc.backup_key' => base64_encode(random_bytes(32)), 'database.connections.backup_source.password' => 'wrong']);
        $this->artisan('soc:backup')->assertFailed();

        $this->assertSame([], $this->backups());
        $this->assertSame(0, ActivityLog::where('event', 'BACKUP_CREATED')->count());
    }

    public function test_the_last_14_backups_are_kept(): void
    {
        $base = 'backups/'.self::SOURCE;
        for ($day = 1; $day <= 15; $day++) {
            Storage::disk('local')->put(sprintf('%s/202611%02d-020000/manifest.json', $base, $day), '{}');
        }

        $this->artisan('soc:backup')->assertSuccessful();

        $kept = array_map('basename', $this->backups());
        $this->assertCount(14, $kept);
        $this->assertSame('20261103-020000', $kept[0]);
    }

    private function backups(): array
    {
        $folders = Storage::disk('local')->directories('backups/'.self::SOURCE);
        sort($folders);

        return $folders;
    }
}
