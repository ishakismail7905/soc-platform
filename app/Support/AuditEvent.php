<?php

namespace App\Support;

/**
 * Activity-log event codes. Values match wireframe 15 (Activity Log).
 */
final class AuditEvent
{
    public const AUTH_LOGIN = 'LOGIN';

    public const AUTH_LOGOUT = 'LOGOUT';

    public const AUTH_FAILED = 'LOGIN_FAILED';

    public const AUTH_LOCKOUT = 'ACCOUNT_LOCKED';

    public const AUTH_SESSION_TERMINATED = 'SESSION_TERMINATED';

    public const AUTH_PASSWORD_CHANGED = 'PASSWORD_CHANGED';

    public const AUTH_2FA_ENABLED = 'TWO_FACTOR_ENABLED';

    public const AUTH_2FA_DISABLED = 'TWO_FACTOR_DISABLED';

    public const AUTH_2FA_FAILED = 'TWO_FACTOR_FAILED';

    public const AUTH_RECOVERY_CODE_USED = 'RECOVERY_CODE_USED';

    public const USER_CREATED = 'USER_CREATED';

    public const USER_UPDATED = 'USER_UPDATED';

    public const USER_ROLE_CHANGED = 'PERMISSION_CHANGE';

    public const USER_DEACTIVATED = 'USER_DEACTIVATED';

    public const USER_REACTIVATED = 'USER_REACTIVATED';

    public const USER_UNLOCKED = 'ACCOUNT_UNLOCKED';

    public const USER_PASSWORD_RESET = 'PASSWORD_RESET_FORCED';

    public const USER_2FA_RESET = 'TWO_FACTOR_RESET';

    public const CLIENT_CREATED = 'CLIENT_CREATED';

    public const CLIENT_UPDATED = 'CLIENT_UPDATED';

    public const CLIENT_DEACTIVATED = 'CLIENT_DEACTIVATED';

    public const CLIENT_REACTIVATED = 'CLIENT_REACTIVATED';

    public const ACCESS_DENIED = 'ACCESS_DENIED';

    public const AUDIT_EXPORTED = 'EXPORT';

    // Sprint 2: alert sources and ingestion (FR-1)
    public const SOURCE_REGISTERED = 'SOURCE_REGISTERED';

    public const SOURCE_KEY_ROTATED = 'SOURCE_KEY_ROTATED';

    public const SOURCE_REVOKED = 'SOURCE_REVOKED';

    public const ALERT_REJECTED = 'ALERT_REJECTED';

    public const ALERTS_UPLOADED = 'ALERTS_UPLOADED';

    // Sprint 3: correlation rules, whitelist and analyst triage (FR-3 to FR-6)
    public const RULE_UPDATE = 'RULE_UPDATE';

    public const WHITELIST_ADDED = 'WHITELIST_ADDED';

    public const WHITELIST_REMOVED = 'WHITELIST_REMOVED';

    public const INCIDENT_CREATED = 'INCIDENT_CREATED';

    public const ALERT_FALSE_POSITIVE = 'ALERT_FALSE_POSITIVE';

    public const INCIDENT_SPLIT = 'INCIDENT_SPLIT';

    public const ALERTS_MOVED = 'ALERTS_MOVED';

    public const INCIDENT_MERGED = 'INCIDENT_MERGED';

    // Sprint 4: case management and response targets (FR-7 to FR-10)
    public const CASE_ASSIGN = 'CASE_ASSIGN';

    public const CASE_ACKNOWLEDGED = 'CASE_ACKNOWLEDGED';

    public const CASE_NOTE_ADDED = 'CASE_NOTE_ADDED';

    public const CASE_EVIDENCE_ADDED = 'CASE_EVIDENCE_ADDED';

    public const CASE_CLIENT_DATA_FLAGGED = 'CASE_CLIENT_DATA_FLAGGED';

    public const CASE_RESOLVED = 'CASE_RESOLVED';

    public const CASE_RETURNED = 'CASE_RETURNED';

    public const CASE_CLOSED = 'CASE_CLOSED';

    public const CASE_REOPENED = 'CASE_REOPENED';

    public const CASE_SEVERITY_CHANGED = 'CASE_SEVERITY_CHANGED';

    public const CASE_CLIENT_NOTIFIED = 'CASE_CLIENT_NOTIFIED';

    public const TARGET_NEAR = 'TARGET_NEAR';

    public const TARGET_BREACH = 'TARGET_BREACH';

    public const TARGETS_UPDATED = 'TARGETS_UPDATED';

    /** Every event code, for the activity-log filter and its validation. @return list<string> */
    public static function all(): array
    {
        $codes = array_values(array_unique((new \ReflectionClass(self::class))->getConstants()));
        sort($codes);

        return $codes;
    }
}
