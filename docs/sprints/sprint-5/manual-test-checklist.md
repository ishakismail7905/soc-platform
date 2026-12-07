# Sprint 5 manual test checklist (dashboards, client portal, reports)

CSP on, console open, clean demo data plus simulator traffic. IDs continue from Sprint 4. Screenshots to `~/fyp/sprint-5-evidence/`.

| ID | Requirement | Steps | Expected |
|---|---|---|---|
| TC-53 | FR-15 | IT Manager dashboard: read the tiles, switch the chart 24 h / 7 days, choose Client A in the "Client" chip, then All | Charts drawn; every number changes with the chip; the numbers agree with the case list |
| TC-54 | FR-15 | Aiman: My Workspace; acknowledge a case from it | Only his cases and clients; the case moves to In Progress |
| TC-55 | FR-14 | Client A viewer: open the portal and a case | Only Client A; neutral wording; no analyst names, notes, IPs, assets or raw logs; `SENSITIVE_VIEW` logged |
| TC-56 | FR-14 | As the viewer, change `?case=` to a Client B case, a missing one, and type `/cases`, `/alerts` | Identical 403 for the first two; 403 for the staff pages |
| TC-57 | FR-14 | Super Admin switches client comments on (Clients page); viewer comments; staff read it on the case; switch off again | Form appears only while on; both sides logged |
| TC-58 | FR-14 | Staff write a client summary containing an IP address; viewer opens the case | The viewer sees "[IP address]" |
| TC-59 | FR-16 | IT Manager: preview and generate each of the four report types; download and open each PDF | Incident report marked Internal with the full timeline; monthly report has no internal detail; `REPORT_GENERATED` and `EXPORT` logged |
| TC-60 | FR-16 | Viewer downloads their monthly report; changes the id in the URL to another client's report | Own report downloads; the other gives 403. Analyst and Auditor get 403 on `/reports` |
| TC-61 | FR-16 | `sail artisan soc:generate-reports daily` twice | Generated once; the second run says "Already made" |
| TC-62 | NFR-5 | Dashboard, portal and Reports at 375 px width, in Firefox and Chromium | Readable, no sideways page scroll |
