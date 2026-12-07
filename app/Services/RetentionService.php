<?php

namespace App\Services;

use App\Enums\CaseStatus;
use App\Support\AuditEvent;
use App\Support\Settings;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Retention and purge (NFR-7); the procedure is docs/operations/retention-and-purge.md.
 * Works on the alerts table only. Cases, their records and the activity log are never deleted.
 */
class RetentionService
{
    /** Alerts per archive file and per transaction. */
    private const BATCH = 500;

    public function __construct(private ActivityLogger $logger) {}

    public function expiredCount(): int
    {
        return $this->expiredAlerts()->count();
    }

    /** Archive and delete every expired alert. @return int how many */
    public function purgeAlerts(): int
    {
        $total = 0;
        while (($done = $this->purgeBatch()) > 0) {
            $total += $done;
        }

        return $total;
    }

    /** Archive files whose archive period is over. @return list<string> */
    public function expiredArchives(): array
    {
        $years = Settings::fresh(Settings::ALERTS_ARCHIVE_YEARS);

        return array_values(array_filter(
            array_map(fn (string $f) => substr($f, 0, -strlen('.manifest.json')), array_filter(
                $this->disk()->allFiles($this->folder()), fn (string $f) => str_ends_with($f, '.manifest.json')
            )),
            function (string $file) use ($years) {
                $at = json_decode((string) $this->disk()->get("{$file}.manifest.json"), true)['archived_at'] ?? null;

                // An unreadable manifest keeps its file: better too long than too short.
                return is_string($at) && Carbon::parse($at)->addYears($years)->isPast();
            }
        ));
    }

    public function deleteExpiredArchives(): int
    {
        $files = $this->expiredArchives();
        foreach ($files as $file) {
            $manifest = json_decode($this->disk()->get("{$file}.manifest.json"), true);
            $this->logger->log(AuditEvent::RETENTION_PURGED, null, [
                'archive_file' => $file, 'sha256' => $manifest['sha256'], 'alerts' => count($manifest['alerts']),
            ]);
            if (! $this->disk()->delete([$file, "{$file}.manifest.json"])) {
                throw new RuntimeException("Archive file {$file} could not be deleted.");
            }
        }

        return count($files);
    }

    private function purgeBatch(): int
    {
        $file = null;
        try {
            $result = $this->db()->transaction(function () use (&$file) {
                // Locked, so an analyst cannot link one of these to a case while it is being archived.
                $alerts = $this->expiredAlerts()->orderBy('id')->limit(self::BATCH)->lockForUpdate()->get()->all();
                if ($alerts === []) {
                    return null;
                }

                $file = $this->folder().'/'.now()->format('Y-m').'/alerts-'.now()->format('Ymd-His')."-{$alerts[0]->id}-".end($alerts)->id.'.jsonl.gz';
                $sha256 = $this->writeArchive($file, $alerts);

                // Logged before the delete: without this row nothing is removed.
                $facts = ['file' => $file, 'alerts' => count($alerts), 'first_id' => $alerts[0]->id, 'last_id' => end($alerts)->id];
                $this->logger->log(AuditEvent::RETENTION_ARCHIVED, null, [...$facts, 'sha256' => $sha256]);

                if ($this->deleteAlerts(array_column($alerts, 'id')) !== count($alerts)) {
                    throw new RuntimeException('The number of deleted alerts does not match the archive.');
                }

                return $facts;
            });
        } catch (Throwable $e) {
            // The alerts are still in the database, so a half-finished file would only be confusing.
            rescue(fn () => $file && $this->disk()->delete([$file, "{$file}.manifest.json"]), report: false);
            throw $e;
        }

        if ($result === null) {
            return 0;
        }
        $this->logger->log(AuditEvent::RETENTION_PURGED, null, $result);

        return $result['alerts'];
    }

    /**
     * Received longer ago than the online period (our clock, not the source's), and either in no
     * incident or in one whose case ended longer ago than the case period. Written as what may go,
     * so an incident without a case, or a new case status, keeps its alerts.
     */
    private function expiredAlerts(): Builder
    {
        $caseCutoff = now()->subYears(Settings::fresh(Settings::CASES_YEARS));

        return $this->db()->table('alerts')
            ->where('received_at', '<', now()->subDays(Settings::fresh(Settings::ALERTS_ONLINE_DAYS)))
            ->where(fn (Builder $q) => $q->whereNull('incident_id')->orWhereExists(fn (Builder $case) => $case
                ->from('cases')->whereColumn('cases.incident_id', 'alerts.incident_id')
                ->where(fn (Builder $ended) => $ended
                    ->where(fn (Builder $c) => $c->where('cases.status', CaseStatus::Closed->value)->where('cases.closed_at', '<', $caseCutoff))
                    ->orWhere(fn (Builder $c) => $c->whereIn('cases.status', [CaseStatus::Merged->value, CaseStatus::Dismissed->value])
                        ->where('cases.updated_at', '<', $caseCutoff)))));
    }

    /** @param  list<object>  $alerts  @return string the file's SHA-256 */
    private function writeArchive(string $file, array $alerts): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $content = gzencode(implode("\n", array_map(fn (object $a) => json_encode($a, $flags), $alerts))."\n", 9);
        $sha256 = hash('sha256', $content);
        $manifest = json_encode([
            'file' => basename($file),
            'sha256' => $sha256,
            'archived_at' => now()->toIso8601String(),
            'alerts' => array_map(fn (object $a) => ['id' => $a->id, 'raw_hash' => $a->raw_hash], $alerts),
        ], $flags | JSON_PRETTY_PRINT);

        $written = $this->disk()->put($file, $content) && $this->disk()->put("{$file}.manifest.json", $manifest);

        // Read back from disk: only a file that is really there, whole, replaces the rows.
        if (! $written || hash('sha256', (string) $this->disk()->get($file)) !== $sha256
            || $this->disk()->get("{$file}.manifest.json") !== $manifest) {
            throw new RuntimeException('The archive file could not be written and read back. Nothing was deleted.');
        }

        return $sha256;
    }

    /** @param  list<int>  $ids */
    private function deleteAlerts(array $ids): int
    {
        // The alerts_block_delete trigger lets a delete through only while this is set.
        $this->db()->statement('SET @soc_retention_purge = 1');
        try {
            return $this->db()->table('alerts')->whereIn('id', $ids)->delete();
        } finally {
            $this->db()->statement('SET @soc_retention_purge = NULL');
        }
    }

    private function folder(): string
    {
        return 'archive/alerts/'.$this->db()->getDatabaseName();
    }

    private function db(): Connection
    {
        return DB::connection(config('soc.admin_connection'));
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
