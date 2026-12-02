# Sprint 2 Review — Alert Ingestion

**Project:** Centralized Web-Based SOC Management System for Ardia Nexus Sdn. Bhd.
**Student:** Ishak bin Ismail (AM2512021928) · **Supervisor:** Nur Syahirah Syazwani binti Murad
**Sprint period:** 3 December 2026 · **Plan:** Plan 2 v3 (Tasks 0–10), `docs/superpowers/plans/2026-12-03-plan-2-alert-ingestion.md`
**Repository:** private GitHub repository `soc-platform`, tag `sprint-2`

---

## 1. Sprint goal

Get alerts into the platform safely: registered alert sources with their own API keys, a REST endpoint and a CSV/JSON upload that share one validation path, an alert record that keeps the raw log unchanged, a client-scoped alert queue and detail page, an ingestion error log, account lockouts raised as alerts, and a simulator for realistic test traffic.

**Result: goal met.** All Plan 2 features are built. 205 automated tests pass (76 new), a fresh reviewer checked the whole sprint (7 important findings, all fixed test-first), and 12 manual test cases passed in a real browser with CSP on. Manual testing found two more defects (F-2, F-3), both fixed.

The Sprint 1 client demo had not taken place when this sprint started, so its feedback could not shape Plan 2. Any change it asks for will be planned into Sprint 3.

## 2. Requirements covered

| Requirement | Delivered in Sprint 2 | Remaining for later sprints |
|---|---|---|
| FR-1 Alert ingestion and validation | REST API with one key per source (shown once, stored as a SHA-256 hash, rotate and permanent revoke); CSV/JSON upload for IT Manager and Super Admin (Table 3.7); one validation path for every channel; invalid alerts rejected one by one; every rejection logged without the refused values | — |
| FR-2 Alert record | Time in MYT (UTC+8) with the source's own timestamp kept; source, client, asset, standard severity with the reported value kept, IPs and port, raw log with its SHA-256, status | Status values beyond New (Sprint 3) |
| FR-11 Lockout raised as a security alert | `AccountLockedOut` becomes an internal alert from the SOC Platform source, visible to all-client roles only | — |
| FR-14 Client separation | Alerts use the same visibility rule as clients (`ScopedToClient` → `accessibleClientIds()`); identical 403 for another client's alert and a missing one; filters and search cannot reach other clients | Cases and reports (Sprints 4–5) |
| NFR-1 Security | Rate limits on the API per IP and per source; identical 401 for every bad key; no session or cookies on the API; new pages CSP-clean | HTTPS staging (Sprint 6) |
| NFR-3 Data integrity | MySQL triggers lock every received column of an alert (only status and severity can change) and refuse deletion; rejects invalid alerts | Retention purge procedure (Sprint 6) |
| NFR-4 Performance | Batches of up to 100 alerts, 60 requests a minute per source (6,000 alerts a minute); simulator can produce 10,000 alerts | Timed measurement (Sprint 7) |

## 3. Automated testing

**205 tests, all passing** (`docs/sprints/sprint-2/test-output.txt`), 76 of them new this sprint. Each new test was seen failing before the code that makes it pass.

| Area | Test file | Tests |
|---|---|---|
| Alert record, client scope, database guard | AlertRecordTest | 8 |
| Alert sources and API keys | AlertSourceManagementTest | 10 |
| Validation and ingestion service | AlertIngestorTest | 8 |
| REST API, keys, rate limits | AlertIngestApiTest | 12 |
| CSV/JSON upload and error log | AlertUploadTest | 15 |
| Alert queue and detail | AlertQueueTest | 14 |
| Lockout raised as an alert | LockoutAlertTest | 4 |
| Simulator | SimulateAlertsTest | 5 |
| **New in Sprint 2** | | **76** |
| Sprint 1 tests (permission matrix now 23 permissions; one app-shell test pointed at a page still unbuilt) | 18 files | 129 |
| **Total** | | **205** |

Code style: Laravel Pint applied after every task, suite re-run green.

A separate check outside PHPUnit proved the fix for review finding I-1. PHPUnit runs every test inside a transaction, so it cannot reproduce two competing transactions. Two separate processes against the MySQL `testing` database produced `1213 Deadlock found` with the old code and succeeded with the new code (`docs/sprints/sprint-2/deadlock-check.txt`).

## 4. Manual test cases (browser, clean demo data, CSP enabled)

Run on 3 December 2026 after `migrate:fresh --seed`, in Chromium (headless, 1440 × 900) driven by Claude Code through Playwright. The API, simulator and database steps were run from the terminal. Sign-in and 2FA enrolment were proven in Sprint 1 (TC-02, TC-03), so for this run the demo accounts were given a random test password and test TOTP secret in the database, discarded afterwards, and the demo data was reset again. Full table with actual results: `docs/sprints/sprint-2/manual-test-results.md`.

