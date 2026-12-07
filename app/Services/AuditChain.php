<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Checks the activity log's hash chain, and compares it with anchors kept outside the database.
 *
 * The chain shows a changed or removed row in the middle. It cannot show that the newest rows are
 * gone, or that someone recomputed every hash: what is left still adds up. An anchor is the id and
 * hash of the newest row at one moment, written to a file, so both cases no longer match.
 */
class AuditChain
{
    public function __construct(private ActivityLogger $logger) {}

    /**
     * @param  string|null  $connection  the database to check (null = the normal one)
     * @param  string|null  $anchorsOf  whose anchors to use; default is the checked database's own
     * @param  bool  $upToLastRow  ignore anchors newer than the last row, for a restored older copy
     * @return array{entries: int, anchors: int, problem: ?string}
     */
    public function check(?string $connection = null, ?string $anchorsOf = null, bool $upToLastRow = false): array
    {
        $db = DB::connection($connection);
        $prev = ActivityLogger::GENESIS_HASH;
        $count = 0;

        // Raw rows (no model casts), read in batches of 500 to keep memory low.
        foreach ($db->table('activity_logs')->lazyById(500) as $row) {
            $expected = $this->logger->hashRow($prev, (array) $row);
            if ($row->prev_hash !== $prev || ! hash_equals($expected, $row->hash)) {
                return ['entries' => $count, 'anchors' => 0, 'problem' => "TAMPERED at id {$row->id}"];
            }
            $prev = $row->hash;
            $count++;
        }

        return ['entries' => $count, ...$this->checkAnchors($db, $anchorsOf ?? $db->getDatabaseName(), $upToLastRow)];
    }

    /** Anchors only, which is quick. @return array{anchors: int, problem: ?string} */
    public function checkAnchors(Connection $db, string $database, bool $upToLastRow = false): array
    {
        $lastId = (int) $db->table('activity_logs')->max('id');
        $checked = 0;

        foreach ($this->anchors($database) as $anchor) {
            if ($anchor === null) {
                return ['anchors' => $checked, 'problem' => 'UNREADABLE line in the anchor files'];
            }
            if ($upToLastRow && $anchor['id'] > $lastId) {
                continue;
            }
            $hash = $db->table('activity_logs')->where('id', $anchor['id'])->value('hash');
            if ($hash === null) {
                return ['anchors' => $checked, 'problem' => "MISSING: anchored entry id {$anchor['id']} of {$anchor['at']} is no longer in the log"];
            }
            if (! hash_equals($anchor['hash'], $hash)) {
                return ['anchors' => $checked, 'problem' => "CHANGED: entry id {$anchor['id']} does not match its anchor of {$anchor['at']}"];
            }
            $checked++;
        }

        return ['anchors' => $checked, 'problem' => null];
    }

    /** @return array{id: int, hash: string, at: string}|null the newest anchor */
    public function latestAnchor(string $database): ?array
    {
        $all = $this->anchors($database);

        return $all === [] ? null : end($all);
    }

    public function writeAnchor(string $database, int $id, string $hash): bool
    {
        $line = json_encode(['id' => $id, 'hash' => $hash, 'at' => now()->toIso8601String()]);

        return $this->disk()->append("anchors/{$database}/".now()->format('Y-m').'.jsonl', $line);
    }

    /** Old anchors are set aside, never deleted. */
    public function retireAnchors(string $database): void
    {
        foreach ($this->disk()->files("anchors/{$database}") as $file) {
            $this->disk()->move($file, "anchors/{$database}/retired-".now()->format('Ymd-His').'/'.basename($file));
        }
    }

    /** Oldest first; null for a line that is not an anchor. @return list<array{id: int, hash: string, at: string}|null> */
    private function anchors(string $database): array
    {
        $files = $this->disk()->files("anchors/{$database}");
        sort($files); // YYYY-MM.jsonl

        $anchors = [];
        foreach ($files as $file) {
            foreach (array_filter(explode("\n", (string) $this->disk()->get($file))) as $line) {
                $a = json_decode($line, true);
                $anchors[] = is_array($a) && is_int($a['id'] ?? null) && is_string($a['hash'] ?? null) && is_string($a['at'] ?? null) ? $a : null;
            }
        }

        return $anchors;
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
