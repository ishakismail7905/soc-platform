# Plan 3: Correlation, Whitelist and Analyst Triage (Sprint 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Status:** v1, 3 December 2026, being built. Ishak asked for the whole system to be built before the demo and the manual tests, so decisions D-1 to D-5 use the proposed defaults until he confirms or changes them, and demo feedback is folded in afterwards. Checked against the FYP1 report (Table 3.1 FR-3 to FR-6, Table 3.2, Table 3.7, Section 3.5.3.1) and wireframes 05, 06, 07 and 08.

**Goal:** Turn the alert stream into incidents: rules R1 to R4 with editable thresholds, an IP whitelist that suppresses alerts, automatic incident-and-case creation (Critical alerts and malware on a server at once, no duplicate cases), the highest-severity rule with the brute-force escalation, and the analyst tools to mark false positives and to merge, split or move alerts between incidents. The platform also watches its own audit log for password spraying, leaked passwords and IDOR probing.

**Architecture:** A `CorrelationEngine` runs for each alert after it is stored, inside a transaction that first locks the alert's client row, so two alerts for one client never build two incidents at once. Order of checks (Figure 3.26): whitelist → auto-case → rules by precedence → attach to the matching open incident or open a new incident with its case. Incidents and cases are client-scoped through the existing `ScopedToClient` trait. Every human change (rule edits, whitelist, false positives, merge, split, move) is written to the activity log with a required reason. Automatic outcomes are recorded on the alert itself (rule, incident, whitelist entry), so 10,000 alerts do not mean 10,000 extra hash-chained log rows.

**Tech Stack:** Laravel 13.40+, PHP 8.5, MySQL 8.4, Blade + Bootstrap 5.3, PHPUnit on MySQL, Pint. No new dependencies.

