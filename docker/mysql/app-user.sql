-- The account the website uses (Plan 6, least privilege). It can read and write rows and nothing
-- else: no DROP, ALTER, CREATE, TRIGGER, INDEX or LOCK TABLES. TRUNCATE needs DROP, so it fails too.
-- The append-only triggers still refuse UPDATE and DELETE on the activity log and other evidence.
-- {user}, {password} and {database} are filled in by docker/staging-setup.sh and RestrictedUserTest.
CREATE USER IF NOT EXISTS '{user}'@'%' IDENTIFIED BY '{password}';
ALTER USER '{user}'@'%' IDENTIFIED BY '{password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '{user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `{database}`.* TO '{user}'@'%';
