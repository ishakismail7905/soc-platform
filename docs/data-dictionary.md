# Data dictionary

Read from the MySQL database after all migrations, on 19 December 2026. Laravel's own cache, queue, password-reset and migration tables are left out. To read it again, run `php artisan db:table <name>`.

## activity_logs

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| occurred_at | datetime | No |  |  |
| user_id | bigint unsigned | Yes |  | Index |
| role | varchar(20) | Yes |  |  |
| client_id | bigint unsigned | Yes |  | Index |
| event | varchar(40) | No |  | Index |
| subject_type | varchar(255) | Yes |  | Index |
| subject_id | bigint unsigned | Yes |  |  |
| ip_address | varchar(45) | Yes |  |  |
| user_agent | varchar(255) | Yes |  |  |
| properties | longtext | Yes |  |  |
| prev_hash | char(64) | No |  |  |
| hash | char(64) | No |  | Unique |

## alert_sources

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| client_id | bigint unsigned | Yes |  | Index |
| name | varchar(100) | No |  |  |
| type | varchar(30) | No |  |  |
| is_internal | tinyint(1) | No | 0 | Index |
| key_prefix | char(8) | No |  | Unique |
| key_hash | char(64) | No |  |  |
| key_rotated_at | datetime | Yes |  |  |
| revoked_at | datetime | Yes |  |  |
| last_seen_at | datetime | Yes |  |  |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## alerts

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| client_id | bigint unsigned | Yes |  | Index |
| alert_source_id | bigint unsigned | Yes |  | Index |
| key_prefix | char(8) | Yes |  |  |
| channel | varchar(20) | No |  |  |
| source_tool | varchar(100) | No |  |  |
| external_id | varchar(100) | Yes |  |  |
| severity | varchar(10) | No |  | Index |
| severity_reported | varchar(20) | Yes |  |  |
| status | varchar(20) | No | new | Index |
| incident_id | bigint unsigned | Yes |  | Index |
| correlation_rule | varchar(10) | Yes |  |  |
| whitelist_entry_id | bigint unsigned | Yes |  | Index |
| triage_reason | varchar(500) | Yes |  |  |
| triaged_by | bigint unsigned | Yes |  | Index |
| triaged_at | datetime | Yes |  |  |
| title | varchar(200) | No |  |  |
| description | text | Yes |  |  |
| event_type | varchar(30) | No |  |  |
| category | varchar(50) | Yes |  |  |
| asset | varchar(255) | No |  |  |
| asset_type | varchar(20) | Yes |  |  |
| source_ip | varchar(45) | Yes |  | Index |
| destination_ip | varchar(45) | Yes |  |  |
| destination_port | smallint unsigned | Yes |  |  |
| username | varchar(255) | Yes |  |  |
| detected_at | datetime | No |  |  |
| detected_at_reported | varchar(40) | Yes |  |  |
| received_at | datetime | No |  |  |
| raw_payload | longtext | No |  |  |
| raw_hash | char(64) | No |  |  |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## case_comments

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| case_id | bigint unsigned | No |  | Index |
| user_id | bigint unsigned | No |  | Index |
| body | text | No |  |  |
| created_at | datetime | No | CURRENT_TIMESTAMP |  |

## case_evidence

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| case_id | bigint unsigned | No |  | Index |
| user_id | bigint unsigned | No |  | Index |
| original_name | varchar(255) | No |  |  |
| stored_path | varchar(255) | No |  | Unique |
| mime | varchar(100) | No |  |  |
| size | int unsigned | No |  |  |
| sha256 | char(64) | No |  |  |
| created_at | datetime | No | CURRENT_TIMESTAMP |  |

## case_notes

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| case_id | bigint unsigned | No |  | Index |
| user_id | bigint unsigned | No |  | Index |
| kind | varchar(20) | No |  |  |
| body | text | No |  |  |
| created_at | datetime | No | CURRENT_TIMESTAMP |  |

## cases

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| incident_id | bigint unsigned | No |  | Unique |
| client_id | bigint unsigned | Yes |  | Index |
| title | varchar(200) | No |  |  |
| client_summary | varchar(300) | Yes |  |  |
| severity | varchar(10) | No |  |  |
| status | varchar(20) | No | open | Index |
| assigned_to | bigint unsigned | Yes |  | Index |
| assigned_by | bigint unsigned | Yes |  | Index |
| assigned_at | datetime | Yes |  |  |
| acknowledged_at | datetime | Yes |  |  |
| opened_at | datetime | No |  |  |
| timers_started_at | datetime | Yes |  |  |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |
| resolved_at | datetime | Yes |  |  |
| resolved_by | bigint unsigned | Yes |  | Index |
| closed_at | datetime | Yes |  |  |
| closed_by | bigint unsigned | Yes |  | Index |
| root_cause | text | Yes |  |  |
| resolution_summary | text | Yes |  |  |
| lessons_learned | text | Yes |  |  |
| client_data_involved | tinyint(1) | Yes |  |  |
| client_notified_at | datetime | Yes |  |  |
| client_notified_by | bigint unsigned | Yes |  | Index |
| severity_manual | tinyint(1) | No | 0 |  |
| ack_due_at | datetime | Yes |  |  |
| ack_unit | varchar(20) | Yes |  |  |
| resolve_due_at | datetime | Yes |  |  |
| resolve_unit | varchar(20) | Yes |  |  |
| ack_flag | varchar(10) | No | none |  |
| resolve_flag | varchar(10) | No | none |  |
| reopened_count | smallint unsigned | No | 0 |  |

