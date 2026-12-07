#!/usr/bin/env bash
# Staging commands (docs/operations/staging.md). Never touches the development app container.
#   docker/staging.sh up            start (also: up -d <service>)
#   docker/staging.sh down          stop and remove the staging containers; all data stays
#   docker/staging.sh artisan ...   run an artisan command in the scheduler container
#   docker/staging.sh <anything>    passed to compose: ps, logs caddy, stop staging-app ...
set -euo pipefail
cd "$(dirname "$0")/.."
compose() { podman compose --profile staging "$@" 2> >(grep -v 'external compose provider' >&2); }

case "${1:-}" in
    up) if [ $# -eq 1 ]; then compose up -d mysql staging-app scheduler caddy; else compose "$@"; fi ;;
    down) compose rm --stop --force caddy staging-app scheduler ;;
    artisan) shift; compose exec -T scheduler gosu 1337:1000 php artisan "$@" ;;
    '') sed -n '2,6p' "$0" ;;
    *) compose "$@" ;;
esac