| ID | Requirement | Steps (summary) | Expected | Actual | Result | Evidence |
|---|---|---|---|---|---|---|
| TC-14 | FR-1, Table 3.7 | Register a source; reload | Key shown once; only the prefix afterwards; internal source not manageable | As expected; log row holds the prefix only | Pass | TC-14a–c |
| TC-15 | FR-1, NFR-1 | Rotate a key; good batch, mixed batch, made-up key, burst | 201, 201 with item 1 rejected, 401, 429 | As expected; 59 requests accepted in the minute on the dev cache store (see section 7) | Pass | TC-15a, api-curl.txt |
| TC-16 | FR-1 | Ingestion error log | 401, 422, 429 lines; no refused values | As expected | Pass | TC-16 |
| TC-17 | FR-1, Table 3.7 | Excel-style CSV with one bad row | Accepted 2, Rejected 1 with row number; upload logged with SHA-256 | As expected | Pass | TC-17 |
| TC-18 | FR-1 | Same file again; renamed PHP file; 3 MB file | Duplicates skipped; both files refused | As expected; refusals not logged (F-3, fixed) | Pass (F-3 fixed) | TC-18a–d |
| TC-19 | FR-2, FR-14 | Analyst queue (all pages) and detail | Only own clients; reported vs normalised values, raw log, hash, trace | 171 alerts, Client A and C only; detail as expected | Pass | TC-19a–b |
| TC-20 | FR-14, NFR-2 | Foreign alert, missing alert, foreign-client filter | Identical 403s, logged; filter refused | As expected; refused filter returned to a 403 page (F-2, fixed) | Pass (F-2 fixed) | TC-20a–c |
| TC-21 | Table 3.2 | Client Viewer and Auditor open the queue and upload | 403 | 403 on all four | Pass | TC-21 |
| TC-22 | FR-11 | Lock out Hafiz; IT Manager and analyst views | Alert for IT Manager only | As expected | Pass | TC-22a–d |
| TC-23 | FR-3 data | Simulator brute-force and noise | One attacker IP, ends in a success; RFC 5737 IPs only | 9 alerts from 203.0.113.230; 369 IPs, none outside RFC 5737 | Pass | TC-23a–b, simulator-run.txt |
| TC-24 | NFR-3 | Direct SQL changes and delete; audit verify | Refused except status; chain OK | `1644` refusals; status accepted; `OK: 34 entries verified` | Pass | tamper-and-log-check.txt |
| TC-25 | NFR-1 | Console on every new page | No CSP violations | 0 on 8 pages and across the run | Pass | TC-25 |

Not tested: Microsoft Edge (Chromium was), as in Sprint 1; planned for UAT.

## 5. Findings and defects found by testing

| # | Found by | What happened | Fix | Lesson |
|---|---|---|---|---|
| 1 | Full suite (Task 7) | The app-shell test used "Alert Queue" as its example of an unbuilt page; building the queue made it fail | Test pointed at Incident Cases (Sprint 4), check unchanged | A test's example can go out of date while its rule stays right |
| 2 | Code read before the browser (Task 6) | The error-log period filter used an inline `onchange` handler, which CSP blocks | Plain Apply button | Same lesson as Sprint 1 finding 3 |
| 3 | Dependency audit (Task 10) | 13 Composer advisories (Symfony http-kernel, mailer, routing, serializer; webauthn-lib) and 1 high npm advisory (`ws`, dev tool only), all published after Sprint 1's audit | Symfony 8.2.0, webauthn-lib 5.3.17, ws 8.23.1; both audits clean; suite green | New advisories appear every week; audit at every sprint end |
| I-1 | Code review | Two parallel API batches from one source could deadlock (a shared foreign-key lock, then an update of the same source row); one batch was lost with a 500. A failing lockout alert could also break sign-in | `last_seen_at` updated after the commit; the lockout listener can never fail a sign-in | Concurrency bugs need a two-session test; PHPUnit alone cannot show them |
| I-2 | Code review | A JSON number passed the date rule and was stored as a 1970 time; a payload could also supply the "as reported" columns itself | Dates must be ISO 8601 text; reported values are always derived | Validation rules accept more than their names suggest |
| I-3 | Code review | A value such as `1e400` could not be written back, so the raw log was stored empty | Such alerts are refused; very large integers are kept as digits | "Stored unchanged" must be checked, not assumed |
| I-4 | Code review | A CSV saved in Excel's default Windows-1252 caused a 500 and nothing was logged | Files must be UTF-8, with a message naming Excel's "CSV UTF-8" option | Real files come from real tools |
| I-5 | Code review | The tamper trigger locked a list of columns; `source_ip`, title and others could still be edited | New trigger locks every column except status and severity | An allowlist is safer than a blocklist |
| I-6 | Code review | Rotate and permanent revoke had no confirmation, which the plan required | Confirmation box on both | Plan requirements are checked, not remembered |
| I-7 | Code review | `8/11/2026` was read as 11 August | Covered by the ISO 8601 rule (I-2) | Ambiguous dates are refused, not guessed |
| F-2 | Manual test TC-20 | A refused filter returned the user to the previous page (a 403 page), so the message never showed. No data leaked | Filter refusals always return to the queue | Validation on GET pages needs a fixed place to return to |
| F-3 | Manual test TC-18 | Files refused for type or size at form validation were not logged | Those refusals are logged with file name and hash | A rejection can happen before the code that logs rejections runs |

