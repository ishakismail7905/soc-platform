# Manual tests for Ishak: Sprints 2 to 6 in one list

Sprint 2 (TC-14 to TC-25) was run on 3 December 2026 and passed, so only its changed parts are tested again here (TC-69, TC-70). Everything else is new to you. Plan about three hours, best in the order below.

Run everything on **staging** (`https://soc.localhost:8443`). It has CSP and HTTPS on and its own data, so the development database does not need to be wiped. Where a step says `sail artisan`, use `docker/staging.sh artisan`. Where it says `sail mysql`, use `sail mysql soc_staging`.

## Before you start

1. `sail up -d`, then `docker/staging.sh up`, then `docker/staging-check.sh`. Every line must say PASS.
2. Staging still holds my timing data (about 4,000 simulated alerts). Clear it. This wipes **only** the staging database, not development:
   ```bash
   docker/staging.sh artisan migrate:fresh --database=mysql_admin --seed --force
   docker/staging.sh artisan soc:audit-anchor --reset --reason="Staging emptied before manual tests"
   ```
3. Import the root certificate into the browser (`docs/operations/staging.md`, "First time").
4. Sign in once with each demo account (the passphrase is `SEED_PASSWORD` in `.env.staging`), choose a new password and set up 2FA with your phone. Use one private window per role.
5. Keep the browser console open. Any CSP message is a failure.
6. For each test write down what happened and Pass or Fail. Screenshots go to `~/fyp/sprint-N-evidence/`, named by test ID. Blur keys, QR codes and recovery codes.

Send me the results, including anything that looked odd but passed. I then write the Sprint 3, 4, 5 and 6 reviews from them.

## Sprint 3: correlation, whitelist, triage

| ID | Requirement | Steps | Expected |
|---|---|---|---|
| TC-26 | FR-3 R2, FR-5 | `brute-force --count=8` on a Client A source; open the resulting incident and the last alert | One incident, rule R2, severity at least High because a successful login followed; the success alert's trace shows "R2 brute force followed by success from same IP? Yes → raised to High" |
| TC-27 | FR-3 R1 | `same-ip` on a Client B source | One R1 incident; alerts from the same IP within 15 minutes |
| TC-28 | FR-3 R3 | `multi-tool --source=<A1> --also=<A2>` (two sources of one client) | One R3 incident: same asset, two tools within 30 minutes |
| TC-29 | FR-3 R4 | `spread` on a Client C source | One R4 incident: same event type on 3 or more hosts within 1 hour |
| TC-30 | FR-5 auto-case | `malware-server` | Incident and case opened at once (AUTO); trace says "case opened at once" |
| TC-31 | FR-5 no duplicates | Run `same-ip` twice within 15 minutes on the same source | The second run's alerts join the first incident; still one case |
| TC-32 | FR-1/FR-14 | Same attacker IP for Client A and Client B (run `same-ip` on one source of each) | Two separate incidents, never one |
| TC-33 | FR-4 | As IT Manager: Correlation Rules → edit R1 threshold to 3 with a reason; turn R4 off and on; History tab | Changes saved, "from → to" and reason in History and Activity Log (`RULE_UPDATE`); Auditor, Analyst and Viewer get 403 on the page |
| TC-34 | FR-4 whitelist | Add `203.0.113.0/24` for Client A (reason, expiry next week); run `same-ip` from that range on Client A; try adding `10.0.0.0/8` and `0.0.0.0/0` | Alerts arrive as Suppressed (Suppressed tab), no incident; broad ranges refused |
| TC-35 | FR-6 false positive | As Aiman, open an alert in an R1 incident → Mark false positive with a reason; then mark the incident's last alert too | Alert in the False positives tab; incident severity recalculated; when the last alert goes, incident and case become Dismissed; `ALERT_FALSE_POSITIVE` logged with reason |
| TC-36 | FR-6 merge/split | Incident page: split two alerts into a new incident; move one back; merge the whole group into another open incident of the same client (reasons each time) | New incident with its own case; severities recalculated both sides; source becomes Merged; `INCIDENT_SPLIT`, `ALERTS_MOVED`, `INCIDENT_MERGED` logged |
| TC-37 | FR-14 | Try to merge into another client's incident by editing `target_id` in the form (browser dev tools), and into a merged one | Identical 403; nothing changes |
| TC-37a | Self-detection | 10 sign-in attempts with different unknown emails from one browser; 3 wrong 2FA codes for one account; 5 refused pages as one analyst | One internal alert each (password spraying, 2FA guessing, IDOR probing) visible to IT Manager and Super Admin only; no typed email in the spraying alert |
| TC-37b | NFR-1 CSP | Console on Correlation Rules (all tabs), incident page, alert detail, queue tabs | No CSP violations |

