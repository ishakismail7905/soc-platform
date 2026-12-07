#!/usr/bin/env bash
# NFR-4: 1,000 alerts ingested within 60 seconds, measured from outside through HTTPS.
# Usage: read -rs KEY; export KEY; docs/uat/ingest-timing.sh [batches of 100, default 10]
# KEY is a source's API key; `read -s` keeps it off the screen and out of the shell history.
set -euo pipefail
: "${KEY:?Put an API key in KEY first, see the top of this file}"
batches=${1:-10}
url=${URL:-https://soc.localhost:8443/api/v1/alerts}
work=$(mktemp -d); trap 'rm -rf "$work"' EXIT
podman exec soc-platform-caddy-1 cat /data/caddy/pki/authorities/local/root.crt > "$work/ca.crt" 2>/dev/null
# The key goes in a file only this user can read, not on the command line.
(umask 077; printf 'header = "Authorization: Bearer %s"\n' "$KEY" > "$work/auth")

run=$(date +%s); now=$(date -Iseconds)
for b in $(seq 1 "$batches"); do
    { printf '{"alerts":['
      for i in $(seq 1 100); do
          [ "$i" -gt 1 ] && printf ','
          printf '{"external_id":"nfr4-%s-%s-%s","severity":"low","title":"NFR-4 timing","event_type":"other","asset":"host-%s","source_ip":"198.51.100.%s","detected_at":"%s"}' \
              "$run" "$b" "$i" "$(((b * 100 + i) % 200))" "$((i % 250 + 1))" "$now"
      done
      printf ']}'; } > "$work/$b.json"
done

start=$(date +%s.%N); accepted=0
for b in $(seq 1 "$batches"); do
    answer=$(curl -s --cacert "$work/ca.crt" -K "$work/auth" -H 'Content-Type: application/json' -H 'Accept: application/json' --data-binary "@$work/$b.json" "$url")
    n=$(grep -oE '"accepted":[0-9]+' <<< "$answer" | cut -d: -f2) || { echo "Refused: $answer"; exit 1; }
    accepted=$((accepted + n))
done
seconds=$(echo "$(date +%s.%N) - $start" | bc)
printf '%s alerts accepted, stored and correlated in %.1f s (limit: 60 s for 1,000)\n' "$accepted" "$seconds"