## client_user

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| client_id | bigint unsigned | No |  | Primary |
| user_id | bigint unsigned | No |  | Primary |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## clients

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| name | varchar(150) | No |  | Unique |
| code | varchar(20) | No |  | Unique |
| is_active | tinyint(1) | No | 1 |  |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## correlation_rules

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| code | varchar(10) | No |  | Unique |
| enabled | tinyint(1) | No | 1 |  |
| threshold | smallint unsigned | No |  |  |
| window_minutes | smallint unsigned | No |  |  |
| escalate_to | varchar(10) | Yes |  |  |
| updated_by | bigint unsigned | Yes |  | Index |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## incidents

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| client_id | bigint unsigned | Yes |  | Index |
| rule | varchar(10) | No |  |  |
| title | varchar(200) | No |  |  |
| severity | varchar(10) | No |  |  |
| status | varchar(20) | No | open |  |
| merged_into_id | bigint unsigned | Yes |  | Index |
| first_seen_at | datetime | No |  |  |
| last_seen_at | datetime | No |  |  |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## passkeys

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| user_id | bigint unsigned | No |  | Index |
| name | varchar(255) | No |  |  |
| credential_id | varchar(255) | No |  | Unique |
| credential | json | No |  |  |
| last_used_at | timestamp | Yes |  |  |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## password_histories

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| user_id | bigint unsigned | No |  | Index |
| password | varchar(255) | No |  |  |
| created_at | timestamp | No | CURRENT_TIMESTAMP |  |

## reports

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| type | varchar(20) | No |  |  |
| client_id | bigint unsigned | Yes |  | Index |
| case_id | bigint unsigned | Yes |  | Index |
| period_start | date | Yes |  |  |
| period_end | date | Yes |  |  |
| generated_by | bigint unsigned | Yes |  | Index |
| stored_path | varchar(255) | No |  | Unique |
| size | int unsigned | No |  |  |
| sha256 | char(64) | No |  |  |
| created_at | datetime | No | CURRENT_TIMESTAMP |  |
| scheduled_key | varchar(60) | Yes |  | Unique |

## response_targets

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| client_id | bigint unsigned | Yes |  | Index |
| severity | varchar(10) | No |  |  |
| ack_value | smallint unsigned | No |  |  |
| ack_unit | varchar(20) | No |  |  |
| resolve_value | smallint unsigned | No |  |  |
| resolve_unit | varchar(20) | No |  |  |
| reason | varchar(500) | Yes |  |  |
| updated_by | bigint unsigned | Yes |  | Index |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |
| client_key | bigint unsigned | Yes |  | Index |

## sessions

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | varchar(255) | No |  | Primary |
| user_id | bigint unsigned | Yes |  | Index |
| ip_address | varchar(45) | Yes |  |  |
| user_agent | text | Yes |  |  |
| payload | longtext | No |  |  |
| last_activity | int | No |  | Index |

## settings

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| key | varchar(100) | No |  | Unique |
| value | json | No |  |  |
| updated_by | bigint unsigned | Yes |  | Index |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## users

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| name | varchar(255) | No |  |  |
| email | varchar(255) | No |  | Unique |
| role | varchar(20) | Yes |  | Index |
| is_active | tinyint(1) | No | 1 |  |
| locked_at | timestamp | Yes |  |  |
| failed_login_attempts | tinyint unsigned | No | 0 |  |
| failed_two_factor_attempts | tinyint unsigned | No | 0 |  |
| must_change_password | tinyint(1) | No | 0 |  |
| password_changed_at | timestamp | Yes |  |  |
| last_login_at | timestamp | Yes |  |  |
| last_login_ip | varchar(45) | Yes |  |  |
| email_verified_at | timestamp | Yes |  |  |
| password | varchar(255) | No |  |  |
| two_factor_secret | text | Yes |  |  |
| two_factor_recovery_codes | text | Yes |  |  |
| two_factor_confirmed_at | timestamp | Yes |  |  |
| remember_token | varchar(100) | Yes |  |  |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |

## whitelist_entries

| Field | Type | Empty allowed | Default | Key |
|---|---|---|---|---|
| id | bigint unsigned | No |  | Primary |
| cidr | varchar(49) | No |  |  |
| label | varchar(100) | No |  |  |
| client_id | bigint unsigned | Yes |  | Index |
| expires_at | datetime | Yes |  |  |
| created_by | bigint unsigned | No |  | Index |
| removed_at | datetime | Yes |  |  |
| removed_by | bigint unsigned | Yes |  | Index |
| created_at | timestamp | Yes |  |  |
| updated_at | timestamp | Yes |  |  |
