# Plan 5: Dashboards, Client Portal and Reports (Sprint 5) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Status:** v1, 3 December 2026, to be built after Plan 4. Built before the client demo at Ishak's request; decisions D-1 to D-6 use the proposed defaults until he confirms them. Ishak approved adding `barryvdh/laravel-dompdf` for the PDF reports (3 December 2026).

**Goal:** Give each role its own view (FR-15): the IT Manager and Super Admin dashboard (wireframe 03), the analyst's My Workspace (04), the sanitised client portal for Client Viewers (17, FR-14) and the Reports page (16) with on-demand and scheduled PDF reports (FR-16): incident, daily, weekly and monthly client reports, restricted by role. Add the "Client: All" filter chip for all-client roles and SENSITIVE_VIEW logging where the portal or a report exposes case detail.

**Architecture:** One `DashboardMetrics` service computes every number from scoped queries (`visibleTo`), so a dashboard can never count another client's data. Charts use the Chart.js already bundled; the data reaches the page in a `<script type="application/json">` data block, which CSP does not execute, and `resources/js/app.js` draws the charts (no inline script). The portal reads cases only through a `PortalCase` presenter that exposes an allow-list of fields (reference, client summary, severity, status, dates, resolution summary, status-change timeline). Internal notes, analyst names, raw logs, IPs, assets and other clients never reach the portal views. Reports are rendered from Blade to PDF with dompdf, stored on the private disk with their SHA-256 in a `reports` table, and downloaded through an authorised route that logs `EXPORT`. A scheduler generates the daily, weekly and monthly reports.

**Tech Stack:** Laravel 13.40+, PHP 8.5, MySQL 8.4, Blade + Bootstrap 5.3, Chart.js (already a dependency), `barryvdh/laravel-dompdf` (new, approved), PHPUnit on MySQL, Pint.