## Sprint 4: cases, response targets, auditor

| ID | Requirement | Steps | Expected |
|---|---|---|---|
| TC-38 | FR-9 | Super Admin → Response Targets: check the four defaults; add a Client B override for Critical (10 min / 2 h, reason); change Medium resolve to 2 working days (reason) | Defaults match FR-9; override listed; History in Activity Log shows `TARGETS_UPDATED` with from/to; IT Manager, Analyst, Auditor get 403 |
| TC-39 | FR-8 | IT Manager → Incident Cases: filter by status, severity, client, analyst, target; assign a Client A case to Aiman, then try to assign a Client B case to Aiman (not his client) | Only Farah (Client B) offered for the Client B case; `CASE_ASSIGN` logged with from/to |
| TC-40 | FR-8, D-1 | Aiman → My Cases | Default "Assigned to me"; can switch to all his clients' cases; sees no Client B case |
| TC-41 | FR-7, FR-8 | Aiman opens his case: Acknowledge; add a note and an action; attach `edr_detection.png` and `auth_extract.log`; tick Client data involved = Yes | Status In Progress, acknowledgement "Met"; timeline shows all items in order (MYT); Evidence tab lists both files with sizes |
| TC-42 | Review Focus 2 | Try to attach an `.html` file renamed to `.png`, an `.svg`, a 12 MB PDF; download a valid evidence file | First three refused; download saves as a file (does not open in the browser tab), response headers show `attachment` and `nosniff` |
| TC-43 | Review Focus 1 | As Hafiz (also Client A, not the assignee), open Aiman's case and try Acknowledge / note / evidence / resolve via the buttons or by posting the form | Buttons absent; direct POST gives 403; nothing logged |
| TC-44 | FR-7 | Aiman resolves with all three fields (try once with one empty) | Empty field refused; then status Resolved |
| TC-45 | FR-8 | IT Manager reviews: Return to analyst without comment (refused), with comment; Aiman resolves again; IT Manager closes; records client notified time; reopens | Return → In Progress with the comment in the timeline; close → Closed; notification time saved; reopen → Open, unassigned, fresh targets; every step in the Audit trail tab |
| TC-46 | D-6 | IT Manager changes a Medium case to High with a reason; run a simulator scenario that adds an alert to the same incident | Targets recalculated to High; the manual severity is not overwritten by correlation |
| TC-47 | FR-9 monitor | Create a Critical case and leave it unacknowledged > 12 minutes (75% of 15), then > 15 minutes | Case list shows "75% USED" then "ACK BREACHED"; IT Manager and Super Admin see the escalation banner with "Escalate to CEO"; Analyst and Auditor do not; `TARGET_NEAR` then `TARGET_BREACH` logged once each |
| TC-48 | Review Focus 4 | (Optional, by changing the laptop date or by reading test output) Low case opened Friday 17:00 | Acknowledgement due Monday 17:00 |
| TC-49 | Table 3.2 | Aiman: Print my case on his own case; try on Hafiz's case | Print view opens and prints cleanly; other case 403 |
| TC-50 | FR-10, Table 3.2 | Auditor → Closed Cases: open the closed case; Export extract (CSV), open it in LibreOffice; Audit Trail tab | Read-only page with no edit, reopen, assign or comment controls; CSV opens with formulas shown as text; `EXPORT` row logged; trail lists every case event |
| TC-51 | NFR-3 | `sail mysql`: `UPDATE case_notes SET body='x' WHERE id=1;` `DELETE FROM case_evidence WHERE id=1;` then `sail artisan soc:audit-verify` | Both refused (append-only); chain OK |
| TC-52 | NFR-1 CSP | Console on Incident Cases, case detail (all tabs), review panels, Response Targets, Closed Cases, print view | No CSP violations |

## Sprint 5: dashboards, client portal, reports

