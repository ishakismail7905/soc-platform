# Sprint 3 manual test checklist (correlation, whitelist, triage)

Run in the browser with **CSP on**, on clean demo data (`migrate:fresh --seed`, only with Ishak's agreement), console open. IDs continue from Sprint 2 (TC-14 to TC-25). Screenshots to `~/fyp/sprint-3-evidence/`.

Source ids: see Alert Sources (VPN-GW and Test-WAF style sources). Use `sail artisan soc:simulate-alerts <scenario> --source=<id>` for traffic; RFC 5737 addresses only.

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
