# User acceptance test with Ardia Nexus

**For:** Ardia Nexus Sdn. Bhd. **From:** Ishak bin Ismail, UPTM. Send this at least two weeks before the session.

We ask you to try the system in your own roles and decide whether it does what was agreed in the FYP1 report. The session takes about two hours. Everything runs on one laptop and all data is fictional: Client A, B and C, invented staff, and IP addresses reserved for documentation. Please do not enter real client data.

## Who takes part

| Role in the system | Suggested person |
|---|---|
| IT Manager | Whoever assigns and closes incidents today |
| SOC Analyst | One or two people who handle alerts |
| Client Viewer | Someone who can judge what a client may see |
| Auditor | Someone who checks records, if available |
| Super Admin | Ishak, or your system administrator |

## Scenarios

Each scenario is accepted when every criterion is met. Mark it Accepted, Accepted with remarks, or Not accepted.

| No. | Scenario | Who | Accepted when | Requirements |
|---|---|---|---|---|
| UAT-1 | Sign in with a password and an authenticator code; type a wrong password five times on a spare account | Everyone | Staff cannot get in without the code; the spare account is locked and the IT Manager sees an alert about it | FR-11, FR-12 |
| UAT-2 | A brute-force attack on Client A arrives from a monitoring tool (simulated) | Analyst | Many alerts become one incident of at least High severity, and the analyst can explain from the screen why | FR-1 to FR-3, FR-5 |
| UAT-3 | Upload a CSV file with one wrong row | IT Manager | Good rows are stored, the wrong row is refused with a clear reason | FR-1 |
| UAT-4 | Mark an alert as a false positive; whitelist an office address | Analyst, IT Manager | The alert leaves the queue with a reason; later alerts from that address are suppressed but still visible | FR-4, FR-6 |
| UAT-5 | Work a case from start to end: assign, acknowledge, note, evidence, resolve, return once, close | IT Manager, Analyst | Every step is possible only for the right person, and the timeline shows who did what and when | FR-7, FR-8, FR-10 |
| UAT-6 | Leave a Critical case unacknowledged for 15 minutes | IT Manager | It is flagged near, then breached, and the escalation banner appears | FR-9 |
| UAT-7 | Open the client portal as Client A | Client Viewer | Only Client A's incidents, in neutral wording, with nothing Ardia Nexus would not tell a client | FR-14 |
| UAT-8 | Client separation, see below | Analyst, Client Viewer | No step shows anything of another client | FR-14, NFR-2 |
| UAT-9 | Read the dashboard, then make a monthly report for Client A | IT Manager | The numbers agree with the case list; the PDF could be sent to a client as it is | FR-15, FR-16 |
| UAT-10 | Find out who closed a given case, and export the closed cases | Auditor | Found within two minutes; nothing can be changed | FR-10, Table 3.2 |
| UAT-11 | Change the retention period; add a user and deactivate them while they are signed in | Super Admin | The change needs a reason and is logged; the user is signed out at once | FR-13, NFR-7 |
| UAT-12 | Speed, see below | Ishak shows it | Within the limits | NFR-4 |

**Overall acceptance:** UAT-1, 2, 5, 7 and 8 must be accepted. For the others, remarks are written down with an agreed decision.

## UAT-8: client separation script

Before the session, Ishak notes the number of one alert, one case and one monthly report of **Client B**.

| Step | Signed in as | Do this | Must happen |
|---|---|---|---|
| 1 | Analyst of Clients A and C | Look through the alert queue and all cases | No Client B anywhere |
| 2 | Same | Change the number in the address bar to Client B's alert, then to 999999 | The same "You don't have access" page both times |
| 3 | Same | Do the same with Client B's case | The same page both times |
| 4 | Same | Add `?client_id=` and Client B's number to the alert queue address | Refused |
| 5 | Client A viewer | Open the portal; change `?case=` to Client B's case | The same page |
| 6 | Same | Change the number in a report's download address to Client B's report | The same page |
| 7 | Same | Type `/alerts`, `/cases`, `/audit` and `/reports` | Refused each time |
| 8 | Auditor | Open the activity log and filter on `ACCESS_DENIED` | Each refused page from steps 2, 3 and 5 to 7 is listed with name and time |

## UAT-12: speed (NFR-4)

Limits: pages within 3 seconds with 10,000 alerts stored, and 1,000 alerts received within 60 seconds.

1. Fill staging the day before: `docker/staging.sh artisan soc:simulate-alerts noise --source=<id> --count=10000`. Take a backup first, because alerts cannot be deleted afterwards.
2. Receiving: `docs/uat/ingest-timing.sh` (its first lines explain how to pass the key). Run it three times, one minute apart, and write down all three.
3. Pages: in Chromium, F12 → Network, tick "Disable cache". Open the dashboard, alert queue, incident cases and one case three times each, and write down the "Load" time at the bottom. The slowest counts.

Record the laptop model, memory and browser version with the results.

## Remarks and sign-off

| No. | Result | Remark | Decision |
|---|---|---|---|
| | | | |

Name, position, date and signature of the Ardia Nexus representative:
