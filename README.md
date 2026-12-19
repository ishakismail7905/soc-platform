# Ardia Nexus SOC Management System

A web system that collects security alerts, groups related ones into incidents, and tracks each incident as a case until it is closed. Final year project of Ishak bin Ismail (Universiti Poly-Tech Malaysia) for Ardia Nexus Sdn. Bhd. All data in it is fictional.

Built with Laravel 13 (PHP 8.5), MySQL 8.4, Bootstrap and Chart.js.

**Taking over or fixing something?** Read [docs/maintaining.md](docs/maintaining.md). It says which file to open for which job.

## Run it

You need PHP 8.5, Composer, Node 22 and a MySQL 8.4 server. MySQL is required, because database triggers protect the audit trail.

```bash
cp .env.example .env      # set DB_HOST, DB_PORT, DB_USERNAME, DB_PASSWORD and SEED_PASSWORD (12+ characters)
composer install
php artisan key:generate
npm ci && npm run build
php artisan migrate --seed
php artisan serve --port=8080
php artisan schedule:work   # in a second terminal
```

Open http://localhost:8080.

Without `schedule:work` nothing flags late cases, makes the scheduled reports or cleans up idle sessions.

With Podman, Laravel Sail supplies PHP and MySQL: run `vendor/bin/sail up -d` after `composer install`, then put `vendor/bin/sail` in front of the `artisan` and `npm` commands and leave out `serve`. The HTTPS demo setup is in [docs/operations/staging.md](docs/operations/staging.md).

## Demo accounts

All use the password in `SEED_PASSWORD`. Each must choose a new password at first sign-in, and every role except Client Viewer must set up two-factor authentication.

| Email | Role | Sees |
|---|---|---|
| superadmin@demo.test | Super Admin | Everything |
| nadia@demo.test | IT Manager | All clients |
| aiman@demo.test | SOC Analyst | Clients A and C |
| farah@demo.test | SOC Analyst | Client B |
| hafiz@demo.test | SOC Analyst | Client A |
| viewer.a@demo.test | Client Viewer | Client A's own incidents |
| auditor@demo.test | Auditor | Activity log and closed cases |

## Make some alerts

```bash
php artisan soc:simulate-alerts brute-force --source=<id>
```

The source id is the `id` in the `alert_sources` table; the internal source cannot be used. Other scenarios: `noise`, `same-ip`, `multi-tool` (add `--also=<id>` of a second source of the same client), `spread` and `malware-server`.

To send one the way a real tool does, rotate a key on the Alert Sources page and copy it:

```bash
curl http://localhost:8080/api/v1/alerts \
  -H "Authorization: Bearer <key>" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"alerts": [{"detected_at": "2026-12-19T10:00:00+08:00", "source_tool": "EDR-Console", "title": "Malware on server", "event_type": "malware", "asset": "app-srv-01", "asset_type": "server", "severity": "high"}]}'
```

## Test it

```bash
php artisan test          # needs a database called "testing" and the mysql and mysqldump programs
vendor/bin/pint --test    # code style
```

GitHub runs both on every pull request.

## Documents

| Where | What |
|---|---|
| [docs/maintaining.md](docs/maintaining.md) | Where things are, common changes, what to do when something breaks |
| [docs/review/report-check.md](docs/review/report-check.md) | Every requirement in the report checked against the code |
| [docs/data-dictionary.md](docs/data-dictionary.md) | Every table and column |
| [docs/operations/](docs/operations) | Staging, backup and restore, retention |
| [docs/uat/](docs/uat) | Acceptance test plan and manual test list |
| [docs/sprints/](docs/sprints) | Evidence kept from each sprint |
