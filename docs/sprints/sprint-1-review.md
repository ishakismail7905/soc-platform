# Sprint 1 Review — Foundation, Authentication & Access Control

**Project:** Centralized Web-Based SOC Management System for Ardia Nexus Sdn. Bhd.
**Student:** Ishak bin Ismail (AM2512021928) · **Supervisor:** Nur Syahirah Syazwani binti Murad
**Sprint period:** 12–24 November 2026 · **Plan:** Plan 1 v2 (Tasks 0–11)
**Repository:** private GitHub repository `soc-platform`, tag `sprint-1`

---

## 1. Sprint goal

Stand up the platform and deliver everything the later sprints depend on: secure sign-in (password policy, lockout, TOTP two-factor authentication, 15-minute idle timeout), the five-role permission matrix (Table 3.2), per-client data separation, Super Admin management of users and clients, and a tamper-evident activity log with a read-only viewer.

**Result: goal met.** All Plan 1 features are built, 129 automated tests pass, and 13 manual test cases were run in the browser on clean, fictional demo data. One finding (F-1) was fixed during the review.

## 2. Requirements covered

| Requirement | Delivered in Sprint 1 | Remaining for later sprints |
|---|---|---|
| FR-10 Audit logging | Append-only, SHA-256 hash-chained activity log protected by MySQL triggers; `soc:audit-verify`; read-only viewer with filters; formula-safe CSV extract that is itself logged | Case audit trail (Sprint 4) |
| FR-11 Account security | 12–64 character passwords, no composition rules, last 5 not reusable; lockout after 5 failures (unknown emails treated the same); 15-minute idle timeout with logged idle logouts; forced change of temporary passwords | — |
| FR-12 Two-factor authentication | TOTP, required for Super Admin, IT Manager, SOC Analyst and Auditor, optional for Client Viewer; recovery codes; failed codes logged | — |
| FR-13 User management | Create, edit, deactivate/reactivate, unlock, force password reset, reset 2FA; every change logged with before and after values | — |
| FR-14 Client separation | One scoped lookup (`Client::visibleTo`); identical 403 for another client's record and a missing one; every refusal logged as `ACCESS_DENIED`; clients admin (wireframe 22) | Applied to alerts, cases and reports (Sprints 2–5) |
| NFR-1 Security | Security headers on every response (CSP, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, HSTS over HTTPS); encrypted, HttpOnly, SameSite=strict session cookie; no caching of signed-in pages | HTTPS staging (Sprint 6) |
| NFR-2 Server-side access control | Every route checked on the server (`auth`, `account.usable`, `security.setup`, `can:`); a test fails the build if a signed-in route skips the security gate | — |
| NFR-5 Usability on phones | Responsive layout with an off-canvas menu at phone width | Edge to be tested (see 5) |
| NFR-7 Retention | Users and clients are deactivated, never deleted; no delete route exists | Purge procedure (Sprint 6) |

## 3. Automated testing

**129 tests, all passing** (`docs/sprints/sprint-1/test-output.txt`). Tests are PHPUnit feature tests run against a separate MySQL `testing` database, written test-first: each test was seen failing before the code that makes it pass.

| Area | Test file | Tests |
|---|---|---|
| Environment | SmokeTest, Unit/ExampleTest | 4 |
| Roles and permissions (Table 3.2) | RolePermissionMatrixTest | 12 |
| Client visibility | ClientVisibilityTest | 5 |
| Activity log integrity | ActivityLogTest | 4 |
| Sign-in and passwords | LoginTest, PasswordPolicyTest | 14 |
| Lockout | LockoutTest | 8 |
| Two-factor and security gate | TwoFactorTest | 14 |
| Security headers | HeadersTest | 5 |
| App shell and menus per role | AppShellTest | 12 |
| 403 page and session end | ForbiddenPageTest, SessionEndTest | 7 |
| User administration | UserManagementTest, UserLifecycleTest | 23 |
| Clients and IDOR | ClientIsolationTest, ClientManagementTest | 12 |
| Activity log viewer and export | AuditViewerTest | 9 |
| **Total** | | **129** |

Code style: Laravel Pint applied (70 formatting issues in 95 files fixed, no behaviour change, tests re-run green).

## 4. Manual test cases (browser, clean demo data, CSP enabled)

Run on 24 November 2026 after `migrate:fresh --seed`, in a Firefox private window and Chromium, with the scheduler running.

