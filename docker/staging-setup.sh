#!/usr/bin/env bash
# Prepares staging. Safe to run again: existing secrets and data are kept.
#   1. .env.staging from the example, with a new APP_KEY and database password
#   2. the admin database password and BACKUP_KEY in a file outside the project folder
#   3. the staging database and its two accounts (docker/mysql/*.sql)
set -euo pipefail
cd "$(dirname "$0")/.."
umask 077
secrets="${SOC_SECRETS_FILE:-../soc-staging-secrets/admin.env}"

value() { sed -n "s/^$2=//p" "$1" | tail -1 | tr -d '"'; }
fill() { # file, key, new value: only when the key is empty
    if [ -z "$(value "$1" "$2")" ]; then sed -i "s|^$2=.*|$2=$3|" "$1"; echo "  $2 made"; fi
}

[ -f .env.staging ] || cp .env.staging.example .env.staging
fill .env.staging APP_KEY "base64:$(openssl rand -base64 32)"
fill .env.staging DB_PASSWORD "$(openssl rand -hex 24)"
chmod 600 .env.staging

mkdir -p "$(dirname "$secrets")"
[ -f "$secrets" ] || printf 'DB_ADMIN_USERNAME=soc_admin\nDB_ADMIN_PASSWORD=\nBACKUP_KEY=\n' > "$secrets"
fill "$secrets" DB_ADMIN_PASSWORD "$(openssl rand -hex 24)"
fill "$secrets" BACKUP_KEY "$(openssl rand -base64 32)"
chmod 600 "$secrets"

database="$(value .env.staging DB_DATABASE)"
for name in "$database" "$(value .env.staging DB_USERNAME)" "$(value "$secrets" DB_ADMIN_USERNAME)" \
    "$(value .env.staging DB_PASSWORD)" "$(value "$secrets" DB_ADMIN_PASSWORD)"; do
    [[ "$name" =~ ^[A-Za-z0-9_]+$ ]] || { echo 'Database names, accounts and passwords may only hold letters, digits and _.' >&2; exit 1; }
done

# In a GRANT, _ matches any character, so it is written \_ there.
account() { # template, user, password
    sed -e "s/{user}/$2/g" -e "s/{password}/$3/g" -e "s/{database}/${database//_/\\\\_}/g" "$1"
}
{
    echo "CREATE DATABASE IF NOT EXISTS \`$database\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    account docker/mysql/app-user.sql "$(value .env.staging DB_USERNAME)" "$(value .env.staging DB_PASSWORD)"
    account docker/mysql/admin-user.sql "$(value "$secrets" DB_ADMIN_USERNAME)" "$(value "$secrets" DB_ADMIN_PASSWORD)"
} | podman compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot' 2> >(grep -v 'external compose provider' >&2)
echo "Database $database and its accounts are ready."
