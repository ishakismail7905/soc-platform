# Maintaining the system

For a person who has to change or repair this system without having built it.

## How an alert becomes a closed case

1. An alert arrives by API (`Api/AlertIngestController`) or file upload (`AlertUploadController`).
2. `AlertIngestor` checks the fields, checks the whitelist and stores the alert. The raw log can never be changed afterwards.
3. `CorrelationEngine` tries the rules in the order R2, R1, R3, R4. A match joins an open incident or opens a new one. A Critical alert, or malware on a server, always gets a case.
4. `IncidentService` opens the incident and its case together. `TargetCalculator` sets the due times.
5. The analyst and the IT Manager work the case. Every step goes through `CaseService`.
6. `soc:check-targets` runs every minute and flags cases that are near or past their target.
7. Each step is written to `activity_logs`, which the database refuses to edit or delete.

## Where to look

| To change | Open |
|---|---|
| What a role may do | `app/Enums/Role.php`, `permissions()`. The Permissions page in the app reads the same list |
| Which clients a person sees | `visibleTo` in `app/Models/Concerns/ScopedToClient.php` |
| Who may act on one case | `app/Policies/IncidentCasePolicy.php` |
| How alerts are grouped | `app/Services/CorrelationEngine.php`. Thresholds and windows are settings in the app |
| Which case status may follow which | `TRANSITIONS` in `app/Services/CaseService.php` |
| Response targets | In the app, Response Targets. The date arithmetic is in `app/Services/TargetCalculator.php` |
| Fields an alert must have | `app/Support/AlertPayload.php` |
| What a client may see | `app/Support/PortalCase.php`. It is an allow-list: anything not listed stays hidden |
| Dashboard numbers | `app/Services/DashboardMetrics.php` |
| Report contents | `app/Services/ReportContents.php` and `resources/views/reports/body/` |
| Sidebar | `app/Support/Navigation.php` |
| Password, lockout and detection limits | `config/soc.php` |
| Scheduled jobs | `routes/console.php` |

A request always goes route, then controller, then service. Controllers check who is asking. Services make the change and write the log.

Codes in comments: `FR-` and `NFR-` are requirements in the report (Tables 3.1 and 3.3). "Wireframe" numbers are the screens in the Figma file. `D-` numbers are design decisions in `docs/superpowers/plans/`; each plan has its own list, so match the sprint. `F-`, `M-` and `I-` are findings from the sprint reviews.

## Make a change safely

1. Branch from `main`.
2. Write a test that fails. Tests are grouped by area in `tests/Feature/`.
3. Change the code, then run `php artisan test` and `vendor/bin/pint`.
4. Open a pull request. GitHub runs the tests. Merge when they pass.

Rules to keep:

- **Never edit a migration that has already run.** Add a new one.
- **Start every query on client data from `visibleTo($user)`.** This is what keeps clients apart.
- **Answer 403 for a record that is missing and for one the user may not see.** A 404 would tell them which numbers exist.
- **Change a case only through `CaseService`, and an incident only through `IncidentService`.** They take the locks and write the log.

## When something breaks

| What you see | What to do |
|---|---|
| Nobody can unlock the only Super Admin | `php artisan soc:unlock-user <email>` on the server |
| Someone lost their phone | Super Admin: Users & Roles, edit the person, reset 2FA |
| Cases are never flagged as late, or scheduled reports are missing | The scheduler is not running. Start `php artisan schedule:work`. A missed report can be made by hand on the Reports page |
| A tool gets 401 | Its key was rotated or revoked, or its client is deactivated. See Alert Sources and Clients |
| A tool gets 422 | A field is missing or wrong. The error log on Alert Sources names it |
| Alerts arrive but no case opens | Open the alert and read its processing trace. It may be whitelisted, or no rule matched |
| Pages have no styling | `npm run build` |
| A page shows "Something went wrong" | `storage/logs/laravel.log` |
| The audit check reports a problem | `php artisan soc:audit-verify` names the first bad row. Do not change anything. Keep the database as it is and compare it with a backup |
| Data is lost or damaged | [operations/backup-and-restore.md](operations/backup-and-restore.md) |

On staging, replace `php artisan` with `docker/staging.sh artisan`.

## Known limits

- Public holidays count as working days in response targets.
- Targets are always counted from when the case opened. If the severity rises later, or a resolved case is returned, the case can be past its target at once.
- Scheduled reports run once, at 07:00. If the machine is off then, they are not made later.
- Escalation is shown inside the system only. There is no email or Telegram.