**Spec:** FYP1 report: Table 3.1 FR-14, FR-15, FR-16; Table 3.2 (Client Viewer: own incidents and dashboard, optional comment, own monthly report PDF; IT Manager: reports and case summaries; Analyst: may print own case); Table 3.3 NFR-4; Table 3.7 (View Role-Based Dashboard; View Own Organisation's Incidents; Comment on Own Incident if enabled; Generate and Export Reports). Wireframes 03, 04, 16, 17, 18 (client-portal toggle).

## Global Constraints

- **FR-14 Client Data Separation:** "Client Viewers see only their own sanitised incidents."
- **FR-15 Role-Specific Dashboard:** "Show each role its own view: case status, alert trends, targets and workload."
- **FR-16 Reports:** "Incident, daily, weekly and monthly client PDF reports, restricted by role."
- **NFR-4 Performance:** "Dashboard and case list load within 3 seconds with 10,000 alerts; 1,000 alerts processed within 60 seconds."
- **Wireframe 16 (who can export):** Incident report (full timeline), one case: IT Manager, Super Admin. Daily summary and Weekly summary, internal, all clients: IT Manager, Super Admin. Monthly client report (PDF), one client: IT Manager, Super Admin, that client's Viewer. "Sanitised: no internal notes, no raw logs, no other clients."
- **Wireframe 17:** "Not shown here: internal notes, analyst names, raw logs, internal IPs or other clients." Comments only "if enabled by Super Admin".
- Everything from Plans 1 to 4 applies.

## Review Focus

1. **Portal leakage.** A case whose title, notes, linked alerts or assets contain IPs, analyst names, internal hostnames or another client's name must show none of them on any portal page or in the monthly PDF. Test `test_portal_and_monthly_pdf_show_only_allow_listed_fields`.
2. **Cross-client report access.** A Client Viewer requesting another client's monthly report (by id, by period or by guessing the file path) gets the identical 403; files are never in `public/`. Test `test_report_download_is_scoped_and_logged`.
3. **Dashboard counts across clients.** An analyst's workspace and any "Client: All" filter never count alerts or cases outside the user's clients. Test `test_metrics_are_scoped_to_visible_clients`.
4. **Stored attacker text in PDFs.** Alert titles or client summaries holding HTML must be escaped in the PDF, and dompdf must not fetch remote resources (`isRemoteEnabled = false`). Test `test_pdf_escapes_text_and_never_loads_remote_resources`.
5. **Dashboard speed with 10,000 alerts.** The IT Manager dashboard and the case list render in under 3 seconds with 10,000 alerts and 500 cases. Test (timed, marked as a performance test) `test_dashboard_and_case_list_under_three_seconds_with_10000_alerts`.

## Decisions for Ishak to confirm

| # | Question | Proposed default |
|---|---|---|
| D-1 | Client-facing wording of a case | A `client_summary` on each case (editable by the assignee and IT Manager), defaulting to a neutral sentence by event type, e.g. "Suspicious login activity detected"; the portal never shows the internal title |
| D-2 | Portal timeline | Status changes only (Opened, Investigation started, Resolved, Closed, Reopened), with times; no names |
| D-3 | Client comments | Stored per case, visible to the case's staff and the commenting viewer; on/off switch for the Super Admin (wireframe 18, built here as a single setting); off by default |
| D-4 | Report schedule | Daily summary 07:00 each day; weekly summary Monday 07:00 for the previous Monday to Sunday; monthly client report on the 1st at 07:00 for each active client |
| D-5 | MTTA / MTTR | Mean time from case opened to acknowledged / to resolved, over cases opened in the period, per analyst and overall |
| D-6 | "Client: All" chip | Session filter for Super Admin, IT Manager (and Auditor where relevant) that narrows dashboards and lists to one client; validated against visible clients |

---

### Task 1: Metrics service and the "Client: All" filter
`DashboardMetrics` (open cases by severity, near and breached targets, alerts in 24 h and incidents they formed, MTTA and MTTR over 7 days, alert volume per hour (24 h) or per day (7 d) with incidents after correlation, analyst workload, top 5 source IPs, event types and clients/assets), all from `visibleTo` queries plus the optional client filter. Tests: `test_metrics_are_scoped_to_visible_clients` (Review Focus 3), `test_mtta_mttr`, `test_alert_volume_series`, `test_client_filter_only_accepts_visible_clients`. Hand over: `feat(dashboard): scoped dashboard metrics and client filter chip (FR-15)`.

### Task 2: IT Manager and Super Admin dashboard (wireframe 03) and My Workspace (wireframe 04)
Escalation banner at the top (from Sprint 4), five stat tiles, two Chart.js charts (data in a JSON data block, drawn by `resources/js/charts.js`), cases near or past target, analyst workload, top-5 lists; My Workspace: my open cases, waiting for my acknowledgement, triage queue count, resolved this week, my assigned cases sorted by target with Acknowledge buttons, unmatched New alerts for my clients. Auditor keeps landing on the activity log. Tests per tile and list, CSP (no inline script), `npm run build`. Hand over: `feat(dashboard): role dashboards per wireframes 03 and 04 with chart.js under csp (FR-15)`.

### Task 3: Client portal (wireframe 17)
`client_summary` on cases (D-1), `PortalCase` presenter, portal routes (`portal.view`): dashboard and incidents, case detail (logs `SENSITIVE_VIEW`), comments when enabled (D-3, `portal.comment`, logged), Monthly Reports list (`portal.reports`, own client only). Tests: `test_portal_and_monthly_pdf_show_only_allow_listed_fields` (Review Focus 1), `test_viewer_sees_only_own_client`, `test_comments_only_when_enabled_and_logged`, `test_sensitive_view_logged`. Hand over: `feat(portal): sanitised client portal with allow-listed fields, optional comments, sensitive-view logging (FR-14)`.

### Task 4: PDF reports (wireframe 16)
Vet `barryvdh/laravel-dompdf` (publisher, downloads, advisories), then `sail composer require`, `composer audit`. `reports` table (type, client_id null, case_id null, period start/end, generated_by null for scheduled, stored_path, sha256, created_at; append-only). `ReportService` for the four types with templates; dompdf with remote resources disabled and fonts embedded from local files; Reports page with generate, preview (HTML) and the generated list; downloads scoped by type and role, logged `EXPORT` before streaming; Client Viewer downloads only own-client monthly reports. Tests: `test_report_download_is_scoped_and_logged` (Review Focus 2), `test_pdf_escapes_text_and_never_loads_remote_resources` (Review Focus 4), `test_each_report_type_restricted_by_role`, `test_incident_report_contains_full_timeline`. Hand over: `feat(reports): incident, daily, weekly and monthly client pdf reports with role restrictions and logged downloads (FR-16)`.

### Task 5: Scheduled reports
`soc:generate-reports {type} {--period=}` and schedule entries (D-4); idempotent per type and period; failures reported, not fatal. Tests: generated once per period, correct period boundaries in MYT, monthly per active client. Hand over: `feat(reports): scheduled daily, weekly and monthly reports`.

### Task 6: NFR-4 performance check
`soc:seed-volume {--alerts=10000} {--cases=500}` (refuses production; uses the simulator path for alerts so correlation runs); timed test for the dashboard and case list (Review Focus 5); a timing script for 1,000 alerts through the API saved as evidence; add indexes where the query log shows scans. Hand over: `perf: nfr-4 volume seeding and timing evidence; indexes for dashboard queries`.

### Task 7: Close-out
Suite, Pint, audits (composer audit after dompdf), routes, data dictionary, evidence, manual checklist.

## Known limitations this plan accepts
- PDFs are generated synchronously on request; large monthly reports may take a few seconds.
- Charts need JavaScript; the numbers they show are also listed in the tiles and tables for no-JS use and accessibility.
