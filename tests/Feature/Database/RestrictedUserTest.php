<?php

namespace Tests\Feature\Database;

use App\Models\Alert;
use App\Services\ActivityLogger;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * Plan 6 Review Focus 1: with the website's own database account, evidence cannot be destroyed.
 * The account is made from the same grant file staging uses (docker/mysql/app-user.sql), here
 * under a throwaway name on the testing database.
 */
class RestrictedUserTest extends TestCase
{
    private const USER = 'soc_app_test';

    private ?PDO $root = null;

    protected function setUp(): void
    {
        parent::setUp();

        $config = config('database.connections.mysql');
        try {
            // Sail gives MySQL's root account the same password as the development user.
            $this->root = new PDO("mysql:host={$config['host']};port={$config['port']}", 'root', $config['password']);
        } catch (PDOException) {
            $this->markTestSkipped('MySQL root sign-in is needed to create the throwaway account.');
        }

        $password = Str::random(32);
        $sql = strtr(file_get_contents(base_path('docker/mysql/app-user.sql')), [
            '{user}' => self::USER, '{password}' => $password, '{database}' => str_replace('_', '\_', $config['database']),
        ]);
        foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))) as $statement) {
            $this->root->exec($statement);
        }
        config(['database.connections.restricted' => [...$config, 'username' => self::USER, 'password' => $password]]);
    }

    protected function tearDown(): void
    {
        DB::purge('restricted');
        $this->root?->exec("DROP USER IF EXISTS '".self::USER."'@'%'");
        parent::tearDown();
    }

    public function test_app_db_user_cannot_drop_truncate_or_alter(): void
    {
        $refused = [
            'TRUNCATE TABLE activity_logs',
            'DROP TABLE alerts',
            'DROP DATABASE '.config('database.connections.mysql.database'),
            'ALTER TABLE activity_logs ADD COLUMN note INT',
            'DROP TRIGGER activity_logs_block_delete',
            'DROP TRIGGER alerts_block_delete',
            'CREATE TRIGGER soc_probe BEFORE INSERT ON activity_logs FOR EACH ROW SET NEW.ip_address = NULL',
            'CREATE TABLE soc_probe (id INT)',
            'CREATE INDEX soc_probe ON alerts (title)',
            'RENAME TABLE activity_logs TO activity_logs_old',
            'LOCK TABLES activity_logs WRITE',
            "CREATE USER 'soc_probe'@'%' IDENTIFIED BY 'x'",
            'SET GLOBAL log_bin_trust_function_creators = 0',
            'SELECT * FROM mysql.user',
        ];
        foreach ($refused as $statement) {
            try {
                $this->restricted()->unprepared($statement);
                $this->fail("Allowed: {$statement}");
            } catch (QueryException $e) {
                // 1142/1044/1227/1410/1419: access denied for this table, schema, or privilege.
                $this->assertContains($e->errorInfo[1], [1142, 1044, 1227, 1410, 1419], "{$statement}: {$e->getMessage()}");
            }
        }
    }

    /** The account still does the application's ordinary work, and the append-only triggers hold for it. */
    public function test_app_db_user_can_work_but_not_rewrite_the_log(): void
    {
        $db = $this->restricted();
        $db->beginTransaction();
        try {
            $row = ['occurred_at' => now()->format('Y-m-d H:i:s'), 'event' => 'LOGIN', 'properties' => '{}',
                'prev_hash' => ActivityLogger::GENESIS_HASH, 'hash' => str_repeat('a', 64)];
            $id = $db->table('activity_logs')->insertGetId($row);
            $this->assertSame('LOGIN', $db->table('activity_logs')->lockForUpdate()->find($id)->event);

            foreach ([
                fn () => $db->table('activity_logs')->where('id', $id)->update(['event' => 'LOGOUT']),
                fn () => $db->table('activity_logs')->where('id', $id)->delete(),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail('The log could be changed');
                } catch (QueryException $e) {
                    $this->assertStringContainsString('append-only', $e->getMessage());
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    /** The retention job's flag does not help the website's account, even for an alert old enough to purge. */
    public function test_app_db_user_cannot_use_the_retention_flag(): void
    {
        $db = $this->restricted();
        $db->beginTransaction();
        try {
            $id = $db->table('alerts')->insertGetId(Alert::factory()->internal()->make([
                'received_at' => now()->subYear(), 'detected_at' => now()->subYear(),
            ])->getAttributes());
            $db->statement('SET @soc_retention_purge = 1');
            $db->table('alerts')->where('id', $id)->delete();
            $this->fail('The website account could delete an alert');
        } catch (QueryException $e) {
            $this->assertStringContainsString('alerts are append-only', $e->getMessage());
        } finally {
            $db->rollBack();
        }
    }

    /** Migrations, the purge and backups use mysql_admin. Without its own account it is the normal one (development). */
    public function test_admin_connection_is_separate_and_not_the_default(): void
    {
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame(config('database.connections.mysql.database'), config('database.connections.mysql_admin.database'));
        $this->assertNotEmpty(config('database.connections.mysql_admin.username'));
    }

    private function restricted(): Connection
    {
        return DB::connection('restricted');
    }
}