**Spec:** FYP1 report (`~/fyp/FYP 1 REPORT ...md`, outside the repo): Table 3.1 FR-3 to FR-6 (and FR-9's timers, started in Sprint 4); Table 3.2; Table 3.7; Section 3.5.3.1 and Figure 3.26. Wireframes 05, 06, 07, 08 (`~/fyp/wireframes/`). Agreed decisions in `CLAUDE.md` (Sprint 3 bullet). Sprint 2 review sections 7 and 10.

## Global Constraints

Requirement wording, copied from the report:

- **FR-3 Correlation Rules:** "Group alerts by same IP (15 min), brute force (5 fails in 5 min), same host (30 min) or same event on 3+ hosts (1 h)."
- **FR-4 Rule Configuration and Whitelist:** "Let admins tune rule thresholds and whitelist safe IPs."
- **FR-5 Incident Severity and Case Creation:** "Use the highest alert severity (brute force followed by a successful login is raised to at least High); auto-open cases for Critical alerts or malware on a server; no duplicate cases."
- **FR-6 Analyst Alert Handling:** "Mark false positives; merge or split incidents."
- **Section 3.5.3.1:** "If the source IP is whitelisted, the alert is marked Suppressed and no case is created (FR-4). A Critical alert, or malware detected on a server, skips correlation and goes straight to case creation. Every other alert is checked against correlation rules R1 to R4 (FR-3, FR-4); an alert that matches no rule stays New in the analyst's triage queue. When the brute-force rule is followed by a successful login from the same IP, the incident is raised to at least High. The system then either attaches the alert to the matching open case or opens a new incident and case, using the highest severity among its alerts and starting the response-target timers (FR-5, FR-9). Every outcome is written to the audit trail (FR-10)."
- **Table 3.7:** "Manage Correlation Rules and Whitelist" (Super Admin, IT Manager); "Mark Alert as False Positive" (SOC Analyst); "Merge or Split Incident Groups" (SOC Analyst).
- **Wireframe 08 defaults:** R1 same source IP, 2+ alerts, 15 min; R2 brute force, 5 failures, 5 min, escalate to High; R3 same asset, 2+ tools, 30 min; R4 same event type, 3+ hosts, 1 h. "Thresholds and windows are settings, not hard-coded." Whitelist: IP / CIDR, label, client (or All), expiry.
- **Wireframe 07:** "Moving alerts recalculates incident severity as the highest remaining alert and is written to the audit trail." Merge needs a reason ("required, audited").

Build constraints:

- Budget about 30 hours. If it overruns, cut the change-history tab and page polish, never the rules, whitelist, auto-case, no-duplicates rule, client separation or audit logging.
- Everything from Plans 1 and 2 still applies: test-first, full suite after each task, Pint, MySQL only, `security.setup` on every signed-in route, scoped lookups with identical 403s, security fields never fillable, POST + CSRF for every change, no delete routes, RFC 5737 IPs only, Ishak runs git.
- Correlation is per client. Alerts of different clients are never grouped, whatever they have in common.
- Rule windows are measured on `detected_at` (when it happened), not `received_at`, so late-arriving alerts still group correctly.
- Every new column on `alerts` must be added to the lock-trigger allowlist or be locked by it: the migration that adds columns recreates the trigger (Sprint 2, migration 000004).
- Permissions: rule and whitelist changes need `rules.manage` (Super Admin, IT Manager). False positives, merge, split and move need `alerts.triage` (Super Admin, IT Manager, SOC Analyst), within the user's own clients.
- Human changes always carry a reason (required, 5 to 500 characters), logged with from/to values.

## Review Focus

1. **Cross-client grouping.** Two clients' alerts from the same attacker IP must form two incidents, never one. Test in Task 3 (`test_rules_never_group_alerts_of_different_clients`).
2. **Simultaneous alerts.** Two alerts for one client arriving at the same moment must not open two incidents for the same pattern. Test in Task 3 (`test_correlation_locks_the_client_first`), plus a two-process MySQL check saved as evidence like Sprint 2's deadlock check.
3. **Late alerts.** An alert received an hour late with `detected_at` inside the window must still group; one outside the window must not. Test in Task 3 (`test_windows_use_detected_time_not_received_time`).
4. **Merging across boundaries.** Moving or merging into another client's incident, or into a merged or dismissed one, gives the same 403 as a missing incident and changes nothing. Test in Task 6 (`test_merge_target_must_be_an_open_incident_of_the_same_client`).
5. **Dangerous whitelist entries.** `0.0.0.0/0`, `::/0` or any prefix shorter than /16 (IPv4) or /48 (IPv6) would silence everything; refused. Expired entries stop suppressing. Test in Task 2 (`test_whitelist_refuses_broad_ranges_and_expired_entries_stop_working`).

## Decisions for Ishak to confirm (Task 0)

| # | Question | Proposed | Why |
|---|---|---|---|
| D-1 | Rule precedence when several match | Auto-case first, then R2, R1, R3, R4 | With R1 first, a brute force from one IP is grouped by R1 after two alerts and R2 never fires, so the High escalation (FR-5) would be lost. Most specific rule first. |
| D-2 | Does every incident get a case? | Yes, one case per incident, created together | Section 3.5.3.1: "opens a new incident and case"; wireframe 07 shows INC and CASE references side by side |
| D-3 | Case statuses this sprint | `open`, `merged` (into another case), `dismissed` (every alert was a false positive) | Sprint 4 adds In Progress, Resolved, Closed and reopen (FR-8) |
| D-4 | Rule "Applies to" (wireframe 08) | All clients only in Sprint 3; per-client overrides later if Ardia Nexus asks | FR-4 asks for tunable thresholds, not per-client ones |
| D-5 | Platform self-detections (agreed in Sprint 1) | Password spraying: 10 failed sign-ins with unknown emails from one IP in 10 min. Leaked password: 3 failed 2FA codes for one account in 10 min. IDOR probing: 5 ACCESS_DENIED by one user in 5 min. Raised as internal alerts via the SOC Platform source | Thresholds in `config/soc.php`; they then flow through R1/R2 like any alert |

---

### Task 0: Inputs (deferred by Ishak's instruction)

- [ ] **Step 1 (after the system is complete):** Record the demo feedback in the sprint reviews (section 9) and plan any changes.
- [x] **Step 2:** D-1 to D-5 use the proposed defaults; Ishak confirms or changes them at the end.
- [ ] **Step 3 (Ishak):** tags `sprint-1`, `sprint-2` with `git push --follow-tags`.

### Task 1: Data model for rules, whitelist, incidents and cases

**Files:**
- Create: `database/migrations/2026_12_xx_000001_create_correlation_tables.php` (correlation_rules, whitelist_entries, incidents, cases), `..._000002_add_correlation_columns_to_alerts.php` (columns + trigger recreated), `app/Models/{CorrelationRule,WhitelistEntry,Incident,IncidentCase}.php`, `app/Enums/{RuleCode,IncidentStatus,CaseStatus}.php`, factories
- Modify: `app/Models/Alert.php`, `app/Support/AuditEvent.php`
- Test: `tests/Feature/Correlation/CorrelationRecordTest.php`

**Interfaces:**
- Produces:
  - `correlation_rules`: `code` (R1–R4, unique), `enabled` bool, `threshold` unsigned smallint, `window_minutes` unsigned smallint, `escalate_to` varchar(10) null (R2 only), `updated_by` FK null, timestamps. Seeded by the migration with the wireframe 08 defaults.
  - `whitelist_entries`: `cidr` varchar(49), `label` varchar(100), `client_id` FK null (null = all clients), `expires_at` datetime null, `created_by` FK, `removed_at` datetime null, `removed_by` FK null, timestamps. Removal is a flag, never a delete.
  - `incidents`: `client_id` FK not null, `rule` varchar(10) (`R1`–`R4`, `AUTO`), `title` varchar(200), `severity` varchar(10), `status` (`open`, `merged`, `dismissed`), `merged_into_id` FK null, `first_seen_at`, `last_seen_at`, timestamps. `reference()` = `INC-<id>`.
  - `cases` (model `IncidentCase`, because `Case` is a PHP keyword): `incident_id` FK unique, `client_id` FK, `severity`, `status` (`open`, `merged`, `dismissed`), `opened_at`, timestamps. `reference()` = `CASE-<id>`. Sprint 4 extends this table.
  - `alerts` gains `incident_id` FK null, `correlation_rule` varchar(10) null, `whitelist_entry_id` FK null, `triage_reason` varchar(500) null, `triaged_by` FK null, `triaged_at` datetime null. The lock trigger is recreated: changeable columns become `status`, `severity`, `updated_at`, `incident_id`, `correlation_rule`, `triage_reason`, `triaged_by`, `triaged_at`. `whitelist_entry_id` is set at ingestion only and locked.
  - Alert statuses: `new`, `suppressed`, `linked`, `false_positive`.
  - `Incident` and `IncidentCase` use `ScopedToClient`.
  - Audit events: `RULE_UPDATE`, `WHITELIST_ADDED`, `WHITELIST_REMOVED`, `INCIDENT_CREATED`, `ALERT_FALSE_POSITIVE`, `INCIDENT_SPLIT`, `ALERTS_MOVED`, `INCIDENT_MERGED`.

- [ ] **Step 1: Failing tests:** `test_rule_defaults_match_wireframe_08`; `test_incidents_and_cases_are_client_scoped`; `test_one_case_per_incident` (unique index); `test_correlation_columns_can_change_but_received_ones_still_cannot` (update `incident_id` succeeds; `source_ip`, `whitelist_entry_id` still refused); `test_whitelist_entries_and_incidents_cannot_be_deleted_through_routes` (no delete routes).
- [ ] **Step 2:** Run `sail artisan test --filter=CorrelationRecordTest`. Expected: FAIL (class not found).
- [ ] **Step 3:** Implement to the interface above.
- [ ] **Step 4:** Filter, full suite, Pint, suite. Expected: PASS.
- [ ] **Step 5:** Hand over: `feat(correlation): rules, whitelist, incidents and cases data model; correlation columns on alerts within the lock trigger`.

### Task 2: Whitelist matching and suppression

**Files:**
- Create: `app/Support/IpRange.php`, `app/Services/WhitelistService.php`
- Test: `tests/Feature/Correlation/WhitelistTest.php`

**Interfaces:**
- Produces:
  - `IpRange::parse(string $cidr): ?array` (accepts IPv4 and IPv6, with or without a prefix; null for invalid), `IpRange::contains(string $cidr, string $ip): bool` (binary compare with `inet_pton`), `IpRange::prefixLength(string $cidr): int`.
  - `WhitelistService::add(array $data, User $actor): WhitelistEntry` refuses prefixes shorter than /16 (IPv4) or /48 (IPv6); logs `WHITELIST_ADDED`.
  - `WhitelistService::remove(WhitelistEntry $e, string $reason, User $actor): void` sets `removed_at`, logs `WHITELIST_REMOVED` with the reason.
  - `WhitelistService::match(Alert $alert): ?WhitelistEntry`: active (not removed, not expired) entries for the alert's client or for all clients whose range contains `source_ip`.

- [ ] **Step 1: Failing tests:** `test_ip_range_matching` (IPv4 /32, /24, /28 edges; IPv6 /64; invalid input); `test_entry_for_all_clients_and_for_one_client`; `test_whitelist_refuses_broad_ranges_and_expired_entries_stop_working` (Review Focus 5); `test_add_and_remove_are_logged_with_reason`.
- [ ] **Step 2–4:** Fail, implement, pass, full suite, Pint.
- [ ] **Step 5:** Hand over: `feat(whitelist): ip/cidr whitelist with expiry, refusing ranges broader than /16 or /48; changes logged`.

### Task 3: Correlation engine

**Files:**
- Create: `app/Services/CorrelationEngine.php`, `app/Services/IncidentService.php`
- Modify: `app/Services/AlertIngestor.php` (calls the engine for each created alert after commit)
- Test: `tests/Feature/Correlation/CorrelationEngineTest.php`

**Interfaces:**
- Consumes: Task 1 models, `WhitelistService::match`.
- Produces:
  - `CorrelationEngine::process(Alert $alert): Outcome`. In a transaction: `Client::whereKey($alert->client_id)->lockForUpdate()` first (internal alerts lock the internal source row instead), then:
    1. whitelist match → status `suppressed`, `whitelist_entry_id` set, stop;
    2. auto-case (severity `critical`, or event `malware` on asset type `server`) → attach to an open incident that a rule would match, else a new `AUTO` incident with its case;
    3. rules in precedence order (D-1), each only if enabled, all within the same client and window on `detected_at`:
       - R2: ≥ threshold `auth_failure` alerts for the same username, or the same asset when there is no username. A later `auth_success` from an IP in that group joins it and raises the incident to at least `escalate_to`.
       - R1: ≥ threshold alerts with the same `source_ip`.
       - R3: ≥ threshold distinct `source_tool` values on the same `asset`.
       - R4: the same `event_type` on ≥ threshold distinct assets.
    4. matched → if any alert in the matching set already belongs to an open incident, attach to it (no duplicates); otherwise create one incident and its case containing the whole matching set. Alerts become `linked`, `correlation_rule` set.
    5. no match → stays `new`.
  - `Outcome` records `rule`, `incident_id`, `created` (bool), `escalated` (bool) for the processing trace.
  - `IncidentService::recalculate(Incident $i): void`: severity = highest linked alert, raised to the R2 escalation floor if the incident holds an R2 escalation; also updates the case severity. Logs `INCIDENT_CREATED` (system actor) when an incident is opened.

- [ ] **Step 1: Failing tests:**
  - `test_r1_groups_same_ip_within_15_minutes_and_not_outside` (boundary: 14:59 groups, 15:01 does not)
  - `test_r2_five_failures_in_five_minutes_then_success_raises_to_high`
  - `test_r2_takes_precedence_over_r1_for_a_brute_force_from_one_ip` (D-1)
  - `test_r3_two_tools_on_one_asset`, `test_r4_same_event_on_three_hosts_within_an_hour`
  - `test_critical_and_malware_on_server_open_a_case_at_once_but_malware_on_a_workstation_does_not`
  - `test_matching_alert_joins_the_open_incident_no_duplicate_case`
  - `test_unmatched_alert_stays_new`, `test_whitelisted_alert_is_suppressed_and_creates_nothing`
  - `test_disabled_rule_does_not_fire`, `test_thresholds_and_windows_come_from_settings` (change R1 to 3 alerts / 5 minutes in the table)
  - `test_rules_never_group_alerts_of_different_clients` (Review Focus 1)
  - `test_windows_use_detected_time_not_received_time` (Review Focus 3)
  - `test_correlation_locks_the_client_first` (asserts the lock query runs before any read, via the query log) (Review Focus 2)
  - `test_incident_severity_is_the_highest_alert`
- [ ] **Step 2–4:** Fail, implement, pass, full suite (Sprint 2 ingestion tests must stay green), Pint.
- [ ] **Step 5: Evidence:** two-process check like `deadlock-check.txt`: two alerts for one client at the same moment give one incident (`docs/sprints/sprint-3/concurrency-check.txt`).
- [ ] **Step 6:** Hand over: `feat(correlation): rules r1-r4 with precedence, whitelist suppression, auto-case for critical and server malware, one incident and case per pattern, per-client locking (FR-3, FR-4, FR-5)`.

### Task 4: Correlation Rules page (wireframe 08)

**Files:**
- Create: `app/Http/Controllers/CorrelationRuleController.php`, `app/Http/Controllers/WhitelistController.php`, requests, `resources/views/rules/{index,whitelist,history}.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Correlation/RuleSettingsTest.php`

**Interfaces:**
- Produces: routes inside `security.setup`, `can:rules.manage`: `rules.index` (lights up "Correlation Rules"), `rules.update` (PUT `/rules/{code}`), `rules.toggle` (POST), `rules.whitelist` (GET), `rules.whitelist.store` (POST), `rules.whitelist.remove` (POST), `rules.history` (GET). Rule edits validate threshold 2–100 and window 1–1440 minutes (R2 threshold at least 3), need a reason, and log `RULE_UPDATE` with `{field: {from, to}}`. The history tab lists `RULE_UPDATE` and `WHITELIST_*` rows. The "Fixed system rules" panel is static text, as in the wireframe.

- [ ] **Step 1: Failing tests:** `test_only_super_admin_and_it_manager_can_change_rules`; `test_rule_change_needs_a_reason_and_logs_from_to`; `test_thresholds_are_bounded`; `test_toggle_logs_rule_update`; `test_whitelist_add_and_remove_from_the_page`; `test_history_tab_lists_rule_and_whitelist_changes`; `test_sidebar_correlation_rules_enabled`.
- [ ] **Step 2–4:** Fail, implement, pass, full suite, Pint.
- [ ] **Step 5:** Hand over: `feat(rules): correlation rules and whitelist settings per wireframe 08, reason required, from/to logged (FR-4)`.

### Task 5: False positives, queue tabs and the full processing trace

**Files:**
- Create: `app/Services/TriageService.php`, `app/Http/Controllers/AlertTriageController.php`
- Modify: `resources/views/alerts/index.blade.php` (Suppressed and False positives tabs on), `resources/views/alerts/show.blade.php` (analyst actions, full trace, incident and case links)
- Test: `tests/Feature/Correlation/FalsePositiveTest.php`

**Interfaces:**
- Produces: POST `/alerts/{id}/false-positive` (`alerts.false-positive`, `can:alerts.triage`, scoped lookup), reason required. The alert becomes `false_positive` and leaves its incident; the incident is recalculated, and dismissed with its case when no alerts remain. Logs `ALERT_FALSE_POSITIVE` with reason and incident. Trace steps added (wireframe 06): whitelist?, critical or server malware?, rule matched?, R2 escalation?, incident and case.

- [ ] **Step 1: Failing tests:** `test_analyst_marks_a_false_positive_with_a_reason`; `test_false_positive_on_another_clients_alert_is_403`; `test_last_alert_false_positive_dismisses_incident_and_case`; `test_severity_recalculated_after_false_positive`; `test_auditor_and_viewer_cannot_triage`; `test_trace_shows_rule_and_incident`; `test_suppressed_and_false_positive_tabs`.
- [ ] **Step 2–4:** Fail, implement, pass, full suite, Pint.
- [ ] **Step 5:** Hand over: `feat(triage): mark false positive with reason, severity recalculated, full processing trace and queue tabs (FR-6)`.

### Task 6: Merge, split and move (wireframe 07)

**Files:**
- Create: `app/Http/Controllers/IncidentController.php`, `resources/views/incidents/show.blade.php`
- Modify: `app/Services/IncidentService.php`
- Test: `tests/Feature/Correlation/MergeSplitTest.php`

**Interfaces:**
- Produces: GET `/incidents/{id}` (`incidents.show`, `can:alerts.view`, scoped lookup); POST `/incidents/{id}/split` (selected alerts → new incident with its case), `/incidents/{id}/move` (selected alerts → target incident), `/incidents/{id}/merge` (whole group → target; source incident and case become `merged`). All need `alerts.triage` and a reason, and recalculate severity on both sides. The target must be an open incident of the same client, looked up through `Incident::visibleTo`; anything else gives the identical 403. Logged as `INCIDENT_SPLIT`, `ALERTS_MOVED`, `INCIDENT_MERGED` with alert IDs, from and to.

- [ ] **Step 1: Failing tests:** `test_split_creates_new_incident_and_case`; `test_move_recalculates_both_severities`; `test_merge_closes_source_as_merged_no_duplicate_case`; `test_merge_target_must_be_an_open_incident_of_the_same_client` (Review Focus 4); `test_selected_alerts_must_belong_to_this_incident`; `test_reason_required_and_logged`.
- [ ] **Step 2–4:** Fail, implement, pass, full suite, Pint.
- [ ] **Step 5:** Hand over: `feat(incidents): merge, split and move per wireframe 07, same-client open targets only, severity recalculated, audited (FR-6)`.

### Task 7: Platform self-detections (D-5)

**Files:**
- Create: `app/Listeners/DetectPlatformAbuse.php`
- Modify: `app/Services/ActivityLogger.php` (dispatch `ActivityLogged` after writing), `config/soc.php`
- Test: `tests/Feature/Correlation/PlatformDetectionTest.php`

**Interfaces:**
- Produces: internal alerts through the SOC Platform source, the same path as Sprint 2's lockout alert (`AlertPayload::check` → `AlertIngestor::ingest`, failures reported but never breaking the request): `password_spraying` (event type `auth_failure`, severity high), `two_factor_guessing` (`auth_failure`, high), `idor_probing` (`policy_violation`, medium). One alert per window per IP or user (`external_id` carries the window start).

- [ ] **Step 1: Failing tests:** `test_ten_unknown_email_failures_from_one_ip_raise_one_alert`; `test_three_bad_2fa_codes_raise_one_alert`; `test_five_access_denied_raise_one_alert`; `test_below_threshold_raises_nothing`; `test_detection_failure_never_breaks_the_request`.
- [ ] **Step 2–4:** Fail, implement, pass, full suite, Pint.
- [ ] **Step 5:** Hand over: `feat(detection): platform watches its own audit log for password spraying, 2fa guessing and idor probing`.

### Task 8: Simulator scenarios for each rule

- [ ] Add `same-ip`, `multi-tool` and `spread` scenarios to `soc:simulate-alerts` (R1, R3, R4), and `malware-server` (auto-case). Tests: each scenario produces exactly one incident with the expected rule. Hand over: `feat(simulator): one scenario per correlation rule for demos and uat`.

### Task 9: Sprint 3 close-out

- [ ] Same as Sprint 2: suite and Pint, audits, routes, data dictionary for the new tables and the recreated trigger, concurrency evidence, manual checklist (TC-26 onwards) run in the browser with CSP on, `docs/sprints/sprint-3-review.md`, demo, `git tag sprint-3`.

## Known limitations this plan accepts

- Correlation runs inside the ingestion request. At 100 alerts per request this adds a few indexed queries per alert; NFR-4 is measured in Sprint 7, and a queue worker is the fallback if it is too slow.
- Rules are global (D-4); per-client thresholds come only if the client asks.
- Automatic outcomes are recorded on the alert (rule, incident, whitelist entry) rather than as one activity-log row per alert. Every human change and every new incident is in the activity log. The full case audit trail is Sprint 4 (FR-10).
- Response-target timers start with the case in Sprint 4 (FR-9); Sprint 3 records `opened_at` so they can be backfilled.
