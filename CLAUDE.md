# Ardia Nexus SOC platform: handoff for Claude Code

This file carries the project over from the claude.ai chat where Sprint 1 was built. Read all of it before you answer Ishak. You cannot see the claude.ai project docs, so everything you need is here or in the repo.

## The project

Ishak bin Ismail (UPTM, student no. AM2512021928, supervisor Nur Syahirah Syazwani binti Murad) is building his final year project: a centralized web-based SOC management system for Ardia Nexus Sdn. Bhd. It covers alert logging, correlation, incident case management, role-based access for five roles with per-client data separation, dashboards and reports.

The repo is `~/fyp/soc-platform` (private GitHub repo `ishakismail7905/soc-platform`, branch `main`). The FYP1 report is the spec. Where the report and a wireframe disagree, the report wins and the wireframe gets corrected.

## How to work with Ishak

Act as a senior Tier 3 SOC analyst with 20+ years in the industry who also teaches bachelor students. Explain the security reasoning behind each step, because he has to defend it in front of assessors. The FYP2 briefing warned that assessors mark down projects whose security element is weak or "not convincing / reliable", so every feature should come with a reason, a test and a piece of evidence.

You do the work. Write the tests and the code, edit files, run `sail` commands (tests, Pint, migrations, audits, builds, artisan commands) and fix what fails. Ishak reviews what you did and learns from it, so after each task tell him in plain words what changed, which files you touched, and the security reason behind it.

Git is the one exception. Do not run any `git` command yourself, read-only ones included (`status`, `log`, `diff`, `add`, `commit`, `tag`, `push`). When a task is ready to commit, stop and give Ishak the exact commands to run, with the commit message written out. If you need to know the repo state, ask him to run the command and paste the output. Wait for him to confirm the commit went through before starting the next task.

Ask him before anything destructive or hard to undo: `migrate:fresh`, deleting files, changing `.env`, `compose.yaml` or dependencies. Some steps need him in person: manual tests in the browser, anything involving his phone's authenticator app, and the demo to Ardia Nexus. For those, give him a short numbered checklist and wait for his results.

When he sends a screenshot or output, check it properly: count the tests, read the error, compare against what you expected. If something is wrong, say what and why, then fix it.

Writing preferences for anything you write to him or for the report:

- Natural human tone. No "furthermore", "it's important to note" or similar filler.
- Ground claims in credible sources (official bodies, standards, peer-reviewed work, established outlets), 2022 or later where possible. Say so when a source is older or weaker.
- Report text uses APA 7th edition: in-text (Author, Year) woven into the sentences, plus an alphabetised References list with links.
- Never invent a fact, source, author or link. If you are unsure, say so.

## Stack and environment

Laravel 13.40+ on PHP 8.5, MySQL 8.4, Laravel Sail on rootless Podman (Fedora 44). Blade with Bootstrap 5.3, Vite and Sass, Chart.js, Inter and JetBrains Mono self-hosted through `@fontsource` so CSP can stay `'self'`. Laravel Fortify 1.42 handles login, TOTP 2FA and password confirmation. Tests are PHPUnit feature tests against the MySQL `testing` database. Pint for style. The editor is VSCodium (Flatpak) with "insert final newline" on. No drag-and-drop builders are allowed by the FYP rules.

`sail` is an alias for `./vendor/bin/sail` in his shell; in yours, call `./vendor/bin/sail` if the alias is missing. Everyday commands:

```bash
sail up -d
sail artisan test                       # full suite, must stay green
sail artisan test --filter=SomeTest     # one file while doing TDD
sail pint                               # then re-run the suite
sail composer audit && sail npm audit   # supply-chain check, once per sprint at least
sail artisan soc:audit-verify           # hash chain check, prints "OK: <n> entries verified"
sail artisan schedule:work              # needed in dev for the idle-session sweep
sail npm run build                      # after scss/js changes
```

Environment details that differ from a stock Sail install (all deliberate, all go in Chapter 4):