| ID | Requirement | Steps | Expected |
|---|---|---|---|
| TC-53 | FR-15 | IT Manager dashboard: read the tiles, switch the chart 24 h / 7 days, choose Client A in the "Client" chip, then All | Charts drawn; every number changes with the chip; the numbers agree with the case list |
| TC-54 | FR-15 | Aiman: My Workspace; acknowledge a case from it | Only his cases and clients; the case moves to In Progress |
| TC-55 | FR-14 | Client A viewer: open the portal and a case | Only Client A; neutral wording; no analyst names, notes, IPs, assets or raw logs; `SENSITIVE_VIEW` logged |
| TC-56 | FR-14 | As the viewer, change `?case=` to a Client B case, a missing one, and type `/cases`, `/alerts` | Identical 403 for the first two; 403 for the staff pages |
| TC-57 | FR-14 | Super Admin switches client comments on (System Settings, with a reason); viewer comments; staff read it on the case; switch off again | Form appears only while on; both sides logged |
| TC-58 | FR-14 | Staff write a client summary containing an IP address; viewer opens the case | The viewer sees "[IP address]" |
| TC-59 | FR-16 | IT Manager: preview and generate each of the four report types; download and open each PDF | Incident report marked Internal with the full timeline; monthly report has no internal detail; `REPORT_GENERATED` and `EXPORT` logged |
| TC-60 | FR-16 | Viewer downloads their monthly report; changes the id in the URL to another client's report | Own report downloads; the other gives 403. Analyst and Auditor get 403 on `/reports` |
| TC-61 | FR-16 | `sail artisan soc:generate-reports daily` twice | Generated once; the second run says "Already made" |
| TC-62 | NFR-5 | Dashboard, portal and Reports at 375 px width, in Firefox and Chromium | Readable, no sideways page scroll |

## Sprint 6: settings, staging, operations

| ID | Requirement | Steps | Expected |
|---|---|---|---|
| TC-63 | NFR-7 | Super Admin → System Settings. Save 20 days online; then 120 days without a reason; then 120 days with a reason; then back to 90 | First two refused with a clear message; the change shows in the Activity Log as `SETTINGS_UPDATED` with from, to and reason |
| TC-64 | Table 3.2 | IT Manager, Analyst, Auditor and Viewer type `/admin/settings` | 403 for each |
| TC-65 | FR-11 | Read the Account security card on System Settings | 12 characters, last 5 passwords, 5 attempts, 15 minutes, 2FA for everyone but the Client Viewer; nothing editable |
| TC-66 | NFR-1 | Open `http://soc.localhost:8081`, then click the padlock | Goes to `https://soc.localhost:8443`; the certificate is trusted (after importing the root certificate), no warning |
| TC-67 | NFR-1 | Type an address that does not exist, e.g. `/nothing` | Own "Page not found" page, no technical detail |
| TC-68 | NFR-1 | Your phone's authenticator: security page → open 2FA settings, confirm the password, wait 16 minutes while clicking around, open them again | The password is asked again |
| TC-69 | FR-1 (F-10) | Alert Sources: rotate the keys of two sources (K1, K2). Send 61 requests with K1, then one with K2 (commands in the Sprint 2 checklist, address `https://soc.localhost:8443`) | K1 gets 429 at request 61; K2 still gets 201 |
| TC-70 | Sprint 2 M-4 | Open an alert that came in with K1, rotate K1's source again, reload the alert | The alert still shows the prefix of the key it came in with |
| TC-71 | NFR-3 | In the terminal: `docker/staging.sh artisan soc:audit-anchor`, then `docker/staging.sh artisan soc:audit-verify` | "OK: … entries verified" and "Anchors matched: …" |
| TC-72 | NFR-10 | `docker/staging.sh artisan soc:backup`, then `docker/staging.sh artisan soc:restore <name>` | "Restore check passed"; `BACKUP_CREATED` and `BACKUP_RESTORED` in the Activity Log |
| TC-73 | All of Sprint 6 | `docker/staging-check.sh` | Every line says PASS |
| TC-74 | NFR-5 | Sign in, open the dashboard, a case and System Settings in Firefox, Chromium and Microsoft Edge | Same result in each; no console errors |

## After the interface review (8 December 2026)

| ID | Requirement | Steps | Expected |
|---|---|---|---|
| TC-75 | FR-11 idle logout | As Aiman, type half a note on a case and touch nothing for 13 minutes. Press "Stay signed in". Then wait again and do not press it | "Are you still there?" appears about 2 minutes before the end; after pressing, the note is still there and can be saved. The second time you are signed out after 15 minutes, a bar says so, and the text can still be copied |
| TC-76 | FR-13 | Super Admin → Users & Roles → edit an account: open Reset 2FA, Force reset at next login and Deactivate now. Press Confirm without ticking, then with the box ticked (use an account you can set up again) | Nothing happens without the tick; with it, the action runs and is in the Activity Log |
| TC-77 | FR-9 | IT Manager → Incident Cases | The case whose target is due soonest, or overdue longest, is at the top; Resolved cases come last |
| TC-78 | NFR-5 keyboard | On any page press Tab once, then Enter; keep pressing Tab through the menu and a form | "Skip to content" appears and jumps past the menu; a clear outline always shows where you are |
