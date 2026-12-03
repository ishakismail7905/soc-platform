# Sprint 4 manual test checklist (cases, response targets, auditor)

Run in the browser with **CSP on**, on clean demo data, console open, with the scheduler running (`sail artisan schedule:work`). IDs continue from Sprint 3. Screenshots to `~/fyp/sprint-4-evidence/`. Create cases with the simulator (e.g. `soc:simulate-alerts malware-server` for a Critical case, `same-ip` for a Medium one).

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