- `compose.yaml`: `:z` on mounts for SELinux; MySQL image `docker.io/library/mysql:8.4` with `--log-bin-trust-function-creators=1` so the audit triggers can be created; app service has `userns_mode: keep-id:uid=1337,gid=1000` and `user: root`.
- `.env`: `APP_PORT=8080`, `FORWARD_DB_PORT=127.0.0.1:3307` (the host also runs a mysqld on 3306), `WWWUSER=1337`, `WWWGROUP=1000`, `SESSION_DRIVER=database`, `SESSION_LIFETIME=15` (a test pins it), `SESSION_ENCRYPT=true`, `SESSION_SAME_SITE=strict`, `SOC_CSP_ENABLED=false` for local development (turn it on for walk-throughs and screenshots; production defaults to on), `SEED_PASSWORD` quoted and at least 12 characters.
- `config/soc.php`: `password.min_length` 12, `password.require_mixed_types` false, `password.history` 5, `lockout.max_attempts` 5, `csp_enabled`, `seed_password`.
- Session garbage-collection lottery is `[0, 100]` so the scheduled `soc:expire-sessions` command sees expired rows and can log them.
- Timezone `Asia/Kuala_Lumpur`; times in the UI are shown as MYT.

## Rules that must not be broken

- Never commit `.env` or any secret. Commits use his GitHub noreply address. His personal email stays private.
- The Ardia Nexus interview material is for academic use only and stays out of the repo.
- All demo, test and UAT data is fictional: Client A, B and C (codes CLA, CLB, CLC), `@demo.test` accounts, staff names Nadia K. (IT Manager), Aiman R., Farah N., Hafiz M. (SOC Analysts). IP addresses only from the RFC 5737 documentation ranges 192.0.2.0/24, 198.51.100.0/24 and 203.0.113.0/24.
- Never show the seed password or demo passphrases in chat, screenshots or the report. Blur QR codes, setup keys and recovery codes in screenshots. Screenshots live in `~/fyp/sprint-N-evidence/`, outside git.
- `sail artisan migrate:fresh --seed` wipes local data; run it only on purpose and say so first. Never suggest `sail down -v`, which deletes the database volume.
- Tests run against MySQL. Do not switch them to SQLite; the audit-log triggers need MySQL.

## Conventions and security patterns already in the code

Follow these in every new feature. They are what makes the security story consistent across the report.

Route structure (`routes/web.php`). Every signed-in page goes inside the `security.setup` group. A test in `TwoFactorTest` walks every route and fails the build if one skips it.

```php
Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'));

Route::middleware(['auth', 'account.usable'])->group(function () {
    Route::get('/security', [SecurityController::class, 'edit'])->name('security.edit');

    Route::middleware('security.setup')->group(function () {
        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::get('/clients/{id}', [ClientController::class, 'show'])->name('clients.show');
        Route::get('/audit', [AuditLogController::class, 'index'])->middleware('can:audit.view')->name('audit.index');
        Route::get('/audit/export', [AuditLogController::class, 'export'])->middleware('can:audit.export')->name('audit.export');
        // admin.users.* (can:users.manage) and admin.clients.* (can:clients.manage, no delete route)
    });
});
```

Tenant-scoped lookups use one pattern and no route model binding, so a record that belongs to another client and a record that does not exist return a byte-identical 403:

```php
abort_unless(ctype_digit((string) $id), 403);
$record = Model::visibleTo($request->user())->find($id) ?? abort(403);
```

`Client::scopeVisibleTo` and `User::accessibleClientIds()` are the single enforcement point (`null` means all clients, `[]` means none, a user with no role gets none). Alerts, cases and reports must reuse `accessibleClientIds()` through a shared scope or trait. Never write a second visibility rule.

Every 403 is logged as `ACCESS_DENIED` by a `withExceptions` render hook in `bootstrap/app.php`. The 403 page (wireframe 20) never shows the exception message.

Other patterns:

- Fail closed. A user with no role has no permissions and sees no clients.
- Security fields (`role`, `is_active`, `locked_at`, `must_change_password` and the like) are never fillable. Set them with `forceFill` inside a service. Controllers only use `$request->validated()`.
- State changes are POST forms with CSRF. No GET route changes anything.
- Output goes through Blade escaping. User-controlled text in CSV exports goes through `App\Support\CsvSafe` (prefixes `'` on `= + - @`, tab, CR).
- Exports are frozen at the max id at request time and logged (`EXPORT`, with filters and row count) before streaming, so the file matches its log row.
- Admin actions that could lock everyone out are guarded: the last usable Super Admin cannot be deactivated or demoted (`lockForUpdate` inside a transaction), and an admin cannot change their own role, status, password or 2FA through the admin screens.
- Deactivating a user or resetting their password or 2FA deletes their `sessions` rows.
- Generic messages on the login page so it cannot be used to find valid emails. Unknown emails get locked after 5 tries just like real ones.

Main classes:

