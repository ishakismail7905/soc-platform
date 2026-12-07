-- The account for migrations, the retention purge and backups (connection mysql_admin).
-- Only the scheduler container has its password; the website never does.
-- soc_restore_check is the scratch database a backup is test-restored into.
CREATE USER IF NOT EXISTS '{user}'@'%' IDENTIFIED BY '{password}';
ALTER USER '{user}'@'%' IDENTIFIED BY '{password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '{user}'@'%';
GRANT ALL PRIVILEGES ON `{database}`.* TO '{user}'@'%';
GRANT ALL PRIVILEGES ON `soc\_restore\_check`.* TO '{user}'@'%';
