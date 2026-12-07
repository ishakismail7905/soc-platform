<?php

namespace App\Services;

use App\Support\AuditEvent;
use App\Support\BackupCipher;
use Generator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Encrypted backups and their restore check; the procedure is docs/operations/backup-and-restore.md.
 * One folder per backup: the database, the private files, and a manifest with hashes and row counts.
 */
class BackupService
{
    private const DATABASE = 'database.sql.gz.enc';

    private const FILES = 'files.tar.gz.enc';

    /** Private folders that belong to the records in the database. Backups themselves are not among them. */
    private const FOLDERS = ['anchors', 'archive', 'evidence', 'reports'];

    /** Tables restored empty: an old backup must not bring back signed-in sessions or reset links. */
    private const EMPTY_TABLES = ['cache', 'cache_locks', 'job_batches', 'jobs', 'password_reset_tokens', 'sessions'];

    public function __construct(private ActivityLogger $logger, private AuditChain $chain) {}

    /** @return string the backup's name */
    public function create(): string
    {
        $cipher = new BackupCipher(config('soc.backup_key'));
        $name = now()->format('Ymd-His');
        $folder = $this->folder().'/'.$name;
        if ($this->disk()->exists($folder) || ! $this->disk()->makeDirectory($folder)) {
            throw new RuntimeException("Backup folder {$name} exists already or cannot be made.");
        }

        try {
            // Alerts can arrive during the dump, so the true count lies between these two.
            $before = $this->counts($this->db());
            $cipher->encrypt($this->gzip($this->dump()), $this->disk()->path($folder.'/'.self::DATABASE));
            $after = $this->counts($this->db());
            // Files second: every evidence row in the dump then has its file.
            $cipher->encrypt($this->output($this->tarOfFiles()), $this->disk()->path($folder.'/'.self::FILES));

            $files = [];
            foreach ([self::DATABASE, self::FILES] as $file) {
                $path = $this->disk()->path("{$folder}/{$file}");
                $files[$file] = ['bytes' => filesize($path), 'sha256' => hash_file('sha256', $path)];
            }
            $manifest = json_encode([
                'created_at' => now()->toIso8601String(),
                'database' => $this->db()->getDatabaseName(),
                'files' => $files,
                'rows' => array_map(fn (string $table) => [$before[$table], $after[$table]], array_combine(array_keys($before), array_keys($before))),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            if (! $this->disk()->put("{$folder}/manifest.json", $manifest)) {
                throw new RuntimeException('The backup manifest could not be written.');
            }
            $this->logger->log(AuditEvent::BACKUP_CREATED, null, [
                'backup' => $name,
                'database_sha256' => $files[self::DATABASE]['sha256'],
                'files_sha256' => $files[self::FILES]['sha256'],
            ]);
        } catch (Throwable $e) {
            $this->disk()->deleteDirectory($folder); // half a backup is worse than none: it looks like one
            throw $e;
        }

        $this->prune();

        return $name;
    }

    /**
     * Restore into the scratch database (or an empty one) and check it: row counts, audit chain,
     * anchors, and the hash of every evidence and report file.
     *
     * @return array{entries: int, anchors: int, files: int}
     */
    public function restore(string $name, ?string $into = null, bool $keep = false, ?string $filesTo = null, ?string $from = null): array
    {
        $folder = 'backups/'.($from ?? $this->db()->getDatabaseName()).'/'.$name;
        if (! preg_match('/^\d{8}-\d{6}$/', $name) || ($from !== null && ! preg_match('/^\w{1,64}$/', $from)) || ! $this->disk()->exists("{$folder}/manifest.json")) {
            throw new RuntimeException("No backup called {$name}.");
        }
        $manifest = json_decode($this->disk()->get("{$folder}/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        $cipher = new BackupCipher(config('soc.backup_key'));

        $scratch = $into === null;
        $target = $this->prepareDatabase($into ?? config('soc.restore_database'), $scratch);
        $filesDirectory = $this->prepareDirectory($filesTo);

        try {
            $this->feed($this->client('mysql', ['--default-character-set=utf8mb4', $target->getDatabaseName()], $target),
                $this->withoutDefiners($this->gunzip($cipher->decrypt($this->disk()->path($folder.'/'.self::DATABASE)))));
            $this->feed(new Process(['tar', '-xzf', '-', '--no-same-owner', '-C', $filesDirectory]),
                $cipher->decrypt($this->disk()->path($folder.'/'.self::FILES)));

            $result = $this->checkRestored($target, $manifest, $filesDirectory);
        } finally {
            if ($scratch && ! $keep) {
                $this->db()->statement("DROP DATABASE IF EXISTS `{$target->getDatabaseName()}`");
            }
            if ($filesTo === null) {
                File::deleteDirectory($filesDirectory);
            }
            DB::purge($target->getName());
        }

        $this->logger->log(AuditEvent::BACKUP_RESTORED, null, ['backup' => $name, 'into' => $target->getDatabaseName(), 'check' => 'passed', ...$result]);

        return $result;
    }

    /** @return array{entries: int, anchors: int, files: int} */
    private function checkRestored(Connection $target, array $manifest, string $filesDirectory): array
    {
        $counts = $this->counts($target);
        foreach ($manifest['rows'] as $table => [$before, $after]) {
            $restored = $counts[$table] ?? -1;
            if ($restored < min($before, $after) || $restored > max($before, $after)) {
                throw new RuntimeException("Table {$table}: {$restored} rows restored, {$before} to {$after} expected.");
            }
        }

        $audit = $this->chain->check($target->getName(), $manifest['database'], upToLastRow: true);
        if ($audit['problem'] !== null) {
            throw new RuntimeException("Activity log: {$audit['problem']}");
        }

        $files = 0;
        foreach (['case_evidence', 'reports'] as $table) {
            foreach ($target->table($table)->select('id', 'stored_path', 'sha256')->lazyById() as $row) {
                $path = "{$filesDirectory}/{$row->stored_path}";
                if (! is_file($path) || ! hash_equals($row->sha256, hash_file('sha256', $path))) {
                    throw new RuntimeException("File {$row->stored_path} is missing or does not match its recorded hash.");
                }
                $files++;
            }
        }

        return ['entries' => $audit['entries'], 'anchors' => $audit['anchors'], 'files' => $files];
    }

    private function prepareDatabase(string $database, bool $scratch): Connection
    {
        if (! preg_match('/^\w{1,64}$/', $database)) {
            throw new RuntimeException('The database name may only hold letters, digits and underscores.');
        }
        $live = [$this->db()->getDatabaseName(), DB::connection()->getDatabaseName()];
        if ($scratch && in_array($database, $live, true)) {
            throw new RuntimeException('The scratch database must not be the live one.');
        }
        if ($scratch) {
            $this->db()->statement("DROP DATABASE IF EXISTS `{$database}`");
        }
        if ($this->db()->select('SELECT 1 FROM information_schema.tables WHERE table_schema = ? LIMIT 1', [$database]) !== []) {
            throw new RuntimeException("Database {$database} is not empty. A restore never overwrites data.");
        }
        $this->db()->statement("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        config(['database.connections.soc_restore' => [...$this->db()->getConfig(), 'name' => 'soc_restore', 'database' => $database]]);
        DB::purge('soc_restore');

        return DB::connection('soc_restore');
    }

    private function prepareDirectory(?string $directory): string
    {
        $directory ??= sys_get_temp_dir().'/soc-restore-'.bin2hex(random_bytes(8));
        if (File::exists($directory) && ! File::isEmptyDirectory($directory, true)) {
            throw new RuntimeException("Folder {$directory} is not empty.");
        }
        File::ensureDirectoryExists($directory, 0700);

        return $directory;
    }

    /** The SQL of every table; EMPTY_TABLES without their rows. @return Generator<string> */
    private function dump(): Generator
    {
        $database = $this->db()->getDatabaseName();
        $options = ['--single-transaction', '--no-tablespaces', '--set-gtid-purged=OFF', '--column-statistics=0', '--hex-blob', '--default-character-set=utf8mb4'];

        yield from $this->output($this->client('mysqldump', [...$options,
            ...array_map(fn (string $t) => "--ignore-table={$database}.{$t}", self::EMPTY_TABLES), $database]));
        yield from $this->output($this->client('mysqldump', [...$options, '--no-data', $database, ...self::EMPTY_TABLES]));
    }

    private function tarOfFiles(): Process
    {
        $folders = array_values(array_filter(self::FOLDERS, fn (string $f) => is_dir($this->disk()->path($f))));

        return new Process(['tar', '-czf', '-', '-C', $this->disk()->path(''), ...($folders ?: ['--files-from=/dev/null'])], timeout: 3600);
    }

    /** The password goes in the environment, not on the command line where other users could list it. */
    private function client(string $program, array $arguments, ?Connection $connection = null): Process
    {
        $config = ($connection ?? $this->db())->getConfig();

        // Read again from config, so a changed password is used even on an open connection.
        $password = config('database.connections.'.config('soc.admin_connection').'.password');

        return new Process([$program, "--host={$config['host']}", "--port={$config['port']}", "--user={$config['username']}", ...$arguments],
            env: ['MYSQL_PWD' => $password], timeout: 3600);
    }

    /** @return Generator<string> */
    private function output(Process $process): Generator
    {
        $process->start();
        foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $piece) {
            yield $piece;
        }
        $this->mustSucceed($process);
    }

    /** @param  Generator<string>  $pieces */
    private function feed(Process $process, Generator $pieces): void
    {
        $pieces->current(); // authenticates the file, so a damaged one never reaches the program
        $process->setTimeout(3600);
        $process->setInput($pieces); // taken piece by piece, as fast as the program reads
        $process->run();
        $this->mustSucceed($process);
    }

    private function mustSucceed(Process $process): void
    {
        if (! $process->isSuccessful()) {
            throw new RuntimeException(basename(strtok($process->getCommandLine(), ' '), "'").' failed: '.trim(mb_substr($process->getErrorOutput(), 0, 500)));
        }
    }

    /** @param  iterable<string>  $pieces  @return Generator<string> */
    private function gzip(iterable $pieces): Generator
    {
        $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        foreach ($pieces as $piece) {
            yield deflate_add($gzip, $piece, ZLIB_NO_FLUSH);
        }
        yield deflate_add($gzip, '', ZLIB_FINISH);
    }

    /** @param  iterable<string>  $pieces  @return Generator<string> */
    private function gunzip(iterable $pieces): Generator
    {
        $gzip = inflate_init(ZLIB_ENCODING_GZIP);
        foreach ($pieces as $piece) {
            $plain = inflate_add($gzip, $piece);
            yield $plain === false ? throw new RuntimeException('The backup cannot be unpacked.') : $plain;
        }
        if (inflate_get_status($gzip) !== ZLIB_STREAM_END) {
            throw new RuntimeException('The backup ends too early.');
        }
    }

    /**
     * Triggers are dumped with the account that made them. On a new server that account may not exist,
     * so they are made by the restoring account instead. Only trigger lines: mysqldump never starts a
     * data line like this.
     *
     * @param  iterable<string>  $pieces
     * @return Generator<string>
     */
    private function withoutDefiners(iterable $pieces): Generator
    {
        $rest = '';
        foreach ($pieces as $piece) {
            $rest .= $piece;
            $end = strrpos($rest, "\n");
            if ($end !== false) {
                yield $this->dropDefiner(substr($rest, 0, $end + 1));
                $rest = substr($rest, $end + 1);
            }
        }
        yield $this->dropDefiner($rest);
    }

    private function dropDefiner(string $lines): string
    {
        return preg_replace('~^(/\*!50003 CREATE\*/ )/\*!50017 DEFINER=`[^`]*`@`[^`]*`\*/ ~m', '$1', $lines) ?? throw new RuntimeException('The backup could not be read.');
    }

    /** @return array<string, int> rows per table, without the tables restored empty */
    private function counts(Connection $db): array
    {
        $counts = [];
        foreach (Schema::connection($db->getName())->getTableListing($db->getDatabaseName(), schemaQualified: false) as $table) {
            if (! in_array($table, self::EMPTY_TABLES, true)) {
                $counts[$table] = $db->table($table)->count();
            }
        }

        return $counts;
    }

    private function prune(): void
    {
        $folders = $this->disk()->directories($this->folder());
        sort($folders); // named by time
        foreach (array_slice($folders, 0, -config('soc.backup_copies')) as $old) {
            $this->disk()->deleteDirectory($old);
        }
    }

    private function folder(): string
    {
        return 'backups/'.$this->db()->getDatabaseName();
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
