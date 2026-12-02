# Plan 2: Alert Ingestion (Sprint 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Status:** DRAFT v3, 3 December 2026. Checked against the FYP1 report (Tables 3.1, 3.2, 3.3, 3.6, 3.7, Section 3.5.3.1) and low-fidelity wireframes 05 Alert Queue, 06 Alert Detail and 09 Alert Sources & Ingestion. Written before the Sprint 1 client demo; revise after the demo feedback. Not agreed yet.

**Goal:** Get alerts into the platform safely: registered alert sources with their own API keys, a REST endpoint and a CSV/JSON upload that share one validation path, an alert record that keeps the raw log unchanged, a client-scoped alert queue and detail page, an ingestion error log, account lockouts raised as alerts, and a simulator for realistic test traffic.

**Architecture:** Every alert enters through one service (`AlertIngestor`) after one set of validation and normalisation rules (`AlertPayload`), whichever door it came through (API, upload, platform event, simulator). Validation is per alert: valid alerts are stored, invalid ones are rejected and logged (FR-1, NFR-3). For the API the client always comes from the key's source; for uploads from the client the uploader chose; never from the payload. Alerts reuse the Sprint 1 visibility rule (`User::accessibleClientIds()`) through a shared trait, and the raw payload is protected by MySQL triggers like the activity log.

**Tech Stack:** Laravel 13.40+, PHP 8.5, MySQL 8.4 (triggers), Blade + Bootstrap 5.3, PHPUnit feature tests on MySQL, Pint. No new Composer or npm dependencies (API keys are built in-house rather than adding Sanctum).

**Spec:** FYP1 report (`~/fyp/FYP 1 REPORT ...md`, outside the repo because its appendix holds the interview): Table 3.1 FR-1, FR-2; Table 3.2; Table 3.3 NFR-1, NFR-3, NFR-4; Table 3.6 answers 3 and 8; Table 3.7; Section 3.5.3.1 and Figure 3.26. Wireframes 05, 06, 09 (Figma `J3luxK50id5tKh13p5Kkox`, exported to `~/fyp/wireframes/`). The Sprint 2 row and agreed decisions in `CLAUDE.md`.

## Global Constraints

Requirement wording, copied from the report:

- **FR-1 Alert Ingestion and Validation:** "Receive alerts through API (one key for one source) or by using CSV/JSON files; however, invalid alerts must be rejected."
- **FR-2 Alert Record:** "Store each alert's time (UTC+8), source, client, asset, severity, IPs, raw log and status."
- **NFR-1 Security (web):** "HTTPS, secure session cookies, OWASP Top 10 protection, and rate limiting on login and the API."
- **NFR-3 Data Integrity:** "Never change raw logs or audit entries; reject invalid alerts."
- **NFR-4 Performance:** "... 1,000 alerts processed within 60 seconds." (measured in Sprint 7)
- **Section 3.5.3.1:** "A request with an invalid key, or one over the rate limit, is rejected, and so is an alert with missing or malformed fields; each rejection is logged (FR-1). Security events from the SOC system itself, such as an account lockout (FR-11), are sent through the same API under their own source key, so they follow the same path. A valid alert is converted to Malaysia time, given a standard severity, linked to its client and asset, and stored with its raw log unchanged (FR-2)."
- **Table 3.7:** "Manage Alert Sources and API Keys: register alert sources and issue or revoke API keys" (Super Admin); "Upload Alert File (CSV / JSON)" (IT Manager, Super Admin); "View Alerts and Incidents: analysts see only their clients" (SOC Analyst, IT Manager, Super Admin).
- **Table 3.6, answer 8:** main sources are server authentication logs, web application logs, firewall and WAF events, endpoint detection and uptime alerts.

Build constraints:

