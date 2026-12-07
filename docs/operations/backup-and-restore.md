# Backup and restore (NFR-10)

## What a backup holds

`soc:backup` runs every night at 02:00 MYT on staging, and by hand at any time. Each backup is a folder `storage/app/private/backups/<database>/<date-time>/`:

| File | Holds |
|---|---|
| `database.sql.gz.enc` | Every table. Sessions, cache, queue and password-reset tables are restored empty, so an old backup cannot bring back a signed-in session |
| `files.tar.gz.enc` | Case evidence, PDF reports, the alert archive and the audit anchors |
| `manifest.json` | Sizes, SHA-256 hashes and row counts. No client data |

The last 14 are kept. Each backup is logged as `BACKUP_CREATED` with its hashes.

## Encryption

AES-256-CBC with an HMAC-SHA-256 over the whole file, which is checked before anything is decrypted. The data goes from `mysqldump` straight into encryption, so no readable copy is written to disk. The key is `BACKUP_KEY` (32 random bytes). It is not the application key and the website does not have it.

**Keep `BACKUP_KEY` and `APP_KEY` somewhere other than the laptop**, for example in a password manager. Without `BACKUP_KEY` the backups cannot be read. Without `APP_KEY` the two-factor secrets in a restored database cannot be read, and every user must set up 2FA again.

## Check a backup (do this monthly, and before UAT)

```bash
docker/staging.sh artisan soc:backup
docker/staging.sh artisan soc:restore 20261208-020000
```

The check restores into the scratch database `soc_restore_check` and compares the row count of every table, recomputes the activity-log hash chain, compares it with the anchors, and checks every evidence and report file against its recorded hash. Then it drops the scratch database. Success is logged as `BACKUP_RESTORED`.

## Recover for real

A restore never overwrites data: the target must be a database with no tables.

1. Stop the website: `docker/staging.sh stop caddy staging-app`. Keep the damaged database for investigation.
2. Change `DB_DATABASE` in `.env.staging` to a new name, for example `soc_staging2`, and run `docker/staging-setup.sh`. It makes the empty database and gives both accounts their rights on it. Then run `docker/staging.sh up -d scheduler`.
3. Restore into it, with the files in a new folder:
   `docker/staging.sh artisan soc:restore <backup> --from=soc_staging --into=soc_staging2 --files-to=/var/www/html/storage/app/restored`
4. Move `evidence`, `reports`, `archive` and `anchors` from that folder to `storage/app/private`.
5. Run `docker/staging.sh artisan soc:audit-anchor --reset --reason="Restored from backup <name>"`, then `docker/staging.sh artisan soc:audit-verify`.
6. Start the website (`docker/staging.sh up -d`) and check sign-in, a case with evidence, and the activity log.

The old sign-ins are gone on purpose: everybody signs in again.

## Copies outside the laptop

Copying to an external disk is a manual step: copy the whole backup folder and compare `sha256sum` with `manifest.json`. The files are encrypted, so a lost disk does not expose client data as long as the key is not on it.

## Limits to know about

- At most one day of data is lost between nightly backups.
- Backups can hold alerts that retention has since deleted, for up to 14 days.