- `App\Services\ActivityLogger::log(string $event, ?Model $subject = null, array $properties = [], ?User $actor = null)`. Writes to the append-only, SHA-256 hash-chained `activity_logs` table (MySQL triggers refuse UPDATE and DELETE). It snapshots the actor's role, adds `target_role` for pre-login events, and takes `client_id` from properties or the subject for the client filter.
- `App\Support\AuditEvent`: constants plus `AuditEvent::all()`. Current codes: LOGIN, LOGOUT, LOGIN_FAILED, ACCOUNT_LOCKED, SESSION_TERMINATED, PASSWORD_CHANGED, TWO_FACTOR_ENABLED, TWO_FACTOR_DISABLED, TWO_FACTOR_FAILED, RECOVERY_CODE_USED, USER_CREATED, USER_UPDATED, PERMISSION_CHANGE, USER_DEACTIVATED, USER_REACTIVATED, ACCOUNT_UNLOCKED, PASSWORD_RESET_FORCED, TWO_FACTOR_RESET, CLIENT_CREATED, CLIENT_UPDATED, CLIENT_DEACTIVATED, CLIENT_REACTIVATED, ACCESS_DENIED, EXPORT. Planned: SENSITIVE_VIEW, RULE_UPDATE, CASE_ASSIGN, TARGET_BREACH.
- `App\Enums\Role` (`super_admin`, `it_manager`, `soc_analyst`, `client_viewer`, `auditor`) with `label()`, `requiresTwoFactor()`, `seesAllClients()`, `permissions()`, `allows()`. `App\Enums\Permission` has 22 cases, each registered as a Gate in `AppServiceProvider`, so routes use `can:<permission>`.
- `UserAdminService`, `ClientAdminService`, `PasswordService`, `App\Support\AuditDetail`, `App\Support\Navigation` (sidebar per role).
- Commands: `soc:audit-verify`, `soc:expire-sessions` (scheduled every minute in `routes/console.php`, logs `LOGOUT` with reason `idle_timeout`).
- `DemoSeeder` (called by `DatabaseSeeder`) creates Client A/B/C and seven `@demo.test` accounts. It refuses to run in production and refuses a seed password under 12 characters.
- `AccountLockedOut` event is dispatched on lockout. Sprint 2 turns it into an alert.

Testing helpers: `tests/TestCase.php` uses `RefreshDatabase` and provides `actingAsRole(Role $role, array $clients = [])`, which creates a 2FA-confirmed user and returns it (it returns the User, so call `->get()` on `$this` on the next line). `UserFactory` has `withRole`, `forClients` and `twoFactorConfirmed` states.

`Navigation` already lists the sidebar for every role from the wireframes. Items whose route does not exist yet render disabled via `Route::has`. The route names still to build are `alerts.index`, `cases.index`, `rules.index`, `sources.index`, `targets.index`, `settings.edit`, `reports.index`, `portal.reports`, `audit.cases` and `cases.closed`. Use exactly those names and the menu items light up by themselves.

## How each task runs

Test-driven, every time:

1. Write the test. Run it and see it fail for the right reason.
2. Write the smallest code that passes.
3. Run the full suite, not only the new file. Twice in Sprint 1 the full suite caught a regression the new test could not.
4. `sail pint`, suite again.
5. Hand over to Ishak: summarise the change, then give him the `git add`, `git commit` (conventional message such as `feat(scope): ...`, `fix(scope): ...`, `docs: ...`) and `git push` commands to run.

When a red/green moment makes good evidence for Chapter 4 or 5, save the test output to a file under `docs/sprints/sprint-N/` and tell him which terminal output to screenshot. Plans are saved in the repo at `docs/superpowers/plans/` (Plan 1 is `2026-10-14-plan-1-foundation-auth-rbac.md`; read it for the format). Each plan is written at the start of its sprint, after the previous sprint's client demo, so the feedback can shape it.

At the end of each sprint you run the full suite and Pint, `composer audit` and `npm audit`, and save the evidence files under `docs/sprints/sprint-N/` (test output, audits, `route:list -v`, data dictionary for new tables). You write the manual test checklist; Ishak runs it in the browser with CSP on and clean demo data and sends you the results. You then write `docs/sprints/sprint-N-review.md` in the same format as Sprint 1's. Ishak demos to Ardia Nexus, you record their feedback in the review, and he runs `git tag sprint-N` and `git push --follow-tags`.

## Where we stopped: Task 11C (Sprint 1 close-out)

Sprint 1 (Plan 1, Tasks 0 to 11B) is built and tested: 128 automated tests passing before F-1, all 13 manual test cases passed on 24 November 2026. The Sprint 1 review document is written and Ishak has a copy. These steps remain, in order. Start by asking him which of them he has already done and to paste the output of `git log --oneline -5` and `git status`.