| ID | Requirement | Steps (summary) | Expected | Actual | Result | Evidence |
|---|---|---|---|---|---|---|
| TC-01 | NFR-1 | `curl -sI /login`; console open on every page | 5 security headers; no CSP errors from the app | 5/5 headers; console clean | Pass | headers.txt, TC-01 |
| TC-02 | FR-11, FR-13 | First sign-in with the seed password | Forced to change password, then to set up 2FA | As expected | Pass | TC-02 |
| TC-03 | FR-12 | Enrol with phone; sign in with 123456, then the real code | Wrong code refused; right code signs in | As expected | Pass | TC-03 |
| TC-04 | FR-13, Ch. 4.7 | Sign in as each role; capture every module | Each role sees exactly its wireframe menu | As expected for all 5 roles | Pass | TC-04 |
| TC-05 | FR-11 | 5 wrong passwords for Hafiz; real password; Super Admin unlocks | Locked on the 5th; real password still refused; unlock restores access; log shows target and role | As expected | Pass | TC-05 |
| TC-06 | FR-11 | 5 wrong passwords for a non-existent email | Same lockout message as a real account | As expected | Pass | TC-06 |
| TC-07 | NFR-2 | IT Manager types `/admin/users` and `/audit` | 403 page; two `ACCESS_DENIED` rows | As expected | Pass | TC-07 |
| TC-08 | FR-14 | Client Viewer opens own client, another client, ID 999 | Own client loads; the other two give an identical 403; both logged | As expected | Pass | TC-08 |
| TC-09 | FR-13 | Super Admin deactivates a signed-in analyst | Session ends at once; next sign-in gets the generic message; logged with reason `inactive` | As expected; message wording issue F-1 | Pass (F-1 fixed) | TC-09 |
| TC-10 | FR-11 | Signed-in window untouched for 16 minutes | "Session ended" on next click; `LOGOUT` with reason `idle_timeout` logged | As expected (logged at about 19:08) | Pass | TC-10 |
| TC-11 | FR-10 | Script typed as login email; filters; direct UPDATE on the log; `soc:audit-verify` | Script shown as text; filters work; UPDATE refused by the database; chain OK | `1644 activity_logs is append-only`; `OK: 29 entries verified` | Pass | TC-11 |
| TC-12 | FR-10 | Export CSV, open in LibreOffice Calc | File opens; `EXPORT` row logged with row count | As expected | Pass | TC-12 |
| TC-13 | NFR-5 | 375 px width in Firefox and Chromium | Menu button replaces sidebar; no page overflow; forms usable | As expected in both | Pass | TC-13 |

Not tested: Microsoft Edge. Chromium, the engine Chrome and Edge are built on, was tested instead; Edge will be checked during UAT (Sprint 7).

## 5. Findings and defects found by testing

Most of these were caught by an automated test before reaching the browser. Each was fixed in the code under test, not by weakening the check.

| # | Found by | What happened | Fix | Lesson |
|---|---|---|---|---|
| 1 | Test (Task 6) | Freshly created users had `is_active = null` in memory, so the fail-closed `account.usable` check logged everyone out | Model defaults matching the database (`$attributes`) | A fail-closed control exposed an incomplete data model |
| 2 | Browser (Task 6) | Logging out landed on Laravel's unstyled welcome page, which also advertised the framework | `/` redirects to sign-in or dashboard; welcome page removed | Removes framework fingerprinting |
| 3 | Browser, CSP (Task 7A) | CSP blocked an inline style on the sign-in page | Style moved to the stylesheet | CSP catches unsafe patterns in our own code |
| 4 | Full suite (Task 7B) | The `/` route was accidentally deleted while editing routes | Restored | Always run the whole suite, not only new tests |
| 5 | Test (Task 7C) | Session lifetime left at 1 minute after a demo | Restored to 15 | FR-11's 15 minutes is pinned by a test |
| 6 | Route-coverage test (Task 8A) | Admin routes placed outside the security gate: a new Super Admin could manage users before securing their own account | Routes moved inside `security.setup` | A structural test written in Task 6 caught a privilege gap in Task 8 |
| 7 | Seeder check (Task 8B) | `.env` silently cut the demo password to 10 characters | Quoted value; seeder refuses under 12 | Fail loudly rather than seed weaker passwords |
| 8 | Test (Task 10) | A test counted newlines instead of lines | Test corrected; code unchanged | Check a test's expectation before changing working code |
| 9 | Dependency audit (Task 3) | 8 Symfony advisories | Packages updated | Supply-chain checks each sprint |
| 10 | Dependency audit (Task 11) | CVE-2026-128083 in Laravel's Concurrency process driver (CVSS 4.0 2.3, low); the app does not use it | Laravel updated to 13.40+ as defence in depth | Read the advisory, judge exposure, then patch |
| F-1 | Manual test TC-09 | After an admin deactivated a signed-in user, the sign-in page said they were signed out "after 15 minutes of inactivity", which was untrue | One neutral message for every way a session ends (test-first) | Stay truthful without revealing why a session was ended |

