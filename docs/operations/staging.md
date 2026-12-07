# HTTPS staging on the laptop (NFR-1, NFR-6, NFR-10)

Staging runs next to development in the same Podman setup. `sail up -d` starts only development, as before.

| | Development | Staging |
|---|---|---|
| Address | http://localhost:8080 | https://soc.localhost:8443 (http://soc.localhost:8081 redirects) |
| Settings | `.env` | `.env.staging`, plus `~/fyp/soc-staging-secrets/admin.env` for the scheduler only |
| Database | `laravel` | `soc_staging` |
| Error details on screen | Yes | Never |
| CSP, HSTS, secure cookies | Off | On |

## First time

```bash
sail up -d
docker/staging-setup.sh                 # secrets, database, accounts; safe to run again
nano .env.staging                       # SEED_PASSWORD, only if demo accounts are wanted
sail npm run build
docker/staging.sh up
docker/staging.sh artisan migrate --database=mysql_admin --force
docker/staging.sh artisan db:seed --force       # fictional demo accounts for UAT
docker/staging-check.sh                 # every line must say PASS
```

To make the browser trust the certificate, export Caddy's root certificate and import it under "Authorities" in Chromium's or Firefox's certificate settings:

```bash
podman cp soc-platform-caddy-1:/data/caddy/pki/authorities/local/root.crt ~/fyp/soc-staging-root.crt
```

Remove it there after the project. Never click through a certificate warning during a demo: it teaches the wrong habit and assessors will notice.

## Every day

```bash
docker/staging.sh up            # start
docker/staging.sh ps            # status
docker/staging.sh logs caddy    # messages of one container
docker/staging.sh artisan soc:audit-verify
docker/staging.sh down          # stop; all data stays
```

After a code change: `sail npm run build` if styles or scripts changed, `docker/staging.sh artisan migrate --database=mysql_admin --force` if there is a new migration, then `docker/staging.sh restart staging-app scheduler`.

Never run compose with `down -v`. It deletes the databases and the backups.

## What each container may do

| Container | Reaches | Holds | Cannot |
|---|---|---|---|
| `caddy` | `staging-app` only | The certificate | Reach the database |
| `staging-app` (website) | Database as `soc_app` | `APP_KEY`, the `soc_app` password | Change its code; DROP, ALTER or TRUNCATE; read backups, anchors or the archive; see the admin password or `BACKUP_KEY` |
| `scheduler` | Database as `soc_app` and `soc_admin` | Admin password, `BACKUP_KEY`, backups, anchors, archive | Be reached from the network: it listens on nothing |

The scheduler keeps its compiled page templates to itself. They are PHP files, so sharing that folder would let someone who broke into the website run code with the admin password.

The scheduler runs the idle-session sweep and the response-target check every minute, the audit anchor every hour, the backup at 02:00, reports at 07:00 and retention at 08:00 (all MYT). The laptop must be on at those times; a missed job runs at its next time, not later the same day.

## Moving to a server (NFR-6)

No code changes. Change `APP_URL` and the address in the Caddyfile to the real domain and remove `tls internal`, so Caddy gets a public certificate. Set `APP_ENV=production` through compose and rename `.env.staging` to `.env.production`, which also blocks the demo accounts. Replace `php artisan serve` with PHP-FPM.

## Limits to know about

- **Every visitor has the same IP address in the staging log** (10.90.7.10). Podman's default port forwarder for rootless containers replaces the visitor's address before Caddy sees it. The application itself is right: it believes the address only when Caddy passes it on (tested). Limits and detections per IP therefore count all staging visitors together. Podman can keep the address with `rootless_port_forwarder="pasta"` under `[network]` in `~/.config/containers/containers.conf`, but that is marked experimental and changes every container of this user. A server with ordinary port publishing does not have this problem.
- `php artisan serve` uses PHP's built-in web server. It is enough for a demonstration behind Caddy, not for production.
- Staging listens on this laptop only. `STAGING_BIND=0.0.0.0` opens it to the local network; other machines then also need the name `soc.localhost` changed and the root certificate installed.
- One MySQL server holds both databases. The accounts are separate, but a fault in that server stops both.