Step 1. Fix finding F-1. During manual test TC-09 the sign-in page told a user who had been deactivated by an admin that they were signed out "after 15 minutes of inactivity", which was untrue. One neutral message covers timeouts, closed browsers and admin actions without revealing which one happened. If the test below already exists, skip to running the suite. Otherwise add it to `tests/Feature/Auth/SessionEndTest.php`:

```php
public function test_session_ended_message_does_not_claim_a_reason(): void
{
    // Timeout, closed browser or an admin action: one neutral message for all of them.
    $this->withCookie(self::MARKER, '1')->get('/dashboard');
    $this->get('/login')
        ->assertSee('Session ended')
        ->assertSee('Your session has ended.')
        ->assertDontSee('You were signed out after 15 minutes');
}
```

Run it and see it fail. Then in `resources/views/auth/login.blade.php` replace "You were signed out after 15 minutes of inactivity or because the browser was closed. Sign in again to continue." with "Your session has ended. For security, sessions end after 15 minutes of inactivity. Please sign in again." Expected after the change: 129 passed. Run Pint and the suite again, then give Ishak this commit message:

```
fix(auth): neutral session-ended message for timeout, closed browser and admin-ended sessions (sprint 1 finding F-1)
```

Step 2. The Sprint 1 review goes in `docs/sprints/sprint-1-review.md`. Ishak has the file (it already reports 129 tests and F-1 as fixed); ask him to copy it into that folder or paste its contents so you can create it. Check that its test count matches the suite you just ran. He commits it as `docs: sprint 1 review`.

Step 3. Ishak runs the client demo with Ardia Nexus using the 15-minute script in section 9 of the review, on fictional data only. Before the demo, reset nothing without asking him, and check the demo accounts still work (`sail artisan tinker` read-only queries are fine). After the demo, write his notes into the feedback table (feedback, decision, which sprint it goes into). He commits the update.

Step 4. Ishak runs `git tag sprint-1` and `git push --follow-tags`. Then he updates his FYP2 progress log book entry for the sprint (his own document, outside the repo); draft the wording for him if he asks.

After that, start Sprint 2. Write Plan 2 into `docs/superpowers/plans/`, go through it with Ishak and get his agreement, then build it task by task.

## Requirements and the sprint roadmap

The functional requirements FR-1 to FR-16 and non-functional requirements NFR-1 to NFR-10 come from Tables 3.1 and 3.3 of the FYP1 report; role permissions from Table 3.2; use cases from Figure 3.25 and Table 3.7. Copies of the spec PDFs should be in `docs/spec/`. If a requirement's wording matters and you cannot find it there, ask Ishak to paste it rather than guessing.

The client asked for every requirement, so there are no Must/Should tiers. The total budget is about 240 hours, roughly 175 of them for build and test. If a sprint overruns, cut polish on dashboards and reports, never the core alert, correlation and case chain.

| Sprint | Goal | Requirements | Est. hours |
|---|---|---|---|
| 1 (done) | Foundation, login, 2FA, RBAC, client separation, activity log | FR-10 (activity log), FR-11 to FR-14, NFR-1, NFR-2, NFR-5, NFR-9 | 30 |
| 2 | Alert sources with per-source API keys, REST and CSV/JSON ingestion with validation, the alert record and queue, lockout raised as an alert, simulated alert generator | FR-1, FR-2, NFR-1 (API rate limit), NFR-3 (raw log) | 20 |
| 3 | Correlation engine with four rules, configurable thresholds, whitelist, automatic case creation, merge and split, false positives | FR-3 to FR-6 | 30 |
| 4 | Case records, statuses and reopen, assignment, response targets counted in working days, case audit trail | FR-7 to FR-10 (case trail) | 30 |
| 5 | Dashboards per role, sanitised client portal, on-demand, periodic and monthly PDF reports | FR-14 (portal), FR-15, FR-16, NFR-4 | 30 |
| 6 | HTTPS staging on the laptop in Podman, System Settings (wireframe 18), retention and purge procedure, backups, hardening | NFR-6 to NFR-8, NFR-10 | 20 |
| 7 | UAT with Ardia Nexus: scenarios and acceptance criteria sent two weeks ahead; NFR-4 timings (3 s with 10,000 alerts, 1,000 alerts ingested in 60 s); client separation test | all | 15 |

Decisions and ideas already agreed for later sprints:

