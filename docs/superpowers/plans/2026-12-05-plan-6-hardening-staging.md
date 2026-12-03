# Plan 6: Staging, Settings, Retention, Backups and Hardening (Sprint 6) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Status:** v1, 4 December 2026, to be built after Plan 5. Ishak approved the `compose.yaml` and `.env` changes this plan needs (3 December 2026): an HTTPS proxy for staging, a restricted application database user, `APP_DEBUG=false` on staging and backups, keeping the local development setup working. Decisions D-1 to D-6 use the proposed defaults until he confirms them.

**Goal:** Make the system ready for staging and UAT: HTTPS staging in Podman on the laptop (NFR-6, NFR-10), the System Settings page (wireframe 18) with configurable retention and the client-portal switch, a documented and scheduled retention and purge procedure (NFR-7), encrypted backups with a tested restore, and the hardening items carried from earlier sprints (application database user without DROP, ALTER or TRUNCATE; periodic anchoring of the latest audit hash; `APP_DEBUG=false`; a real scheduler process; a 15-minute password-confirmation timeout; request-size limits; the deferred minor findings).

**Architecture:** Staging is a Compose profile (`--profile staging`) that adds a Caddy reverse proxy with a locally trusted certificate in front of the existing app container and a scheduler container running `schedule:work`; the development stack without the profile is unchanged. The app connects with a restricted MySQL user; migrations and the retention purge use a separate privileged connection (`mysql_admin`) that is never used by web requests. Settings live in a small `settings` table read through a cached `Settings` service. Retention archives expired alerts to compressed, hash-listed files before deleting them under the privileged connection, logging every step. Backups are `mysqldump` output encrypted with AES-256 (key from `.env`, not the app key), with a SHA-256 manifest and a restore command tested against a scratch database.

**Tech Stack:** Laravel 13.40+, PHP 8.5, MySQL 8.4, Podman Compose, Caddy (official image), PHPUnit on MySQL, Pint. No new Composer or npm dependencies.

**Spec:** FYP1 report Table 3.3: NFR-6 Portability ("Runs in Podman containers on the development laptop for staging and demonstration, and can be moved to a VPS or cloud server later without code changes"), NFR-7 Data Retention ("Configurable: alerts 90 days online and 1 year archived; cases and audit trails at least 2 years"), NFR-8 Privacy and Compliance ("Collect only necessary personal data; design allows later PDPA, RMiT, Cyber Security Act 2024 and ISO/IEC 27001 compliance"), NFR-10 Availability ("Accessible to authorised staff throughout staging and demonstration"), NFR-1 (HTTPS). Wireframe 18. `CLAUDE.md` Sprint 6 bullet and known limitations. Deferred minors from the Sprint 2, 3 and 4 reviews.

## Global Constraints
- Development stays as it is: `sail up -d` without the profile must keep working with the current `.env` (CSP off locally, `APP_DEBUG=true`). Staging uses its own env file (`.env.staging`, never committed; `.env.staging.example` committed without secrets).
- Never weaken an existing control to make staging work; never commit secrets or certificates' private keys.
- The audit log is never purged (it is kept beyond the 2-year minimum and the hash chain must stay whole); cases and their trail are never purged before 2 years.
- Every purge, archive, backup and restore is logged to the activity log (`RETENTION_ARCHIVED`, `RETENTION_PURGED`, `BACKUP_CREATED`, `BACKUP_RESTORED`, `SETTINGS_UPDATED`, `AUDIT_ANCHORED`).
- Everything from Plans 1 to 5 applies.

## Review Focus
1. **The app account cannot destroy evidence.** Through the application's DB credentials, `TRUNCATE activity_logs`, `DROP TABLE alerts`, `ALTER TABLE` and `DROP TRIGGER` all fail. Test (integration, against the restricted user) `test_app_db_user_cannot_drop_truncate_or_alter`.
2. **Purge never touches what it must keep.** Alerts linked to an open or not-yet-2-year-old case are kept even past the alert retention; audit rows are never deleted; the archive file's hash list matches what was deleted. Test `test_retention_keeps_case_evidence_and_never_touches_the_audit_log`.
3. **Truncating the newest audit rows is detected.** Deleting the last N activity-log rows with a privileged account makes `soc:audit-verify` fail against the latest anchor. Test `test_audit_verify_detects_missing_newest_rows_via_anchor`.
4. **Staging fails closed.** With `.env.staging`, debug pages never appear (an exception shows the generic error page), CSP and HSTS headers are present over HTTPS, and plain HTTP redirects to HTTPS. Evidence: curl session against the staging URL.
5. **Backups are usable and private.** A backup restores into a scratch database with the same row counts and a passing `soc:audit-verify`; the backup file is unreadable without the backup key. Evidence: restore check output.