Several smaller slips (a misnamed file or folder, a lost Save button) were caught by the tests or the class loader and fixed the same day.

## 6. Security controls delivered

| Control | Where | Evidence |
|---|---|---|
| Role-based access (5 roles, 22 permissions) | `Role`/`Permission` enums registered as Gates | RolePermissionMatrixTest; Table 3.2 tab |
| Defence in depth on every page | `auth` → `account.usable` → `security.setup` → `can:` | routes.txt; route-coverage test |
| Client separation / IDOR protection | `Client::visibleTo(...)->find($id) ?? abort(403)` | ClientIsolationTest; TC-08 |
| Lockout and account-enumeration defence | `AuthenticateUser` | LockoutTest; TC-05, TC-06 |
| TOTP 2FA, replay protection | Laravel Fortify | TwoFactorTest; TC-03 |
| Tamper-evident log | Hash chain + MySQL triggers + verifier | ActivityLogTest; TC-11 |
| Stored-XSS defence | Blade escaping + CSP | AuditViewerTest; TC-11 |
| CSV formula-injection defence | `CsvSafe` | AuditViewerTest |
| Browser hardening | `SecurityHeaders` middleware | HeadersTest; headers.txt |
| Mass-assignment protection | Security fields never fillable; `validated()` only | UserManagementTest |
| Supply-chain checks | `composer audit`, `npm audit` | composer-audit.txt, npm-audit.txt |

## 7. Known limitations

- A database administrator could still truncate the whole activity log or remove its newest rows. Mitigation planned for Sprint 6: an application database user without DROP/TRUNCATE rights, and periodic anchoring of the latest hash.
- Lockout after 5 attempts (stricter than NIST SP 800-63B-4) lets someone deliberately lock a colleague out. Mitigated by the `ACCOUNT_LOCKED` event (to become an alert in Sprints 2–3) and quick Super Admin unlock.
- Failed 2FA codes do not count toward lockout; the two-factor rate limit (5 per minute) slows guessing.
- If a user returns within the minute before the idle sweep runs, that idle logout is not logged (they still have to sign in again).
- CSP is switched off in local development so Laravel's error pages work; it is on by default in production.
- Edge not yet tested (UAT).

## 8. Deviations from the design

| Design | Built | Reason |
|---|---|---|
| Wireframe 02: six separate code boxes | One code field with `autocomplete="one-time-code"` | Paste and phone autofill work (WCAG 2.2, SC 3.3.8) |
| Wireframe 20: "signed out after 15 minutes of inactivity" | Neutral "Your session has ended" message (F-1) | The wireframe's reason is not true for admin-ended or browser-closed sessions |
| No Clients screen in wireframes v2 | Wireframe 22 added; Clients item in every Super Admin sidebar | Super Admin needs to manage clients for FR-14 |
| Client multi-select | Checkboxes | Easier to deselect; accessible |

## 9. Client demo (Ardia Nexus)

Demo data is fictional only (Client A/B/C, `@demo.test` accounts), as agreed for UAT.

**Script (about 15 minutes):**
1. Sign-in with 2FA on a phone; the forced password change for a new account.
2. Five wrong passwords lock an account; the Super Admin unlocks it; the log shows who and when.
3. Each role's menu (Super Admin, IT Manager, SOC Analyst, Client Viewer, Auditor).
4. Client separation: the Client Viewer tries another client's record and gets the same page as for a record that doesn't exist; the attempt appears in the log.
5. Deactivating a signed-in user ends their session immediately.
6. Activity log: filters, CSV extract, and the tamper test (the database refuses edits; `soc:audit-verify` stays OK).

**Feedback and change requests:** *(to be filled in after the demo)*

| # | Feedback | Decision | Goes into |
|---|---|---|---|
| | | | |

## 10. Next sprint

**Sprint 2 — alert ingestion:** alert sources with per-source API keys, REST and CSV/JSON ingestion with validation, the alert record and queue, lockout events raised as alerts, and a simulated alert generator using RFC 5737 documentation IP ranges. New permission `alerts.upload` for IT Manager and Super Admin (Table 3.7).

## 11. Evidence index

| File | Content |
|---|---|
| docs/sprints/sprint-1/test-output.txt | Full automated test run |
| docs/sprints/sprint-1/composer-audit.txt, npm-audit.txt | Dependency audits |
| docs/sprints/sprint-1/routes.txt | Every route with its security checks |
| docs/sprints/sprint-1/data-dictionary.txt | Tables, columns, indexes and audit-log triggers |
| docs/sprints/sprint-1/headers.txt | Security response headers with CSP enabled |
| ~/fyp/sprint-1-evidence/ (not in git) | 42 screenshots named by test case (QR codes and recovery codes blurred) |