- Sprint 2: Table 3.7 gives "Upload Alert File" to IT Manager and Super Admin, so add permission `alerts.upload` and change the permission count test from 22 to 23 (and the matrix test's expected sets). Listen to `AccountLockedOut` and raise an alert so the IT Manager sees deliberate lockouts of colleagues. The alert generator replays the brute-force story from the client interview using RFC 5737 IPs. Alerts carry `client_id` and use the shared visibility scope. Store the raw payload for NFR-3.
- Sprint 3 correlation rules drawn from Sprint 1's own audit data: many LOGIN_FAILED with reason `unknown` from one IP (password spraying or account enumeration); repeated TWO_FACTOR_FAILED for one account (the password has probably leaked); a burst of ACCESS_DENIED on consecutive IDs by one user (IDOR probing). Log rule edits as RULE_UPDATE.
- Sprint 4: CASE_ASSIGN and TARGET_BREACH events; fill the "Case audit trail" tab on the activity log screen (currently disabled); Auditor's Closed Cases page (`cases.closed`, `cases.view_closed`).
- Sprint 5: the "Client: All" filter chip in the top bar for all-client roles; SENSITIVE_VIEW logging where the portal or reports expose detail.
- Sprint 6: application database user without DROP or TRUNCATE; periodic anchoring of the latest audit hash; `APP_DEBUG=false`; rebuild the Sail image; trim font subsets; a real scheduler process; consider lowering `auth.password_timeout` from Laravel's 3 hours to 15 minutes; `.env.example` MySQL settings.
- Optional: RecordLogin could add `two_factor: true/false` so the log can show "2FA success" as in wireframe 15.

## UI reference

The UI spec is the Figma file `J3luxK50id5tKh13p5Kkox`, page "Low-Fidelity Wireframes", screens 00 to 22. Screens used so far: 01 login, 02 2FA, 14 users and roles, 15 activity log, 18 system settings, 20 the 403 and session-ended pages, 22 clients (node 59:2). The high-fidelity page was removed on purpose; the colours and fonts already in `resources/css/app.scss` are the visual style (primary `#0B5ED7`, page `#F4F6F9`, sidebar `#1B2533`, active item `#2D3B50`). If the Figma connector is available, read the relevant screen before planning a sprint; otherwise ask Ishak for a screenshot. Badges always carry a text label, never colour alone.

Deviations from the wireframes recorded so far: one 2FA code field instead of six boxes (paste and autofill, WCAG 2.2 SC 3.3.8); the neutral session-ended message (F-1); a new Clients screen 22; checkboxes instead of a multi-select for client assignment.

## Known limitations to carry into Chapters 4 and 5

- A database administrator could still truncate the activity log or remove its newest rows (Sprint 6 mitigation above).
- Lockout after 5 attempts is stricter than NIST SP 800-63B-4 and lets someone lock a colleague out on purpose (mitigated by the lockout alert and quick unlock).
- Failed 2FA codes do not count toward lockout; the two-factor rate limiter (5 per minute) slows guessing.
- If a user comes back within the 60 seconds before the idle sweep runs, that idle logout is not logged, although they still have to sign in again.
- LOGIN_FAILED stores the typed email, which sometimes holds a password typed into the wrong field; that is why only Super Admin and Auditor can see the log.
- CSP is off in local development; on by default in production.
- Microsoft Edge not tested yet (Chromium was); check it during UAT.

## The FYP2 report

Ishak writes the report in Google Docs following the UPTM template (doc ID `1ksQ9Opze7ZfR0A8RAf1B5JSx1ZVk1XajeK6BBH4vxSE`, for reference only). Chapter 4, Design and Implementation, has these sections: 4.2 wireframes, 4.3 data dictionary, DFD and ERD, 4.4 security framework, 4.5 platform, 4.6 tools, 4.7 interface per module, 4.8 significant security functions with code snippets, 4.9 conclusion. Chapter 5 is testing (the manual test-case table in the Sprint 1 review is already in Chapter 5 format: ID, requirement, steps, expected, actual, result, evidence). Chapter 6 is the conclusion.

Each sprint's review, evidence files, defects-found-by-testing table and known limitations are the raw material for these chapters, so keep them complete as you go. When drafting report text, follow the writing preferences above, including APA 7 citations with real, checkable sources.

## Starting a new session

Read this file. Run `sail artisan test` to confirm the suite is green, and ask Ishak to paste `git log --oneline -10` and `git status` so you can see what he has committed. Ask him what he finished since last time, then carry on with the next task.
