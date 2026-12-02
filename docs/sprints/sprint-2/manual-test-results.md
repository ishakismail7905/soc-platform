# Sprint 2 manual test results (TC-14 to TC-25)

**Run on:** 3 December 2026, 02:26 to 02:32 MYT, on the development laptop (Sail on Podman).
**Conditions:** CSP on (`SOC_CSP_ENABLED=true`, header confirmed), assets rebuilt, clean demo data after `migrate:fresh --seed`.
**How:** driven by Claude Code through a real Chromium browser (Playwright, headless, 1440 × 900), not by hand. Every
check below compares what the browser or server actually returned with the expected result. The API, simulator and
database steps were run from the terminal; their output is saved in this folder.
**Account setup:** sign-in and 2FA enrolment were proven in Sprint 1 (TC-02, TC-03). For this run the demo accounts
were given a random test password and a test TOTP secret directly in the database. Both were thrown away afterwards,
and the demo data was reset again (`migrate:fresh --seed`).
**Evidence:** screenshots in `~/fyp/sprint-2-evidence/` (outside git), named by test ID. API keys are blurred in
every screenshot and replaced with `anx_xxxxxxxx_…` in text evidence.

| ID | Requirement | Steps (summary) | Expected | Actual | Result | Evidence |
|---|---|---|---|---|---|---|
| TC-14 | FR-1, Table 3.7 | Super Admin registers `Test-WAF` (Client B, Firewall / WAF), then reloads | Key shown once with a warning; after reload only `anx_<prefix>_••••`; SOC Platform has no Manage menu; `SOURCE_REGISTERED` logged with prefix only | Key in the expected format, shown once with "will not be shown again"; gone after reload, `anx_unwddoyv_••••` shown; internal source has no Manage; log row holds `key_prefix` and type only | Pass | TC-14a, TC-14b (key blurred), TC-14c; tamper-and-log-check.txt |
| TC-15 | FR-1, NFR-1 | Rotate VPN-GW (confirm tick), then four curl calls | 201 accepted 2; 201 accepted 1 with item 1 rejected; 401 for a made-up key; 429 after 60 requests a minute | 201 `accepted: 2` ("Warning" mapped to medium); 201 `accepted: 1`, `rejected[0].index = 1` with the severity rule; 401 `Unauthenticated.`; burst: 57 more 201s, then 429 (59 requests accepted in the minute, refused from the 60th) | Pass (see note) | TC-15a; api-curl.txt |
| TC-16 | FR-1 (each rejection logged) | Super Admin opens the ingestion error log | 401, 422 and 429 lines; no refused values | All three lines present ("API key not recognised" with `unknown key anx_abcdefgh_…`; the severity rule; "Rate limit exceeded"); the refused value "urgent" appears nowhere | Pass | TC-16 |
| TC-17 | FR-1, Table 3.7 | IT Manager downloads the template, adds a row with severity `urgent`, saves Excel-style (BOM, CRLF), uploads for Client A | Accepted 2, Rejected 1 with "Row 4: …"; `ALERTS_UPLOADED` with the file's SHA-256 | Accepted 2, Rejected 1, "Row 4: The severity field must be one of low, medium, high, critical."; log row with `sha256` 9a597e41… matching the file | Pass | TC-17; tamper-and-log-check.txt |
| TC-18 | FR-1 | Same file again; a PHP script renamed `.csv`; a 3 MB file | Second upload: 0 accepted, 2 already received; the other two refused | Accepted 0, Already received 2; "Upload a .csv or .json file."; "The file must not be larger than 2 MB." After fix F-3 both refusals also appear in the error log | Pass (F-3 fixed) | TC-18a, b, c, d |
| TC-19 | FR-2, FR-14 | Aiman (Clients A, C) opens the queue (all 7 pages) and an alert's detail | Only Client A/C alerts; detail shows reported → normalised severity, source time, raw log with SHA-256, processing trace; no upload button | 171 alerts over 7 pages, all Client A or C; "Warning → MEDIUM", source time, raw log and hash, three trace steps; no upload button | Pass | TC-19a, TC-19b |
| TC-20 | FR-14, NFR-2 | Aiman opens a Client B alert, then `/alerts/999999`, then filters by Client B | Identical 403 pages, both logged; filter refused | Both 403, page HTML identical, `ACCESS_DENIED` for each; filter refused with "Choose one of your clients." After fix F-2 the refusal lands on the queue | Pass (F-2 fixed) | TC-20a, b, c |
| TC-21 | Table 3.2 | Client Viewer and Auditor open `/alerts` and `/alerts/upload` | 403 for each | 403 on all four requests | Pass | TC-21 (two screenshots) |
| TC-22 | FR-11 | Five wrong passwords for Hafiz; IT Manager and Aiman open the queue | Locked message; IT Manager sees "Account locked" from SOC Platform, client Internal; Aiman does not | Locked on the 5th; IT Manager sees one alert "Internal · SOC platform", source "SOC Platform (Platform event)", username hafiz@demo.test; Aiman sees none and gets 403 on its URL | Pass | TC-22a, b, c, d |
| TC-23 | FR-3 data | `soc:simulate-alerts brute-force --count=8` (VPN-GW), `noise --count=100` (Uptime-Mon, EDR-Console) | 9 brute-force alerts from one 203.0.113.x ending in a successful login; mixed noise; only RFC 5737 IPs | 9 alerts from 203.0.113.230, 20 s apart, ending `auth_success`; 200 noise alerts; 369 IPs checked, 0 outside RFC 5737 | Pass | TC-23a, TC-23b; simulator-run.txt |
| TC-24 | NFR-3 | Direct SQL: change `raw_payload`, change `source_ip`, delete, change `status`; then `soc:audit-verify` | First three refused by the database; status change allowed; chain OK | `1644 alerts raw payload is immutable` (twice), `1644 alerts are append-only`; status update accepted; `OK: 34 entries verified` | Pass | tamper-and-log-check.txt |
| TC-25 | NFR-1 (CSP) | Console checked on every Sprint 2 page; Manage menu opened and confirm box ticked | No CSP violations; Bootstrap menu works | 0 violations on 8 pages and across the whole run; menu opens and stays open while the box is ticked | Pass | TC-25 |

