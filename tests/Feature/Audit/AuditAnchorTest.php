<?php

namespace Tests\Feature\Audit;

use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use App\Support\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The hash chain alone cannot show that its newest rows are gone: what is left still adds up.
 * Anchors keep the latest id and hash outside the database (Plan 6 D-4, Review Focus 3).
 */
class AuditAnchorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // Stands in for a database administrator who removed the triggers: a temporary copy hides the
        // real table for this connection only, has no triggers and does not end the test's transaction.
        // (In two steps, because MySQL will not copy a table to its own name.)
        DB::statement('CREATE TEMPORARY TABLE activity_logs_shape LIKE activity_logs');
        DB::statement('CREATE TEMPORARY TABLE activity_logs LIKE activity_logs_shape');
    }

    protected function tearDown(): void
    {
        DB::statement('DROP TEMPORARY TABLE IF EXISTS activity_logs, activity_logs_shape');
        parent::tearDown();
    }

    public function test_audit_verify_detects_missing_newest_rows_via_anchor(): void
    {
        $this->write(5);
        $this->artisan('soc:audit-anchor')->assertSuccessful();
        $this->artisan('soc:audit-verify')->expectsOutputToContain('OK: 6 entries verified')->assertSuccessful();

        $this->deleteNewest(2);

        $anchored = $this->anchors()[0]['id'];
        $this->artisan('soc:audit-verify')
            ->expectsOutputToContain("MISSING: anchored entry id {$anchored}")
            ->assertFailed();
    }

    public function test_deletion_stays_visible_after_new_rows_are_written(): void
    {
        $this->write(3);
        $this->artisan('soc:audit-anchor');
        $this->deleteNewest(2);
        $this->write(4);

        // No new anchor on top of a damaged log.
        $this->artisan('soc:audit-anchor')->assertFailed();
        $this->assertCount(1, $this->anchors());
        $this->artisan('soc:audit-verify')->assertFailed();
    }

    /** A database administrator could recompute every hash. The chain then adds up, but not to the anchor. */
    public function test_rewritten_chain_does_not_match_the_anchor(): void
    {
        $this->write(3);
        $this->artisan('soc:audit-anchor');

        $rows = DB::table('activity_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $prev = ActivityLogger::GENESIS_HASH;
        foreach ($rows as $i => $row) {
            $row['ip_address'] = $i === 0 ? '203.0.113.99' : $row['ip_address'];
            $hash = app(ActivityLogger::class)->hashRow($prev, $row);
            DB::table('activity_logs')->where('id', $row['id'])->update(['ip_address' => $row['ip_address'], 'prev_hash' => $prev, 'hash' => $hash]);
            $prev = $hash;
        }

        $this->artisan('soc:audit-verify')->expectsOutputToContain('CHANGED: entry id')->assertFailed();
    }

    public function test_anchor_is_logged_and_idle_hours_add_nothing(): void
    {
        $this->write(2);
        $this->artisan('soc:audit-anchor')->assertSuccessful();

        $log = ActivityLog::where('event', 'AUDIT_ANCHORED')->sole();
        $anchor = $this->anchors()[0];
        $this->assertSame([$log->id, $log->hash], [$anchor['id'], $anchor['hash']]);

        $this->artisan('soc:audit-anchor')->expectsOutputToContain('Nothing new')->assertSuccessful();
        $this->assertCount(1, $this->anchors());
        $this->assertSame(1, ActivityLog::where('event', 'AUDIT_ANCHORED')->count());
    }

    public function test_unreadable_anchor_fails_the_check(): void
    {
        $this->write(1);
        $this->artisan('soc:audit-anchor');
        Storage::disk('local')->append($this->file(), 'not json');

        $this->artisan('soc:audit-verify')->expectsOutputToContain('UNREADABLE')->assertFailed();
    }

    public function test_reset_needs_a_reason_and_keeps_the_old_anchors(): void
    {
        $this->write(3);
        $this->artisan('soc:audit-anchor');
        $this->deleteNewest(2);

        $this->artisan('soc:audit-anchor --reset')->assertFailed();
        $this->artisan('soc:audit-anchor', ['--reset' => true, '--reason' => 'Demo data rebuilt'])->assertSuccessful();

        $this->artisan('soc:audit-verify')->assertSuccessful();
        $this->assertSame('Demo data rebuilt', ActivityLog::where('event', 'AUDIT_ANCHORED')->latest('id')->first()->properties['reset_reason']);
        $this->assertNotEmpty(array_filter(Storage::disk('local')->allFiles('anchors'), fn ($f) => str_contains($f, 'retired')));
    }

    private function write(int $rows): void
    {
        for ($i = 0; $i < $rows; $i++) {
            app(ActivityLogger::class)->log(AuditEvent::AUTH_LOGIN, null, ['n' => $i]);
        }
    }

    private function deleteNewest(int $rows): void
    {
        DB::table('activity_logs')->orderByDesc('id')->limit($rows)->delete();
    }

    private function file(): string
    {
        return collect(Storage::disk('local')->allFiles('anchors'))->reject(fn ($f) => str_contains($f, 'retired'))->sole();
    }

    private function anchors(): array
    {
        return array_map(fn ($line) => json_decode($line, true), array_filter(explode("\n", Storage::disk('local')->get($this->file()))));
    }
}
