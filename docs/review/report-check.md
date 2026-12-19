# The report checked against the system

Checked on 19 December 2026 against the report dated 12 December 2026 (Chapters 1 to 4.3). Each statement was compared with the code that decides it. Where the report text and its own wireframe disagreed, the wireframe was taken as what was agreed.

## Result by requirement

| Requirement | Result | Main test |
|---|---|---|
| FR-1 Ingestion and validation | Met. Fixed: a deactivated client's key kept working | AlertIngestApiTest, AlertUploadTest |
| FR-2 Alert record | Met | AlertRecordTest |
| FR-3 Correlation rules | Met. Fixed: one host written in different letter case counted as several | CorrelationEngineTest |
| FR-4 Rule settings and whitelist | Met | RuleSettingsTest, WhitelistTest |
| FR-5 Severity and case creation | Met. Fixed: duplicate cases for repeated malware on one server; a login shortly after a brute force was not raised to High | CorrelationEngineTest |
| FR-6 Analyst alert handling | Met. Fixed: split and merge reasons were missing from the case audit trail | FalsePositiveTest, MergeSplitTest |
| FR-7 Case record | Met, see wording 9 | CaseRecordTest, CaseWorkflowTest |
| FR-8 Status and assignment | Met | CaseReviewTest, CaseListTest |
| FR-9 Response targets | Met. Fixed: wrong text for working-day targets; "View all" listed cases that were on time | TargetMonitorTest, ResponseTargetTest |
| FR-10 Audit trail and activity log | Met, see wording 4 | ActivityLogTest, AuditViewerTest |
| FR-11 Authentication and accounts | Met. Fixed: deactivated accounts could be recognised at sign-in; no way to unlock the only Super Admin | LockoutTest, PasswordPolicyTest, SessionEndTest |
| FR-12 Two-factor authentication | Met | TwoFactorTest |
| FR-13 Roles and user management | Met. Fixed: editing a user removed their deactivated clients | RolePermissionMatrixTest, UserManagementTest |
| FR-14 Client data separation | Met. Fixed: admin addresses revealed which record numbers exist | ClientIsolationTest, ClientPortalTest |
| FR-15 Dashboards | Met, see wording 11 | RoleDashboardTest, DashboardMetricsTest |
| FR-16 Reports | Met, see wording 10 | ReportTest, ScheduledReportTest |
| NFR-1 Web security | Met in code. HTTPS needs the staging setup | HeadersTest, StagingTest |
| NFR-2 Access security | Met | RolePermissionMatrixTest |
| NFR-3 Data integrity | Met, see wording 3 and 17 | ActivityLogTest, RetentionTest |
| NFR-4 Performance | Met in the automatic test and in the Sprint 6 staging timings | VolumeTest |
| NFR-5 Browsers and mobile | Met in Chromium and Firefox: every main page for five roles opened without errors, and none scrolled sideways at 375 px. **Chrome, Edge and a real phone still need a person** (TC-62) | checked by script, not in the test suite |
| NFR-6 Portability | Met, see wording 15. Staging needs Podman | docker/staging-check.sh |
| NFR-7 Retention | Met, see wording 14 | RetentionTest |
| NFR-8 Privacy | Met as a design | none |
| NFR-9 Maintainability | Met. The README and maintainer guide were missing and are now written | VolumeTest |
| NFR-10 Availability | Met as a design, with nightly backups | BackupTest |

## Report sentences to correct

In these places the code is right, or follows the wireframe, and the sentence is not. The wording is a suggestion: put it in your own words.