Smaller slips (a helper method name that clashed with Laravel's console `alert()`, one seeder change written before its test and then re-done test-first) were caught the same day.

## 6. Security controls delivered

| Control | Where | Evidence |
|---|---|---|
| One key per source, shown once, hashed | `AlertSourceService` (SHA-256, `hash_equals`) | AlertSourceManagementTest; TC-14 |
| Identical 401 for every bad key | `AuthenticateAlertSource` | AlertIngestApiTest; TC-15 |
| Client taken from the key, never the payload | `AlertIngestor` | AlertIngestApiTest, AlertUploadTest |
| Rate limiting per IP and per source, logged once a minute | `AppServiceProvider` limiters | AlertIngestApiTest; TC-15, TC-16 |
| One validation path, per-alert rejection | `AlertPayload::check` | AlertIngestorTest |
| Every rejection logged, never its values | `AlertIngestor::rejected`, `AlertUploadRequest` | AlertIngestorTest, AlertUploadTest; TC-16, TC-18 |
| Raw log unchanged and hashed; alerts append-only | MySQL triggers `alerts_block_raw_update`, `alerts_block_delete` | AlertRecordTest; TC-24 |
| Client separation and IDOR protection on alerts | `ScopedToClient` + scoped lookup pattern | AlertQueueTest; TC-19, TC-20 |
| Upload hardening | Extension and content type, 2 MB, 1,000 rows, UTF-8 only, file hash logged | AlertUploadTest; TC-17, TC-18 |
| Stored-XSS and CSV-formula safety | Blade escaping; CSP | AlertQueueTest; TC-25 |
| Platform events through the same path | `RaiseLockoutAlert` + internal source | LockoutAlertTest; TC-22 |
| Fictional data only | `DocumentationIp` (RFC 5737) in the simulator and factories | SimulateAlertsTest; TC-23 |
| Supply-chain checks | `composer audit`, `npm audit` | composer-audit.txt, npm-audit.txt |

## 7. Known limitations

- The raw log of an API or JSON alert is the alert re-encoded from the decoded request, not the exact bytes received (whitespace and key order may differ, and `{}` becomes `[]`). Its hash proves it has not changed since it was received.
- The delete trigger will block the Sprint 6 retention purge (NFR-7: alerts 90 days online, 1 year archived). The purge procedure must archive first, then drop and recreate the trigger under a privileged account, and log that it did so. A migration that adds a column to `alerts` must recreate the lock trigger.
- Upload de-duplication is checked in code, not by a unique index, so two uploads of the same file at the same instant could both pass; the file hash in the log makes this easy to spot. That check also has no index yet (needed before the NFR-4 timing tests).
- The per-source limit admitted 59 requests a minute on the database cache store against a configured 60 (the automated test shows 60). It errs on the strict side; to be investigated in Sprint 6.
- API keys travel over plain HTTP until HTTPS staging in Sprint 6. The 1 MB body check runs after PHP has read the body; a web-server limit is planned for Sprint 6.
- Every refused API key writes one hash-chained log row; a flood from many IPs could grow the log quickly.
- An alert's detail page shows the source's current key prefix, which changes after a rotation.
- Rotate and revoke are not locked against a double-click (two keys could be issued).
- Request IPs are as Laravel sees them: from the laptop this is the Podman gateway (`10.89.0.3`). Behind a proxy it depends on the trusted-proxy settings (Sprint 6).
- Edge not yet tested (UAT).

## 8. Deviations from the design

| Design | Built | Reason |
|---|---|---|
| Wireframe 09: upload "Accepted / Rejected" counts | Per-alert validation on the API and uploads | Matches FR-1 and NFR-3 ("reject invalid alerts", per alert); retries are safe because of `external_id` de-duplication |
| Wireframe 09: key shown as `sk_••••7f2a` (last 4) | `anx_<prefix>_••••` (first 8) | Identifies the key without keeping any part of the secret |
| Wireframe 09: Manage = rotate or revoke | Rotate and permanent revoke, each with a confirmation box | A revoked key can never quietly return; one mis-click is not enough |
| Wireframe 09: upload chooses a client | Upload chooses a client; each row names its `source_tool` | Files come from tools without an API key; FR-2's "source" is kept per row |
| Wireframe 09: error reason `Invalid severity "urgent"` | Field and rule only | Refused values may hold attacker text, personal data or secrets |
| Wireframe 06: severity "reported → normalised", event time (source) | Both stored and shown | "Given a standard severity" while keeping what the source said |
| Wireframe 06: processing trace (Figure 3.26) | First three steps; the rest arrive in Sprints 3 and 4 | Shows the flowchart running on real data |
| Wireframe 05: Suppressed and False positives tabs, row checkboxes; wireframe 06: analyst actions | Not built yet (tabs shown disabled) | Sprint 3 (FR-4, FR-6) |
| Wireframes 05 and 06: `10.x` destination addresses | RFC 5737 addresses in all demo and simulated data | Project rule for fictional data |
| Section 3.5.3.1: platform events "through the same API under their own source key" | Same source record, validation and ingestion service, in-process | Same checks and raw log, no network hop that can fail, no usable internal key stored anywhere |
| Plan: dates in any format PHP accepts | ISO 8601 only | `8/11/2026` is ambiguous; a number is not a date (review I-2, I-7) |

## 9. Client demo (Ardia Nexus)

Demo data is fictional only (Client A/B/C, `@demo.test` accounts, RFC 5737 addresses). Before the demo: enrol 2FA again for the internal accounts, set `SOC_CSP_ENABLED=true`, and rotate the VPN-GW key in Alert Sources to use it in step 2 (never on screen).

**Script (about 15 minutes):**
1. Alert Sources: register a source; the key is shown once and only its prefix afterwards.
2. Send alerts with `curl`: a good batch, a batch with one bad alert, a wrong key, then a burst until the rate limit answers 429. Show the ingestion error log: every refusal, never the refused values.
3. Upload a CSV saved from Excel with one bad row: accepted and rejected counts with the row number; upload it again to show duplicates skipped.
4. Run the brute-force simulator and show the story in the queue: one attacker IP, failures, then a successful login (the rule that groups these comes in Sprint 3).
5. Alert detail: reported vs normalised severity, source time vs MYT, raw log with its hash, processing trace.
6. Client separation: an analyst sees only their clients; another client's alert gives the same 403 as a missing one.
7. Lock out an account: the IT Manager sees the lockout alert, the analyst does not.
8. Tamper test: the database refuses to change or delete an alert; `soc:audit-verify` stays OK.

**Feedback and change requests:** *(to be filled in after the demo)*

| # | Feedback | Decision | Goes into |
|---|---|---|---|
| | | | |

## 10. Next sprint

**Sprint 3 — correlation:** rules R1 to R4 (same IP within 15 minutes, brute force of 5 failures in 5 minutes, same host within 30 minutes, same event on 3 or more hosts within an hour) with configurable thresholds and an IP whitelist (FR-3, FR-4); automatic case creation for Critical alerts and malware on a server, with no duplicate cases (FR-5); analyst false positives, merge and split (FR-6); `RULE_UPDATE` logging; the Suppressed and False positives tabs and the rest of the processing trace. Carried over: the deferred items in section 7 that touch ingestion (upload de-duplication index, key-rotation locking).

## 11. Evidence index

| File | Content |
|---|---|
| docs/sprints/sprint-2/test-output.txt | Full automated test run (205 tests) |
| docs/sprints/sprint-2/composer-audit.txt, npm-audit.txt | Dependency audits after the updates (clean) |
| docs/sprints/sprint-2/routes.txt | Every route with its middleware |
| docs/sprints/sprint-2/data-dictionary.txt | `alert_sources` and `alerts` with indexes, foreign keys and triggers |
| docs/sprints/sprint-2/deadlock-check.txt | Two-process MySQL test for review finding I-1 |
| docs/sprints/sprint-2/api-curl.txt | TC-15 API calls (key masked) |
| docs/sprints/sprint-2/simulator-run.txt | TC-23 simulator output and RFC 5737 check |
| docs/sprints/sprint-2/tamper-and-log-check.txt | TC-24 database refusals, audit chain check, activity-log rows |
| docs/sprints/sprint-2/manual-test-checklist.md, manual-test-results.md | Manual test steps and full results |
| ~/fyp/sprint-2-evidence/ (not in git) | 24 screenshots named by test case (API keys blurred) |
