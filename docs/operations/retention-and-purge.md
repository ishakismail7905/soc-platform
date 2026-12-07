# Retention and purge procedure (NFR-7)

| Data | Online | Archive | Deleted |
|---|---|---|---|
| Alerts and raw logs | 90 days (35 to 365) | 1 year (1 to 3) | When the archive period ends |
| Alerts linked to a case | Until the case has been over for 2 years (2 to 10) | Then as above | As above |
| Cases, notes, evidence, client comments, reports | Always | No | Never by the system |
| Activity log and case audit trail | Always | No | Never |

The Super Admin changes the values on System Settings. Each change needs a reason and is logged as `SETTINGS_UPDATED`. A value outside the limits is refused by the form, and one typed straight into the database is ignored in favour of the default.

## What runs

`soc:retention` runs every day at 08:00 MYT, after the 07:00 reports. To see what it would do without changing anything:

```bash
sail artisan soc:retention --dry-run
```

For each batch of up to 500 expired alerts the job:

1. Selects and locks alerts received longer ago than the online period. Age counts from when this system received the alert, not from the time the source claims.
2. Leaves out every alert in an incident whose case is open, in progress or resolved, or ended less than the case period ago. An incident without a case keeps its alerts.
3. Writes them, complete with the raw log, to `storage/app/private/archive/alerts/<database>/<year-month>/alerts-….jsonl.gz`. A manifest next to the file lists each alert's id and raw-log hash and the file's SHA-256.
4. Reads both files back and compares them.
5. Writes `RETENTION_ARCHIVED` to the activity log with the file name, SHA-256, count and id range.
6. Deletes exactly those alerts. If the count differs, the whole batch is rolled back.
7. Writes `RETENTION_PURGED`.

Archive files older than the archive period are then deleted, each logged as `RETENTION_PURGED` with its file name and hash. If any step fails, the job stops, the alerts stay, and the error is in the application log.

## Why the website cannot purge

The database trigger `alerts_block_delete` refuses every delete unless the connection has set the purge flag, the account is not the website's (`soc_app`), and the alert is at least 34 days old by the database's own clock. The trigger is never dropped, so there is no moment when alerts are unprotected.

## Checking an archive file

Compare the file with the hash in the activity log (event `RETENTION_ARCHIVED`) and look inside:

```bash
sha256sum alerts-….jsonl.gz
zcat alerts-….jsonl.gz | head -1
```

## Limits to know about

- A report made today for a period older than the online period counts only alerts still online. Reports made at the time keep their original numbers.
- Once a closed case's alerts are purged, the case page stays but lists no alerts. The archive file has them until the archive period ends.
- Archive files are not encrypted on disk. They sit in the same private folder as case evidence and are never served by the website. Copies that leave the laptop should go through the encrypted backup.