- Budget: about 20 hours. If the sprint overruns, cut queue filters, the processing-trace panel and page polish, never ingestion, validation, the raw-payload guard, rejection logging or client separation.
- Test-first for every task, full suite after every task, `sail pint` then the suite again. Tests run on MySQL, never SQLite.
- Every signed-in page sits inside the `security.setup` group (the route-coverage test in `TwoFactorTest` enforces this). The API is not a signed-in page: it lives in `routes/api.php`, has no session and no `auth` middleware, and is protected by `source.key`.
- Client-scoped lookups use `abort_unless(ctype_digit((string) $id), 403); Model::visibleTo($user)->find($id) ?? abort(403);`. No route model binding on client data. No second visibility rule.
- Security fields are never fillable (`client_id`, `alert_source_id`, `channel`, `source_tool`, `raw_payload`, `raw_hash`, `severity_reported`, `detected_at_reported`, `key_prefix`, `key_hash`, `revoked_at`); set them with `forceFill` in a service.
- State changes are POST with CSRF (web) or bearer-key POST (API). No GET changes anything. No delete routes for alerts or sources (NFR-7).
- All demo and test data fictional: Client A/B/C, `@demo.test`. Every IP, source and destination, from 192.0.2.0/24, 198.51.100.0/24 or 203.0.113.0/24 only (the wireframes' 10.x destinations are illustration, not demo data).
- An API key is shown once, at registration or rotation, and only its SHA-256 hash is stored. Never log or display a full key; screens and the activity log show the 8-character prefix only.
- Severity values: `low`, `medium`, `high`, `critical`. Badges carry the text label, never colour alone.
- Times stored in the app timezone (`Asia/Kuala_Lumpur`) and shown as MYT.
- Ishak runs every `git` command. Each task ends with a hand-over: summary, files touched, security reason, then the exact `git add` / `git commit` / `git push` lines for him to run.

## Review Focus

1. **Tenant spoofing through the payload.** An API item or upload row that carries `client_id` or `alert_source_id` of another client must land in the key's (API) or the chosen (upload) client, ignoring those fields. Tests in Task 5 (`test_payload_cannot_choose_its_client`) and Task 6 (`test_upload_rows_cannot_choose_their_client`).
2. **Network retries.** A source that resends the same `external_id` after a timeout must not create a second alert. Test in Task 5 (`test_resending_an_external_id_is_not_stored_twice`).
3. **Old or revoked keys.** A rotated key, or the key of a revoked source, gets the same 401 as a made-up key. Test in Task 5 (`test_rotated_and_revoked_keys_get_the_same_401_as_unknown_keys`).
4. **Hostile text in alert fields.** `<script>`, `=HYPERLINK(...)` and oversized strings in title, description or asset are stored as received in the raw payload but shown escaped; invalid UTF-8 is rejected. Tests in Task 4 (`test_invalid_utf8_is_rejected`) and Task 7 (`test_alert_text_is_escaped_on_queue_and_detail`).
5. **Files saved from Excel.** A CSV with a UTF-8 BOM, CRLF line endings and quoted commas parses into the same rows as a clean file. Test in Task 6 (`test_excel_style_csv_is_accepted`).

## Decisions taken from the wireframes (record in the Sprint 2 review, section 8)

| Wireframe shows | Plan builds | Why |
|---|---|---|
| 09: upload imports valid rows and reports "Rejected 3 rows" | Per-alert validation on both API and upload: valid alerts stored, invalid ones rejected and logged | Matches FR-1/NFR-3 ("reject invalid alerts", per alert) and the wireframe; retries are safe because of `external_id` de-duplication |
| 09: key shown as `sk_••••7f2a` (last 4) | `anx_<prefix>_••••` (first 8, stored separately from the hash) | Identifies the key without keeping any part of the secret |
| 09: Manage = rotate or revoke; revoked rows have no Manage | Rotate and revoke only; revoke is permanent | A revoked key can never quietly come back; register a new source instead |
| 09: upload panel chooses a client | Upload chooses a client; each row names its `source_tool` | Files come from tools that have no API key; FR-2's "source" is kept per row |
| 09: error log reason `Invalid severity "urgent"` | Reason shows the field and rule, not the submitted value | Rejected values are attacker-controlled and may hold personal data or secrets; the activity log stays clean |
| 06: severity "reported → normalised" | Store `severity_reported` and `severity` | "Given a standard severity" while keeping what the source said |
| 06: event time (source) in UTC and received in MYT | Store `detected_at` (MYT) and `detected_at_reported` (as sent) | FR-2 UTC+8, without losing the source's own timestamp |
| 06: processing trace (Figure 3.26) | Sprint 2 shows the first three steps (key and rate limit, fields, normalised); later steps appear with Sprints 3 and 4 | Shows assessors the flowchart running on real data |
| 06: analyst actions; 05: Suppressed / False positives tabs, Linked to Case status, row checkboxes | Not built in Sprint 2 | Sprint 3 (FR-4, FR-6) |
| Section 3.5.3.1: platform events "through the same API under their own source key" | Same source record, validation and ingestion service, in-process | Same checks and raw log, no network hop that can fail, no usable internal key on disk |

---

### Task 0: Inputs before building

- [x] **Step 1:** Requirement wording copied from the FYP1 report into Global Constraints.
- [x] **Step 2:** Wireframes 05, 06 and 09 read and reflected in Tasks 3, 6 and 7. Ishak confirms the screen numbers.
- [x] **Step 3:** Source types from Table 3.6 answer 8 and wireframe 09; the brute-force story follows FR-3 and FR-5. Nothing from the interview itself goes in the repo.
- [ ] **Step 4:** Record the Sprint 1 demo feedback in `docs/sprints/sprint-1-review.md` section 9. Any item marked "Sprint 2" becomes a task here or changes one.

### Task 1: `alerts.upload` permission (Table 3.7)

**Files:**
- Modify: `app/Enums/Permission.php`, `app/Enums/Role.php` (IT Manager list)
- Test: `tests/Feature/Rbac/RolePermissionMatrixTest.php`

**Interfaces:**
- Produces: `Permission::AlertsUpload` (`'alerts.upload'`), registered as a Gate by the existing loop in `AppServiceProvider`; route middleware `can:alerts.upload`.

- [ ] **Step 1: Change the test first.** Add `'alerts.upload'` to `$all` and to the `it_manager` list in `matrix()`. Rename `test_there_are_22_permissions_and_client_viewer_has_only_portal_ones` to `test_there_are_23_permissions_and_client_viewer_has_only_portal_ones` and assert `assertCount(23, ...)`.
- [ ] **Step 2:** Run `sail artisan test --filter=RolePermissionMatrixTest`. Expected: FAIL (22 permissions; IT Manager and Super Admin lack `alerts.upload`).
- [ ] **Step 3:** Add `case AlertsUpload = 'alerts.upload';` under "Alerts and cases"; add `Permission::AlertsUpload` to `Role::ItManager`. Super Admin gets it automatically through the non-portal filter.
- [ ] **Step 4:** Run the filter again, then the full suite. Expected: PASS, 129 tests.
- [ ] **Step 5:** Hand over: `feat(rbac): alerts.upload permission for IT Manager and Super Admin (table 3.7)`.

### Task 2: Alert record, shared client scope, raw-payload guard

**Files:**
- Create: `database/migrations/2026_12_xx_000001_create_alert_sources_table.php`, `database/migrations/2026_12_xx_000002_create_alerts_table.php`, `app/Models/AlertSource.php`, `app/Models/Alert.php`, `app/Models/Concerns/ScopedToClient.php`, `app/Enums/AlertSeverity.php`, `app/Enums/AlertChannel.php`, `app/Enums/AlertEventType.php`, `app/Enums/AssetType.php`, `app/Enums/SourceType.php`, `database/factories/AlertSourceFactory.php`, `database/factories/AlertFactory.php`
- Test: `tests/Feature/Alerts/AlertRecordTest.php`

**Interfaces:**
- Produces:
  - `alert_sources`: `id`, `client_id` FK nullable, restrictOnDelete (null only for the internal source), `name` varchar(100), `type` varchar(30), `is_internal` bool default false, `key_prefix` char(8) unique, `key_hash` char(64), `key_rotated_at` datetime null, `revoked_at` datetime null, `last_seen_at` datetime null, timestamps.
  - `alerts`: `id`, `client_id` FK nullable (null = internal platform alert), `alert_source_id` FK nullable (null for uploads), `channel` varchar(20), `source_tool` varchar(100) (the source's name for API alerts, the file's `source_tool` column for uploads), `external_id` varchar(100) null, `severity` varchar(10), `severity_reported` varchar(20) null, `status` varchar(20) default `'new'`, `title` varchar(200), `description` text null, `event_type` varchar(30), `category` varchar(50) null, `asset` varchar(255), `asset_type` varchar(20) null, `source_ip` varchar(45) null, `destination_ip` varchar(45) null, `destination_port` smallint unsigned null, `username` varchar(255) null, `detected_at` datetime (MYT), `detected_at_reported` varchar(40) null, `received_at` datetime (MYT), `raw_payload` longText, `raw_hash` char(64), timestamps. Unique (`alert_source_id`, `external_id`); indexes (`client_id`, `received_at`), (`source_ip`, `detected_at`), `status`, `severity`.
  - MySQL triggers on `alerts`: `BEFORE UPDATE` signals `45000` with `alerts raw payload is immutable` when any of `raw_payload`, `raw_hash`, `client_id`, `alert_source_id`, `channel`, `source_tool`, `severity_reported`, `detected_at`, `detected_at_reported`, `received_at` change; `BEFORE DELETE` signals `45000` with `alerts are append-only`. Created with `DB::unprepared` like the activity-log triggers. `status` and `severity` stay changeable for Sprint 3.
  - `AlertSeverity` (`low`, `medium`, `high`, `critical`) with `label()` and `badgeClass()`.
  - `AlertChannel` (`api`, `upload`, `system`, `simulator`).
  - `AlertEventType` with `label()`, labels as on wireframe 05: `auth_failure` "Failed login", `auth_success` "Successful login", `account_lockout` "Account locked", `malware` "Malware", `web_attack` "Web attack", `port_scan` "Port scan", `firewall_block` "Blocked connection", `availability` "Service down", `policy_violation` "Policy violation", `other` "Other". FR-3 and FR-5 correlate on these, which free text cannot support.
  - `AssetType` (`server`, `workstation`, `network_device`, `web_application`, `cloud`, `other`): FR-5 "malware on a server" needs it.
  - `SourceType` with labels from wireframe 09 and Table 3.6: `server_auth` "Server auth", `web_app` "Web application", `firewall_waf` "Firewall / WAF", `edr` "Endpoint detection", `ids` "IDS", `uptime` "Uptime", `cloud` "Cloud", `email` "Email", `soc_platform` "SOC platform" (internal only).
  - `trait ScopedToClient { public function scopeVisibleTo(Builder $query, User $user): Builder }`: `accessibleClientIds()` null means no filter, otherwise `whereIn(<table>.client_id, $ids)`, which also hides `client_id` null rows from client-limited roles.
  - `Alert` uses `ScopedToClient`; casts the enums and datetimes; belongs to `client` and `source`; `reference(): string` returns `'ALR-'.$this->id` (the ID shown on wireframes 05 and 06). `$fillable`: `external_id`, `severity`, `title`, `description`, `event_type`, `category`, `asset`, `asset_type`, `source_ip`, `destination_ip`, `destination_port`, `username`, `detected_at`.
  - `AlertSource`: casts; belongs to `client`; has many `alerts`; `$hidden = ['key_hash']`; `isRevoked(): bool`.

- [ ] **Step 1: Write the failing tests** in `AlertRecordTest`:
  - `test_analyst_sees_only_alerts_of_assigned_clients`: alerts for CLA, CLB and one with `client_id` null; analyst on CLA gets exactly the CLA alert from `Alert::visibleTo($user)->pluck('id')`.
  - `test_all_client_roles_see_every_alert_including_internal_ones`: IT Manager, Super Admin, Auditor each see all three.
  - `test_user_without_role_sees_no_alerts`.
  - `test_raw_payload_cannot_be_changed`: `DB::table('alerts')->where('id', $id)->update(['raw_payload' => 'x'])` throws `QueryException` containing `alerts raw payload is immutable`; same for `client_id` and `detected_at`.
  - `test_alerts_cannot_be_deleted`: message `alerts are append-only`.
  - `test_status_and_severity_can_still_change`.
  - `test_security_fields_are_not_mass_assignable`: `new Alert(['client_id' => 1, 'raw_payload' => 'x', 'channel' => 'api', 'source_tool' => 'x'])` leaves all four unset.
  - `test_reference_is_alr_prefixed_id`.
- [ ] **Step 2:** Run `sail artisan test --filter=AlertRecordTest`. Expected: FAIL (class `App\Models\Alert` not found).
- [ ] **Step 3:** Write the migrations, enums, trait, models and factories to the interface above. Factory IPs come from the documentation ranges.
- [ ] **Step 4:** Run the filter, then the full suite. Expected: PASS.
- [ ] **Step 5:** Hand over: `feat(alerts): alert and alert source records, shared client scope, database guard on raw log (FR-2, NFR-3)`.

### Task 3: Alert sources and API keys (wireframe 09, top-left panel)

**Files:**
- Create: `database/migrations/2026_12_xx_000003_create_internal_alert_source.php`, `app/Services/AlertSourceService.php`, `app/Http/Controllers/Admin/AlertSourceController.php`, `app/Http/Requests/Admin/AlertSourceRequest.php`, `resources/views/admin/sources/index.blade.php`, `resources/views/admin/sources/create.blade.php`
- Modify: `routes/web.php`, `app/Support/AuditEvent.php`, `database/seeders/DemoSeeder.php`
- Test: `tests/Feature/Admin/AlertSourceManagementTest.php`

**Interfaces:**
- Consumes: `AlertSource`, `SourceType` (Task 2), `ActivityLogger::log`.
- Produces:
  - Key format `anx_<prefix>_<secret>`: `<prefix>` 8 lowercase alphanumerics, `<secret>` 40 alphanumerics from `Str::random`. Stored: `key_prefix` and `hash('sha256', $fullKey)`. Displayed: `anx_<prefix>_••••`.
  - `AlertSourceService::register(array $data, User $actor): array{0: AlertSource, 1: string}` returns the source and the plain key.
  - `AlertSourceService::rotateKey(AlertSource $source, User $actor): string` (new plain key; old key stops working at once).
  - `AlertSourceService::revoke(AlertSource $source, User $actor): void` (sets `revoked_at`; permanent).
  - `AlertSourceService::findByKey(string $plainKey): ?AlertSource` (not revoked, not internal, `hash_equals` on the hash).
  - Routes inside `security.setup`, `can:sources.manage`, prefix `admin/sources`, name prefix `sources.`: `index` (GET `/`), `create`, `store` (POST), `rotate` (POST `/{source}/rotate-key`), `revoke` (POST `/{source}/revoke`). `sources.index` lights up the "Alert Sources" sidebar item. Page title "Alert Sources & Ingestion".
  - Table columns as wireframe 09: Source, Client, Type, Key, Last alert (`last_seen_at`, MYT), Status (Active / Revoked), Manage (Rotate key, Revoke, each with a confirm step; none on revoked rows). The note under the table: "A new key is shown once, then stored hashed. Each key belongs to one client, so every alert it sends inherits that client (FR-14)."
  - Audit events: `SOURCE_REGISTERED`, `SOURCE_KEY_ROTATED`, `SOURCE_REVOKED`, each with `client_id` and `key_prefix`.
  - The internal source `SOC Platform` (`is_internal = true`, `client_id` null, type `soc_platform`, random unusable key hash) is created by a migration so it exists in every environment. It is listed without a Manage menu, and rotate or revoke on it returns 403: revoking it would silence lockout alerts, the same reasoning as protecting the last Super Admin.

- [ ] **Step 1: Write the failing tests:**
  - `test_only_super_admin_can_open_sources`: Super Admin 200; IT Manager, Analyst, Auditor, Client Viewer 403.
  - `test_registering_a_source_shows_the_key_once_and_stores_only_its_hash`: the page after POST shows a string matching `/anx_[a-z0-9]{8}_[A-Za-z0-9]{40}/`; `key_hash` equals `hash('sha256', $shown)`; no column holds the plain key; reloading the list does not show it.
  - `test_source_needs_an_active_client_and_an_allowed_type`: unknown or inactive `client_id`, and `type = 'soc_platform'` or `'shell'`, give validation errors.
  - `test_rotating_a_key_invalidates_the_old_one`.
  - `test_revoked_source_cannot_be_rotated_or_found_by_key`.
  - `test_internal_source_cannot_be_rotated_or_revoked`: 403, unchanged.
  - `test_source_actions_are_logged_without_the_key`: each action writes its event; no log row's `properties` contains the secret part.
  - `test_there_is_no_delete_route_for_sources`.
- [ ] **Step 2:** Run `sail artisan test --filter=AlertSourceManagementTest`. Expected: FAIL (route `sources.index` not defined).
- [ ] **Step 3:** Build the service, request, controller and views. The key goes to the view through a one-request session flash, the same pattern as the temporary password in Sprint 1, with "Copy this key now. It will not be shown again."
- [ ] **Step 4:** `DemoSeeder` registers sources matching wireframe 09 through the service: `VPN-GW` (Client A, Server auth), `WAF-01` (Client C, Firewall / WAF), `EDR-Console` (Client C, Endpoint detection), `Uptime-Mon` (Client B, Uptime). Keys are thrown away; the demo rotates one to get a usable key.
- [ ] **Step 5:** Run the filter, the full suite, Pint, the suite again. Expected: PASS.
- [ ] **Step 6:** Hand over: `feat(sources): alert sources with per-source api keys shown once and stored hashed; rotate and revoke logged; internal source protected`.

### Task 4: One validation path and the ingestion service

**Files:**
- Create: `app/Support/AlertPayload.php`, `app/Services/AlertIngestor.php`, `app/Support/IngestResult.php`
- Modify: `app/Support/AuditEvent.php` (`ALERT_REJECTED`)
- Test: `tests/Feature/Alerts/AlertIngestorTest.php`

**Interfaces:**
- Consumes: `Alert`, `AlertSource` and the enums (Task 2).
- Produces:
  - `AlertPayload::normalise(array $item): array`: trims strings; copies the incoming severity to `severity_reported` and maps it case-insensitively: `info`, `informational`, `low` → `low`; `medium`, `moderate`, `warning` → `medium`; `high`, `error`, `severe` → `high`; `critical`, `emergency` → `critical`; anything else is left as is and fails validation. Copies `detected_at` to `detected_at_reported`.
  - `AlertPayload::rules(): array`, for one item. Required: `severity` (the four values), `title` (string, max 200), `event_type` (`AlertEventType`), `asset` (string, max 255), `detected_at` (date with or without offset, no later than 5 minutes ahead). Optional: `external_id` (max 100), `description` (max 5000), `category` (max 50), `asset_type` (`AssetType`), `source_ip`, `destination_ip` (`ip`), `destination_port` (integer 1–65535), `username` (max 255). Uploads add required `source_tool` (max 100). Every string must be valid UTF-8. Other fields are kept in the raw payload only.
  - `AlertPayload::check(array $item, bool $fromFile = false): array{0: ?array, 1: array}` returns the normalised data or `null`, plus `field => first message` errors.
  - `AlertIngestor::ingest(?AlertSource $source, ?Client $client, array $items, AlertChannel $channel): IngestResult`. `$items` is `list<array{data: array, raw: string}>` of checked items. With a source, `client_id`, `alert_source_id` and `source_tool` come from it; for uploads, `client_id` from `$client` and `source_tool` from the row. Sets `received_at` now, converts `detected_at` to MYT, `raw_hash = sha256(raw)`. An `external_id` already stored for the same source (API) or the same client and `source_tool` (upload) is skipped and counted as a duplicate. One transaction per call.
  - `AlertIngestor::rejected(AlertChannel $channel, int $httpStatus, string $reason, array $context): void` writes `ALERT_REJECTED` with `client_id`, `source_id` or `filename`, `channel`, `http` (401, 413, 422, 429), `reason` (`unknown_key`, `invalid_fields`, `invalid_file`, `too_large`, `rate_limited`) and up to 20 `{item or row, field, message}` entries. It never stores rejected values (they may hold attacker text or personal data). This is what the ingestion error log on wireframe 09 reads.
  - `final class IngestResult { public function __construct(public array $createdIds, public int $duplicates, public array $rejected) {} }`.

- [ ] **Step 1: Write the failing tests:**
  - `test_api_ingest_takes_client_and_tool_from_source_and_keeps_raw_text`: `raw_payload` byte-identical to the given raw, `raw_hash` matches, `client_id` and `source_tool` from the source.
  - `test_upload_ingest_takes_client_from_argument_and_tool_from_row`.
  - `test_duplicate_external_id_is_skipped`: per source for API, per client and tool for uploads.
  - `test_detected_at_is_stored_in_myt_and_the_original_kept`: `2026-12-01T01:00:00Z` stored as `2026-12-01 09:00:00`, `detected_at_reported` = `2026-12-01T01:00:00Z`.
  - `test_severity_is_mapped_and_the_reported_value_kept`: `Warning` stored as `medium`, `severity_reported` = `Warning`.
  - `test_check_rejects_bad_values`: severity `urgent`, event_type `hack`, IP `999.1.1.1`, port `70000`, title of 201 chars, missing `asset`, detected_at a day ahead; each gives an error for its field.
  - `test_invalid_utf8_is_rejected` (Review Focus 4).
  - `test_rejection_is_logged_without_the_rejected_values`: `ALERT_REJECTED` holds field names and messages; its `properties` do not contain the submitted title.
- [ ] **Step 2:** Run `sail artisan test --filter=AlertIngestorTest`. Expected: FAIL (class not found).
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the filter, then the full suite. Expected: PASS.
- [ ] **Step 5:** Hand over: `feat(alerts): one validation and ingestion path; standard severity and myt time with the reported values kept; rejections logged without their values`.

### Task 5: REST ingestion API with per-source keys and rate limits

**Files:**
- Create: `routes/api.php`, `app/Http/Middleware/AuthenticateAlertSource.php`, `app/Http/Controllers/Api/AlertIngestController.php`
- Modify: `bootstrap/app.php` (add `api:` routing and alias `source.key`), `app/Providers/AppServiceProvider.php` (rate limiters)
- Test: `tests/Feature/Api/AlertIngestApiTest.php`

**Interfaces:**
- Consumes: `AlertSourceService::findByKey`, `AlertPayload::check`, `AlertIngestor::ingest`, `AlertIngestor::rejected`.
- Produces:
  - `POST /api/v1/alerts`, name `api.alerts.store`, middleware in this order: `throttle:alert-api-ip`, `source.key`, `throttle:alert-api-source`.
  - Request: header `Authorization: Bearer <key>`, body `{"alerts": [ {...}, ... ]}`, 1 to 100 items, body at most 1 MB.
  - Responses:
    - `201 {"accepted": n, "duplicates": d, "ids": [...], "rejected": [{"index": i, "errors": {"field": "message"}}]}` when at least one item is accepted or duplicate;
    - `422` with the same `rejected` list when every item is invalid, or when the envelope is wrong (no `alerts` array, 0 or more than 100 items);
    - `413` above 1 MB;
    - `401 {"message": "Unauthenticated."}` for missing, malformed, unknown, rotated or revoked keys, identical in every case;
    - `429` from the limiters.
  - Limiters: `alert-api-ip` 120 per minute by IP (slows key guessing); `alert-api-source` 60 requests per minute by source id. At 100 alerts per request that allows 6,000 alerts a minute, above NFR-4's 1,000 in 60 seconds.
  - Each item's `raw` is `json_encode` of that item as decoded from the body (`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`).
  - Logging: 401 → `ALERT_REJECTED` with reason `unknown_key` and the prefix if the header parsed; 413, 422 and partly rejected batches → `ALERT_REJECTED` through `rejected()`; 429 → `ALERT_REJECTED` reason `rate_limited`, at most once per key or IP per minute so a flood cannot also flood the log. Successful calls update `last_seen_at` and are not logged per call (the alerts are the record).

- [ ] **Step 1: Write the failing tests:**
  - `test_valid_key_ingests_a_batch`: 3 alerts, 201, `accepted = 3`, channel `api`.
  - `test_payload_cannot_choose_its_client`: items carrying `client_id` and `alert_source_id` of Client B, posted with Client A's key, are stored under Client A's source (Review Focus 1).
  - `test_resending_an_external_id_is_not_stored_twice`: the same body twice; the second response has `accepted = 0, duplicates = 1` (Review Focus 2).
  - `test_rotated_and_revoked_keys_get_the_same_401_as_unknown_keys`: identical status and body for a made-up, a rotated and a revoked key; three `ALERT_REJECTED` rows with `http = 401` (Review Focus 3).
  - `test_invalid_items_are_rejected_and_valid_ones_kept`: items 0 and 2 valid, item 1 with severity `urgent`: 201, `accepted = 2`, `rejected[0].index = 1`, one `ALERT_REJECTED` row.
  - `test_all_invalid_gives_422_and_saves_nothing`.
  - `test_envelope_limits`: no `alerts`, 0 items and 101 items give 422; more than 1 MB gives 413; each logged.
  - `test_source_rate_limit_returns_429_and_is_logged_once`: requests 61 to 70 in one minute get 429; one `rate_limited` row.
  - `test_api_has_no_session_or_csrf`: no session cookie set; the route has no `web` middleware.
- [ ] **Step 2:** Run `sail artisan test --filter=AlertIngestApiTest`. Expected: FAIL (404).
- [ ] **Step 3:** Implement. Bearer parse `^anx_([a-z0-9]{8})_([A-Za-z0-9]{40})$`; anything else counts as unknown.
- [ ] **Step 4:** Run the filter, the full suite (the route-coverage test in `TwoFactorTest` must still pass), Pint, the suite again. Expected: PASS.
- [ ] **Step 5: Evidence.** Save a `curl` session (good key 201, one bad item, wrong key 401, 61st call 429) to `docs/sprints/sprint-2/api-curl.txt` with the key replaced by `anx_xxxxxxxx_…`.
- [ ] **Step 6:** Hand over: `feat(api): rest alert ingestion with hashed per-source keys, identical 401s, per-alert validation, rate limits per ip and per source, every rejection logged (FR-1, NFR-1)`.

### Task 6: CSV/JSON upload and the ingestion error log (wireframe 09)

**Files:**
- Create: `app/Services/AlertFileParser.php`, `app/Exceptions/InvalidAlertFile.php`, `app/Http/Controllers/AlertUploadController.php`, `app/Http/Requests/AlertUploadRequest.php`, `resources/views/alerts/upload.blade.php`, `resources/views/alerts/partials/upload-form.blade.php`, `resources/views/admin/sources/partials/error-log.blade.php`, `public/samples/alerts-template.csv`
- Modify: `routes/web.php`, `app/Http/Controllers/Admin/AlertSourceController.php` (embed the upload form and error log on the sources page), `app/Support/AuditEvent.php` (`ALERTS_UPLOADED`)
- Test: `tests/Feature/Alerts/AlertUploadTest.php`, fixtures in `tests/Fixtures/alerts/`

**Interfaces:**
- Consumes: `AlertPayload::check`, `AlertIngestor::ingest` and `rejected`, `Client::visibleTo`.
- Produces:
  - Routes inside `security.setup`, `can:alerts.upload`: GET `/alerts/upload` (`alerts.upload.create`), POST `/alerts/upload` (`alerts.upload.store`), registered before `/alerts/{id}`. The "Upload CSV / JSON" button on wireframe 05 links here; the same partial form sits in the right-hand panel of wireframe 09 for the Super Admin.
  - Form as wireframe 09: Client (active clients), file (`.csv` or `.json`, at most 2 MB, at most 1,000 rows), "Download template" (`public/samples/alerts-template.csv`, fictional rows), "Validate & import". The result shows Accepted, Duplicates and Rejected counts and the first 20 row errors as "Row 58: The severity field must be one of ...", escaped.
  - `AlertFileParser::parse(UploadedFile $file): array` returns `list<array{line: int, data: array, raw: string}>`. Throws `InvalidAlertFile` with a readable message for an empty file, missing required columns (`source_tool`, `severity`, `title`, `event_type`, `asset`, `detected_at`), more than 1,000 rows, or unreadable JSON. CSV: strip a UTF-8 BOM, accept CRLF, header row required, `raw` is the original line. JSON: a top-level array of objects, `raw` is the re-encoded object.
  - `ALERTS_UPLOADED` logged with `client_id`, `filename` (basename, cut to 100 chars), `sha256` of the file, `accepted`, `duplicates`, `rejected`. Rejected rows also go through `AlertIngestor::rejected` (channel `upload`, `http = 422`).
  - Ingestion error log on the sources page (Super Admin): `ALERT_REJECTED` rows from the activity log, newest first, one line per rejected item or row, columns Time (MYT), Channel, Source / file, HTTP, Reason; period filter 24 h (default), 7 days, 30 days.

- [ ] **Step 1: Write the failing tests:**
  - `test_only_it_manager_and_super_admin_can_upload`: 200 for both; Analyst, Auditor, Client Viewer 403.
  - `test_valid_csv_and_json_files_are_ingested`: `valid.csv` and `valid.json` each create 3 alerts with channel `upload` under the chosen client.
  - `test_excel_style_csv_is_accepted`: `excel.csv` (BOM, CRLF, a quoted title with a comma) gives the same rows as `valid.csv` (Review Focus 5).
  - `test_bad_rows_are_rejected_with_row_numbers_and_good_rows_kept`: rows 3 and 5 invalid out of 6; 4 alerts saved; the page shows `Row 3:` and `Row 5:`; `ALERT_REJECTED` logged with both rows and the file's SHA-256.
  - `test_upload_rows_cannot_choose_their_client`: a `client_id` column is ignored (Review Focus 1).
  - `test_unreadable_file_is_rejected_and_logged`: bad JSON gives the parser's message and reason `invalid_file`.
  - `test_limits`: 1,001 rows, a 3 MB file and a `.php` file are refused.
  - `test_upload_is_logged_with_file_hash_and_counts`.
  - `test_error_log_lists_api_and_upload_rejections_and_shows_no_values`: one 401, one 429 and one bad upload row appear with the right Channel and HTTP; the rejected title text does not appear on the page.
- [ ] **Step 2:** Run `sail artisan test --filter=AlertUploadTest`. Expected: FAIL (route not defined).
- [ ] **Step 3:** Implement. Read the CSV with `SplFileObject` and `fgetcsv`; no spreadsheet library. A drag-and-drop area is a normal file input styled as wireframe 09, with no extra JavaScript library.
- [ ] **Step 4:** Run the filter, the full suite, Pint, the suite again. Expected: PASS.
- [ ] **Step 5:** Hand over: `feat(alerts): csv/json upload for it manager and super admin with per-row validation, template and file-hash logging; ingestion error log (FR-1, table 3.7)`.

### Task 7: Alert queue and alert detail (wireframes 05 and 06)

**Files:**
- Create: `app/Http/Controllers/AlertController.php`, `app/Http/Requests/AlertFilterRequest.php`, `resources/views/alerts/index.blade.php`, `resources/views/alerts/show.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Alerts/AlertQueueTest.php`

**Interfaces:**
- Consumes: `Alert::visibleTo`, `Client::visibleTo`, `AlertSeverity::label/badgeClass`, `AlertEventType::label`.
- Produces:
  - Routes inside `security.setup`, `can:alerts.view`: GET `/alerts` (`alerts.index`, lights up "Alert Queue"), GET `/alerts/{id}` (`alerts.show`).
  - Queue (05): tabs "All alerts (n)" and "Triage queue · New (n)" (Suppressed and False positives tabs come in Sprint 3). Search box for an IP (exact match on source or destination), an asset (prefix match) or an alert ID (`ALR-123`). Filters: Client (options only from `Client::visibleTo`), Severity, Status, Source tool, period (24 h default, 7 days, 30 days, all), validated by `AlertFilterRequest`. "Upload CSV / JSON" button only `@can('alerts.upload')`. Columns: Alert ID, Received (MYT), Source tool, Client · Asset ("Internal" when no client), Event type, Src → Dst (with `:port` when present, "—" when no IPs), Severity badge with text, Status. Newest first, 25 per page, "page x of y". No row checkboxes (Sprint 3 merge).
  - Detail (06): title line "ALR-n · <title>" with status. Fields: Event time (source) = `detected_at_reported`; Received (MYT, UTC+8); Source tool (with "API key anx_<prefix>" for API alerts); Client · Asset; Event type / category; Source → Destination; Severity (reported → normalised); Description. Panel "Raw log (stored unchanged, read-only)" with the raw payload in an escaped `<pre>` and its SHA-256. Panel "Processing trace (Figure 3.26)" with three lines in Sprint 2: "API key valid and within rate limit? Yes" (API only; "Uploaded file" for uploads, "Platform event" for system), "All required fields present and well-formed? Yes", "Normalised to MYT, severity, client and asset: Done". No analyst actions panel yet.

- [ ] **Step 1: Write the failing tests:**
  - `test_queue_shows_only_visible_alerts`: analyst on CLA sees the CLA alert's reference, not CLB's or the internal one.
  - `test_client_viewer_and_auditor_cannot_open_the_queue`: 403 for both (neither has `alerts.view` in Table 3.2).
  - `test_foreign_and_missing_alerts_give_identical_403`: analyst on CLA opening a CLB alert and `/alerts/999999` get byte-identical bodies; two `ACCESS_DENIED` rows.
  - `test_non_numeric_alert_id_gives_403`: `/alerts/1abc`.
  - `test_client_filter_cannot_reach_a_foreign_client`: analyst on CLA filtering `client_id` = CLB gets a validation error, never CLB alerts.
  - `test_search_finds_by_ip_asset_and_reference_within_scope`: searching a CLB alert's IP as a CLA analyst returns nothing.
  - `test_alert_text_is_escaped_on_queue_and_detail`: title `<script>alert(1)</script>` appears as `&lt;script&gt;`; `=HYPERLINK("http://x")` appears literally (Review Focus 4).
  - `test_detail_shows_raw_log_hash_and_reported_values`: SHA-256, `severity_reported` and `detected_at_reported` on the page.
  - `test_upload_button_only_for_uploaders`.
  - `test_sidebar_alert_queue_item_is_enabled`.
- [ ] **Step 2:** Run `sail artisan test --filter=AlertQueueTest`. Expected: FAIL (route `alerts.index` not defined).
- [ ] **Step 3:** Implement, using the scoped-lookup pattern for `show`.
- [ ] **Step 4:** Run the filter, the full suite, Pint, the suite again. Expected: PASS.
- [ ] **Step 5:** Hand over: `feat(alerts): client-scoped alert queue and detail per wireframes 05/06 with raw log, its hash and processing trace; identical 403 for foreign and missing alerts (FR-2, FR-14)`.

### Task 8: Account lockout raised as an alert

**Files:**
- Create: `app/Listeners/RaiseLockoutAlert.php`
- Test: `tests/Feature/Alerts/LockoutAlertTest.php`

**Interfaces:**
- Consumes: `AccountLockedOut` (dispatched in `app/Actions/Auth/AuthenticateUser.php`), the internal `SOC Platform` source (Task 3), `AlertPayload::check`, `AlertIngestor::ingest`.
- Produces: an alert built as a normal payload and passed through `AlertPayload::check` and `AlertIngestor::ingest($internalSource, null, ..., AlertChannel::System)`: severity `medium`, event_type `account_lockout`, title `Account locked after repeated failed sign-ins`, asset `SOC platform`, asset_type `web_application`, `username` = the account's email, `source_ip` = the request IP, the target's role in the raw payload, `external_id` = `lockout-<user id>-<locked_at as unix time>` so a retried event cannot double up.

- [ ] **Step 1: Write the failing tests:**
  - `test_five_failed_sign_ins_raise_one_internal_alert`: 5 wrong passwords for an analyst give exactly one alert from `SOC Platform` with channel `system`, event_type `account_lockout`, `client_id` null, the email and IP.
  - `test_it_manager_sees_the_lockout_alert_and_analyst_does_not`.
  - `test_unknown_email_lockout_raises_no_alert`: matches current behaviour, where unknown emails dispatch no event. Password spraying from one IP is a Sprint 3 rule.
- [ ] **Step 2:** Run `sail artisan test --filter=LockoutAlertTest`. Expected: FAIL (0 alerts).
- [ ] **Step 3:** Implement the listener (auto-discovered from `app/Listeners`).
- [ ] **Step 4:** Run the filter, then the full suite including `LockoutTest`. Expected: PASS.
- [ ] **Step 5:** Hand over: `feat(alerts): account lockout raised as an internal alert through the ingestion path (FR-11, section 3.5.3.1)`.

### Task 9: Simulated alert generator

**Files:**
- Create: `app/Console/Commands/SimulateAlerts.php`, `app/Support/DocumentationIp.php`
- Test: `tests/Feature/Alerts/SimulateAlertsTest.php`

**Interfaces:**
- Consumes: `AlertPayload::check`, `AlertIngestor::ingest` (channel `Simulator`), `AlertSource`.
- Produces:
  - `sail artisan soc:simulate-alerts {scenario : brute-force|noise} {--source= : alert source id} {--count=50}`. Refuses to run when `app()->isProduction()`, and refuses revoked or internal sources. `--count` between 1 and 10,000 (10,000 feeds the NFR-4 timing check in Sprint 7).
  - `brute-force`: `count` "Failed login" alerts (event_type `auth_failure`, severity `low` or `medium`, asset_type `server`) from one attacker IP against one asset and several usernames, at least 5 of them within 5 minutes (FR-3), ending with one "Successful login" (event_type `auth_success`, severity `medium`) from the same IP. Sprint 3's rule raises that pair to at least High (FR-5); the simulator does not.
  - `noise`: the mix on wireframe 05 (failed and successful logins, web attacks, port scans, malware on a server, service down), random severities, assets per client.
  - `DocumentationIp::random(): string` and `DocumentationIp::contains(string $ip): bool` for 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24.
  - Every generated item goes through `AlertPayload::check` before `ingest`, so the simulator exercises the real path.

- [ ] **Step 1: Write the failing tests:**
  - `test_brute_force_scenario_tells_the_story`: count 10 gives 11 alerts from one IP: 10 `auth_failure`, at least 5 within 5 minutes, one `auth_success` last.
  - `test_every_generated_ip_is_a_documentation_address`: 500 noise alerts; every `source_ip` and `destination_ip` passes `DocumentationIp::contains`.
  - `test_refuses_to_run_in_production`.
  - `test_refuses_revoked_internal_or_missing_sources`.
- [ ] **Step 2:** Run `sail artisan test --filter=SimulateAlertsTest`. Expected: FAIL (command not found).
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the filter, the full suite, Pint, the suite again. Expected: PASS.
- [ ] **Step 5:** Hand over: `feat(alerts): simulated alert generator (brute-force and noise) using rfc 5737 documentation addresses only`.

### Task 10: Sprint 2 close-out

- [ ] **Step 1:** Full suite, Pint, suite again. Save to `docs/sprints/sprint-2/test-output.txt` (readable output, not the agent JSON: run with the agent environment variables unset).
- [ ] **Step 2:** `sail composer audit` and `sail npm audit` to `docs/sprints/sprint-2/composer-audit.txt` and `npm-audit.txt`; patch and re-test anything found.
- [ ] **Step 3:** `sail artisan route:list -v` to `docs/sprints/sprint-2/routes.txt`; data dictionary for `alert_sources` and `alerts` with their triggers to `data-dictionary.txt`.
- [ ] **Step 4:** Write the manual test checklist (CSP on, clean demo data after `migrate:fresh --seed`, which Ishak approves first): register a source and see the key once; curl ingest good, partly bad, wrong key, rate-limited; Excel CSV upload with bad rows; the error log; the queue and detail as each role; a foreign alert ID; a lockout alert; the simulator; the tamper test on `alerts.raw_payload`.
- [ ] **Step 5:** After Ishak's results, write `docs/sprints/sprint-2-review.md` in the Sprint 1 format, including the wireframe decisions table above in section 8. Then the demo, feedback and `git tag sprint-2`.

## Known limitations this plan accepts

- The raw payload of an API item is the re-encoded JSON of that item, not the exact bytes of the HTTP body (whitespace and key order may differ). Its hash still proves it has not changed since it was received.
- The delete trigger on `alerts` will block the Sprint 6 retention purge (NFR-7: alerts 90 days online, 1 year archived). The purge procedure has to archive first, then drop and recreate the trigger under a privileged account, and log that it did.
- Upload de-duplication on (client, `source_tool`, `external_id`) is checked in code, not by a unique index, so two uploads of the same file at the same instant could both pass. Uploads are manual and rare; the file hash in `ALERTS_UPLOADED` makes such a double import easy to spot.
- API keys are bearer secrets over plain HTTP until Sprint 6 adds HTTPS staging; local development only until then.
- `source_ip` on the lockout alert is the request IP as Laravel sees it; behind a proxy it depends on the trusted-proxy settings (Sprint 6).
- Status values beyond `new` (Suppressed, False Positive, Linked to Case) arrive with correlation and triage in Sprint 3; the column and its index exist from this sprint.
