#!/usr/bin/env bash
# Start of the staging app and scheduler containers: make the folders Laravel needs on the (first
# time empty) storage volumes, then run the given command as the unprivileged user, not as root.
set -euo pipefail
cd /var/www/html/storage
mkdir -p app/private app/public framework/{cache/data,sessions,views} logs
chown "$WWWUSER:$WWWGROUP" . app app/private app/public app/private/* framework framework/* framework/cache/data logs 2>/dev/null || true
cd /var/www/html
umask 077
exec gosu "$WWWUSER:$WWWGROUP" "$@"