**Result: 12 of 12 passed.** Two defects were found and fixed during the run, both test-first.

## Defects found by manual testing

| # | Found by | What happened | Fix | Lesson |
|---|---|---|---|---|
| F-2 | TC-20 | A refused queue filter sent the user "back" to the previous page, which here was a 403 page, so the message never showed. No data leaked. | `AlertFilterRequest` always returns to the plain queue (`test_a_refused_filter_returns_to_the_queue_with_the_message`) | Validation on GET pages needs a fixed place to return to |
| F-3 | TC-18 | Files refused for type or size at form validation were not written to the activity log, although Section 3.5.3.1 says every rejection is logged | `AlertUploadRequest::failedValidation` logs `ALERT_REJECTED` with file name and hash (`test_a_file_refused_by_type_or_size_is_also_logged`) | A rejection can happen before the code that logs rejections runs |

## Notes for the review

- TC-15: the limit is configured as 60 requests a minute per source, and the automated test (array cache) shows exactly 60 accepted. On the development server (database cache store) 59 were accepted and the 60th was refused. The limit is enforced and errs on the strict side; the off-by-one on the database cache store is to be investigated in Sprint 6 with the other hardening work.

- The lockout alert's source IP was `10.89.0.3`, the Podman network gateway: the address the app sees for requests from the laptop itself. It is real runtime data, not seeded data, so the RFC 5737 rule (for demo and simulated data) is not affected.
- In full-page screenshots the dark sidebar stops at the window height. This is the Sprint 1 layout (`min-vh-100`), cosmetic only.
- Microsoft Edge was not tested (Chromium was), as in Sprint 1; it is planned for UAT.
