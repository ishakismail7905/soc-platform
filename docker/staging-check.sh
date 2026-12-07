#!/usr/bin/env bash
# Checks the running staging stack from outside and from inside the website's container
# (Plan 6 Review Focus 1, 4 and 5). Prints evidence for docs/sprints/sprint-6/. Uses fictional data.
cd "$(dirname "$0")/.." || exit 1
fails=0
ca=$(mktemp); trap 'rm -f "$ca"' EXIT
podman exec soc-platform-caddy-1 cat /data/caddy/pki/authorities/local/root.crt > "$ca" 2>/dev/null
url=https://soc.localhost:8443
get() { curl -s --cacert "$ca" "$@"; }
web() { podman exec -u 1337:1000 soc-platform-staging-app-1 "$@" 2>&1 | grep -v oom_score; }
root() { podman exec -i soc-platform-mysql-1 sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot' 2>/dev/null; }
check() { # name, pattern that must be in the text, text
    if grep -qE -- "$2" <<< "$3"; then echo "PASS  $1"; else echo "FAIL  $1"; fails=$((fails + 1)); fi
    grep -E -m1 -- "$2" <<< "$3" | cut -c1-150 | sed 's/\r//; s/^/      /'
}
absent() { if grep -qiE -- "$2" <<< "$3"; then echo "FAIL  $1"; fails=$((fails + 1)); else echo "PASS  $1"; fi; }

echo "Staging check, $(date '+%d %b %Y %H:%M %Z')"
echo; echo '-- HTTPS and headers'
check 'plain HTTP goes to HTTPS' '^Location: https://soc.localhost:8443/login' "$(get -i http://soc.localhost:8081/login)"
page=$(get -i "$url/login")
check 'sign-in page opens over HTTPS' '^HTTP/2 200' "$page"
check 'HSTS' '^strict-transport-security: max-age=31536000' "$page"
check 'CSP' "^content-security-policy: default-src 'self'; script-src 'self'" "$page"
check 'session cookie is secure, HttpOnly, SameSite=strict' 'secure; httponly; samesite=strict' "$(grep -o 'path=/; secure; httponly.*' <<< "$page")"
absent 'no server or PHP version in the headers' '^(server|x-powered-by|via):' "$page"
check 'the .env file is not served' '^HTTP/2 404' "$(get -i "$url/.env")"
check 'a 13 MB upload is refused' '^HTTP/2 413' "$(head -c 13000000 /dev/zero | get -i -X POST --data-binary @- "$url/api/v1/alerts")"

echo; echo '-- Failing closed: the database account is locked for a moment'
echo "ALTER USER 'soc_app'@'%' ACCOUNT LOCK;" | root
broken=$(get -i "$url/login")
echo "ALTER USER 'soc_app'@'%' ACCOUNT UNLOCK;" | root
check 'the error page is generic' 'Something went wrong' "$broken"
absent 'it shows no SQL, path, account or stack trace' 'SQLSTATE|/var/www|soc_app|vendor/|exception' "$broken"
check 'the site is back' '^HTTP/2 200' "$(get -i "$url/login")"

echo; echo '-- Someone who controls the website'
check 'cannot change the code' 'Read-only file system' "$(web touch /var/www/html/app/x)"
check 'does not see the development passwords' '^1 ' "$(web wc -l /var/www/html/.env)"
check 'has no admin password or backup key' '^0$' "$(web sh -c "cat /proc/self/environ .env.staging | tr '\0' '\n' | grep -cE '^(DB_ADMIN_PASSWORD|BACKUP_KEY)='")"
check 'sees no backup, anchor or archive files' '^0$' "$(web sh -c 'cd storage/app/private; find backups anchors archive -type f 2>/dev/null | wc -l')"
web sh -c 'echo planted > storage/framework/views/planted.php' > /dev/null
check 'cannot plant code that the scheduler would run' '^0$' "$(podman exec soc-platform-scheduler-1 sh -c 'ls storage/framework/views | grep -c planted' 2>&1 | grep -v oom_score)"
web rm storage/framework/views/planted.php > /dev/null
for sql in 'TRUNCATE TABLE activity_logs' 'DROP TABLE alerts' 'DROP TRIGGER activity_logs_block_delete' 'ALTER TABLE cases ADD x INT'; do
    check "database refuses: $sql" 'command denied' "$(web php artisan tinker --execute="try { DB::unprepared('$sql'); echo 'ALLOWED'; } catch (Throwable \$e) { echo \$e->getMessage(); }")"
done

echo; echo '-- Ordinary work with the restricted account (simulated alerts, fictional client)'
# A source without a key anyone knows: the simulator uses it from inside.
source=$(docker/staging.sh artisan tinker --execute='$s = App\Models\AlertSource::where("is_internal", false)->first() ?? App\Models\AlertSource::factory()->create(["name" => "Staging check", "client_id" => App\Models\Client::where("code", "CLA")->value("id")]); echo "id=".$s->id;' 2>/dev/null | grep -oE 'id=[0-9]+' | cut -d= -f2)
check 'alerts are stored and correlated' '[0-9]+ ' "$(docker/staging.sh artisan soc:simulate-alerts brute-force --source="$source" 2>/dev/null | grep -iE 'alert')"
check 'a monthly PDF report is made' 'Client A' "$(docker/staging.sh artisan soc:generate-reports monthly 2>/dev/null)"

echo; echo '-- Retention with the two real accounts: one alert dated 100 days ago'
docker/staging.sh artisan tinker --execute='App\Models\Alert::factory()->create(["client_id" => App\Models\Client::value("id"), "title" => "Staging retention check", "received_at" => now()->subDays(100), "detected_at" => now()->subDays(100)]);' > /dev/null 2>&1
check 'the dry run finds it' '^1 alert would be archived' "$(docker/staging.sh artisan soc:retention --dry-run 2>/dev/null)"
check 'it is archived and deleted' 'archived and deleted: 1$' "$(docker/staging.sh artisan soc:retention 2>/dev/null)"
check 'both steps are in the activity log' '^RETENTION_ARCHIVED,RETENTION_PURGED$' "$(docker/staging.sh artisan tinker --execute='echo App\Models\ActivityLog::latest("id")->limit(2)->pluck("event")->reverse()->join(",");' 2>/dev/null)"

echo; echo '-- Audit anchor, backup and restore check'
check 'anchor written' 'Anchored entry|Nothing new' "$(docker/staging.sh artisan soc:audit-anchor 2>/dev/null)"
check 'audit chain' 'OK: [0-9]+ entries' "$(docker/staging.sh artisan soc:audit-verify 2>/dev/null)"
made=$(docker/staging.sh artisan soc:backup 2>/dev/null)
check 'backup' 'Backup [0-9-]+ made' "$made"
check 'restore check' 'Restore check passed' "$(docker/staging.sh artisan soc:restore "$(grep -oE '[0-9]{8}-[0-9]{6}' <<< "$made" | head -1)" 2>/dev/null)"

echo; [ "$fails" -eq 0 ] && echo 'All checks passed.' || { echo "$fails checks FAILED."; exit 1; }