| # | Where | The report says | What the system does |
|---|---|---|---|
| 1 | 3.5.3.1, Figure 3.26 | A Critical alert or server malware skips correlation | The rules are tried first, so it can join a matching open case. If none matches, it gets a case at once. This is what prevents duplicates |
| 2 | 3.5.3.1 | Each rejection is logged | Rejections are logged, but repeated bad keys and rate-limit refusals are summarised, so a flood cannot fill the log |
| 3 | 3.5.3.1, 4.3 | The raw log is stored exactly as received | CSV rows are. JSON is decoded and written out again, so spacing and number format can change. After that it can never be changed |
| 4 | 3.5.3.1 | Every outcome is written to the audit trail | Every incident opened, severity change and user action is. An alert that is suppressed, stays New or joins an existing case is recorded on the alert and shown in its processing trace |
| 5 | 3.5.3.1 | Account lockouts are sent through the same API | They go through the same checks and storage inside the system, under an internal source that has no usable key |
| 6 | Tables 3.2 and 3.7 | Only the SOC Analyst marks false positives, merges and splits. The Super Admin only administers | The IT Manager and Super Admin can also do these. The Super Admin can do everything the IT Manager can |
| 7 | Table 3.2 | The Super Admin exports all data | Audit log, closed cases, reports and case evidence can be exported. There is no export of alerts or users |
| 8 | Table 3.7 | The Client Viewer generates reports | The Client Viewer only downloads their own monthly report |
| 9 | Tables 3.2 and 3.7 | The client-notification decision is recorded | The time the client was told is recorded, as Figure 4.12 shows. "We decided not to tell them" cannot be recorded |
| 10 | Figure 4.16 text | Daily and weekly summaries for a chosen client and date range | They cover all clients for a chosen day or week, as the wireframe shows. The monthly report is for one client |
| 11 | Figure 3.21 text | The listed items are on the dashboard | The IT Manager dashboard has them. The analyst workspace shows own cases and the triage queue, as in Figure 4.4 |
| 12 | Figure 4.4 text | Each case shows its acknowledgement deadline | It shows the time left on the target that is running: acknowledgement first, then resolution |
| 13 | Figure 4.5 text | A tab for each alert status; the alert time | Tabs are All, New, Suppressed and False positives. Linked alerts are found with the Status filter. The time shown is when the alert was received |
| 14 | Figure 4.18 text | Retention settings cover audit records | They cover raw alerts and alerts linked to cases. Audit records are never deleted |
| 15 | NFR-6 | Moves to a server without code changes | No application code changes. The address in the Caddyfile and the settings file must be edited |
| 16 | Figure 4.13 text | Targets count working days only | Targets in minutes and hours run day and night. Only targets set in working days skip weekends. Public holidays are not skipped |
| 17 | 4.3 | Records with evidential value are never deleted | Expired alerts are archived and then deleted, as NFR-7 asks |
| 18 | 4.3 | client_id is on every client-owned table | It is on clients' alerts, sources, incidents, cases and reports. Notes, evidence and comments belong to a client through their case |
| 19 | 4.2, Figure 4.19 | A "Log out" button; a Session ended page | The button says "Sign out". Session ended is a message on the sign-in page |
| 20 | Figure 4.2 text | Recovery codes are shown only once | The page shows them once. A signed-in user who enters their password again can still request them |
| 21 | 4.1 and 4.2 | Wireframes are "high fidelity", then "low-fidelity" | Use one term |
| 22 | 4.1 | "Figure 3.26 and Figure 3.7" | Should be Figure 3.27 |

## Parts of the report that are still empty

- The data dictionary lists some field names of the users table with no types. [data-dictionary.md](../data-dictionary.md) has all 19 tables. The users table also needs `two_factor_confirmed_at`, `failed_two_factor_attempts`, `remember_token`, `created_at` and `updated_at`. The report promises Tables 4.2 to 4.17, which is 16; decide which tables to include and correct the range.
- Sections 4.3.2 to 4.8 are announced in 4.1 but not written. Figure 4.13's text points to Section 4.4.2.
- Appendix B, the user manual, is empty.
- Table 3.5 and Section 1.5.1 name Fedora Linux. Check that this still matches the laptop used.

## How it was checked

- All 490 automatic tests pass on MySQL 8.4 with PHP 8.5.
- The app was run on demo data and driven in a browser: sign-in with two-factor for all seven accounts, an alert sent by API, one case worked from assignment to closing, the auditor's extract, a PDF report, a deactivated client, and 21 addresses that each role must be refused.

## What was not checked

- The staging stack over HTTPS, because Podman is not installed on the machine used for this review.
- Chrome and Edge themselves, a real phone, and the manual test list in `docs/uat/`.
- Literature, references and Chapter 2.
