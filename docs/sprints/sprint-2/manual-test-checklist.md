# Sprint 2 manual test checklist (alert ingestion)

Run in the browser with **CSP on** (`SOC_CSP_ENABLED=true`), on clean demo data, with the console open on every page. IDs continue from Sprint 1 (TC-01 to TC-13). Record Actual and Result for each, and save screenshots to `~/fyp/sprint-2-evidence/` named by test ID.

**Never show a full API key on screen or in a screenshot.** Blur it the same way as QR codes and recovery codes. `curl` output saved for evidence uses `anx_xxxxxxxx_…` in place of the key.

## Before you start

1. `sail artisan migrate:fresh --seed` (wipes local data: only after Ishak agrees).
2. `sail artisan schedule:work` in a second terminal.
3. Sign in as `superadmin@demo.test` in one window and `nadia@demo.test` (IT Manager) in a second, private window.

## Test cases

| ID | Requirement | Steps | Expected |
|---|---|---|---|
| TC-14 | FR-1, Table 3.7 | Super Admin → Alert Sources. Check the four demo sources and SOC Platform. Register `Test-WAF` for Client B, type Firewall / WAF. Reload the page. | Key shown once in a yellow box with "Copy this key now"; after reload only `anx_<prefix>_••••` shows. SOC Platform has no Manage menu. Activity log has `SOURCE_REGISTERED` with the prefix and no key. |
| TC-15 | FR-1, NFR-1 | Manage → Rotate key on VPN-GW; copy the new key into a shell variable (`KEY=...`, not echoed). Run the `curl` commands below: one good batch, one batch with a bad item, a made-up key, then 61 quick requests. | 201 with `accepted: 2`; 201 with `accepted: 1` and `rejected[0].index = 1`; 401 `Unauthenticated.`; requests 61+ get 429. |
| TC-16 | FR-1 (each rejection logged) | Back on Alert Sources, look at the Ingestion error log. | Lines for the bad item (422, field and rule, no value), the made-up key (401, "API key not recognised", `unknown key anx_…`) and one 429 line. |
| TC-17 | FR-1, Table 3.7 | As IT Manager: Alert Queue → Upload CSV / JSON → Download template, open it in LibreOffice Calc, add a row with severity `urgent`, save as CSV (Excel format). Upload it for Client A. | Accepted 2, Rejected 1 with "Row 4: The severity field must be one of …". The error log shows the file name and row. `ALERTS_UPLOADED` row in the activity log with the file's SHA-256. |
| TC-18 | FR-1 | Upload the same file again. Then upload a `.php` file renamed to `.csv`, and a 3 MB file. | Second upload: Accepted 0, Already received 2. The other two are refused before reading. |
| TC-19 | FR-2, FR-14 | Sign in as Aiman (analyst, Clients A and C). Open Alert Queue, then an alert's detail. | Only Client A/C alerts. Detail shows reported vs normalised severity, source time vs MYT, raw log with SHA-256, processing trace. No upload button. |
| TC-20 | FR-14, NFR-2 | As Aiman, type `/alerts/<id of a Client B alert>` and `/alerts/999999`. Then filter the queue with `?client_id=<Client B id>`. | Identical 403 pages for both, two `ACCESS_DENIED` rows; the filter is refused. |
| TC-21 | Table 3.2 | As the Client Viewer and the Auditor, type `/alerts` and `/alerts/upload`. | 403 for both. |
| TC-22 | FR-11 | Five wrong passwords for `hafiz@demo.test`. As IT Manager open the queue; as Aiman open the queue. | IT Manager sees "Account locked" from SOC Platform, client "Internal", with the IP. Aiman does not see it. |
| TC-23 | FR-3 data | `sail artisan soc:simulate-alerts brute-force --source=<VPN-GW id> --count=8`, then `noise --count=200`. | 9 brute-force alerts from one 203.0.113.x address ending in a successful login; 200 mixed alerts. Every IP in the queue is from 192.0.2.x, 198.51.100.x or 203.0.113.x. |
| TC-24 | NFR-3 | `sail mysql`, then `UPDATE alerts SET raw_payload = 'x' WHERE id = 1;` then `DELETE FROM alerts WHERE id = 1;` then `UPDATE alerts SET status = 'new' WHERE id = 1;` | `1644 alerts raw payload is immutable`; `1644 alerts are append-only`; the status update succeeds (triage needs it). `sail artisan soc:audit-verify` still OK. |
| TC-25 | NFR-1 (CSP) | Look at the console on Alert Sources, Alert Queue, Alert Detail and the upload page. | No CSP violations. |

## curl commands for TC-15

```bash
# KEY holds the rotated VPN-GW key. Do not echo it.
URL=http://localhost:8080/api/v1/alerts
NOW=$(date -Iseconds)

curl -s -w '\nHTTP %{http_code}\n' -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -X POST $URL \
  -d '{"alerts":[{"external_id":"tc15-1","severity":"Warning","title":"Failed SSH login","event_type":"auth_failure","asset":"vpn-gw-01","source_ip":"203.0.113.45","destination_ip":"192.0.2.5","destination_port":22,"detected_at":"'$NOW'"},{"external_id":"tc15-2","severity":"high","title":"Successful SSH login","event_type":"auth_success","asset":"vpn-gw-01","source_ip":"203.0.113.45","detected_at":"'$NOW'"}]}'

curl -s -w '\nHTTP %{http_code}\n' -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -X POST $URL \
  -d '{"alerts":[{"external_id":"tc15-3","severity":"low","title":"Port scan","event_type":"port_scan","asset":"edge-fw","detected_at":"'$NOW'"},{"severity":"urgent","title":"x","event_type":"other","asset":"y","detected_at":"'$NOW'"}]}'

curl -s -w '\nHTTP %{http_code}\n' -H "Authorization: Bearer anx_abcdefgh_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA" -H 'Content-Type: application/json' -X POST $URL -d '{"alerts":[]}'

for i in $(seq 1 62); do curl -s -o /dev/null -w '%{http_code} ' -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -X POST $URL \
  -d '{"alerts":[{"severity":"low","title":"burst","event_type":"other","asset":"x","detected_at":"'$NOW'"}]}'; done; echo
```

Save the output (key replaced) to `docs/sprints/sprint-2/api-curl.txt`.