## Decisions for Ishak to confirm
| # | Question | Proposed default |
|---|---|---|
| D-1 | Staging address | `https://soc.localhost:8443` with Caddy's internal CA (trusted on the laptop by installing Caddy's root certificate once) |
| D-2 | Archive format and place | Gzipped JSON lines per month in `storage/app/private/archive/alerts/`, with a SHA-256 manifest; archived files kept until the archive period ends, then deleted and logged |
| D-3 | Backup schedule and copies | Daily 02:00 on staging, keep the last 14; manual `soc:backup` any time; copy to external media is a documented manual step |
| D-4 | Audit anchoring | Every hour the latest hash and row id are written to `storage/app/private/anchors/` and to the application log; documented option to print or email it later |
| D-5 | Settings that are editable | Retention values (within the NFR-7 minimums) and the client-comment switch; account-security values shown read-only (they are pinned by tests) |
| D-6 | Deferred minor findings fixed here | Rotate/revoke row lock (Sprint 2 M-1); error-log labels (M-3); key prefix at receipt (M-4); 401 log-flood guard (M-5); upload dedupe index (M-7); IP-limiter test (M-9); IPv4-mapped IPv6 normalisation (Sprint 3 F6); client-admin lock order (Sprint 3); inline-script guard test for all views |

---

### Task 1: Settings table and System Settings page (wireframe 18)
`settings` (key, value JSON, updated_by, timestamps), `Settings` service with cache and typed getters and defaults matching NFR-7; page `settings.edit` (`can:settings.manage`) with tabs Data retention, Account security (read-only from `config/soc.php`), Client portal (comment switch — if Plan 5 already created the switch, move it here); validation: alerts online 30–365 days, archive up to 1–3 years, cases and audit at least 2 years; reason required; `SETTINGS_UPDATED` from/to. Tests for bounds, permission, logging, and that the portal comment switch takes effect.

### Task 2: Restricted application database user and privileged connection
Compose MySQL init script creating `soc_app` (SELECT, INSERT, UPDATE, DELETE, EXECUTE on the app schema; no DROP, ALTER, CREATE, TRIGGER, INDEX, LOCK TABLES on `activity_logs`) and keeping the root/owner account for migrations; `config/database.php` connection `mysql_admin`; migrations run with `--database=mysql_admin`; documented one-off steps for the existing dev volume (no `sail down -v`). Test `test_app_db_user_cannot_drop_truncate_or_alter` (Review Focus 1), runnable when the restricted user exists (skipped with a clear message otherwise).

### Task 3: Audit anchoring
`soc:audit-anchor` hourly (D-4), `soc:audit-verify` extended to compare against the newest anchor and report missing newest rows. Test Review Focus 3.

### Task 4: Retention and purge
`soc:retention {--dry-run}` daily: archive alerts past the online period (D-2) unless linked to a case that is open or younger than 2 years; delete archived alerts with `mysql_admin` (drop and recreate the alerts delete trigger inside a documented procedure, all logged); delete archive files past the archive period; never touch `activity_logs`. `docs/operations/retention-and-purge.md` describes the procedure. Test Review Focus 2.

### Task 5: Backups and restore
`soc:backup` and `soc:restore {file} {--into=scratch}`: mysqldump through the MySQL container, gzip, AES-256-CBC with HMAC (key `BACKUP_KEY` in `.env`), manifest with SHA-256; retention of 14 copies; restore into a scratch schema and run `soc:audit-verify` there. `docs/operations/backup-and-restore.md`. Evidence Review Focus 5.

### Task 6: HTTPS staging profile
`compose.yaml` profile `staging`: Caddy (TLS internal, HSTS, HTTP→HTTPS, request body limit 12 MB) proxying to the app; a `scheduler` service running `schedule:work`; `.env.staging.example` (`APP_ENV=production`, `APP_DEBUG=false`, `SOC_CSP_ENABLED=true`, `SESSION_SECURE_COOKIE=true`, restricted DB user); TrustProxies limited to the Caddy container network; `auth.password_timeout` 900 seconds; `docs/operations/staging.md` with exact start/stop commands. Evidence Review Focus 4 (curl headers, redirect, generic error page).

### Task 7: Deferred minor findings (D-6)
Each with a failing test first: rotate/revoke row lock; error-log channel labels; store the key prefix on the alert at receipt; per-IP log-once for refused keys with a count; upload dedupe index; IP limiter test; IPv4-mapped IPv6 normalisation at ingestion; client-admin lock order; a test that walks every Blade view and fails on inline `<script>` bodies, `style=` or `on*=` attributes.

### Task 8: Close-out and UAT pack
Suite, Pint, audits, routes, data dictionary, evidence; `docs/uat/` with UAT scenarios and acceptance criteria for Ardia Nexus (to send two weeks before UAT), the NFR-4 timing method, and the client-separation test script; one consolidated manual test checklist for Ishak covering Sprints 2 to 6.

## Known limitations this plan accepts
- Staging runs on the student's laptop; availability (NFR-10) is limited to the demonstration and UAT periods.
- Caddy's internal CA is trusted only on machines where its root certificate is installed.
- Backups stay on the laptop unless copied to external media by hand.
