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

    // A case ended by triage: merged into another case, or dismissed when its last alert became a false positive.
    public const CASE_MERGED = 'CASE_MERGED';

    public const CASE_DISMISSED = 'CASE_DISMISSED';

    // An evidence file on disk no longer matches the size and SHA-256 recorded at upload; it was not sent.
    public const EVIDENCE_INTEGRITY_FAILED = 'EVIDENCE_INTEGRITY_FAILED';

    public const TARGET_NEAR = 'TARGET_NEAR';

    public const TARGET_BREACH = 'TARGET_BREACH';

    public const TARGETS_UPDATED = 'TARGETS_UPDATED';

    // Sprint 5: client portal (FR-14) and settings
    public const SENSITIVE_VIEW = 'SENSITIVE_VIEW';

    public const CASE_CLIENT_SUMMARY_CHANGED = 'CASE_CLIENT_SUMMARY_CHANGED';

    public const CASE_CLIENT_COMMENT = 'CASE_CLIENT_COMMENT';

    public const SETTINGS_UPDATED = 'SETTINGS_UPDATED';

    // Sprint 5: PDF reports (FR-16). Downloads are logged as EXPORT.
    public const REPORT_GENERATED = 'REPORT_GENERATED';

    // A report file is missing or no longer matches the size and SHA-256 recorded when it was made; it was not sent.
    public const REPORT_INTEGRITY_FAILED = 'REPORT_INTEGRITY_FAILED';

    // Sprint 6: operations (NFR-7, NFR-10). The newest log hash was written outside the database.
    public const AUDIT_ANCHORED = 'AUDIT_ANCHORED';

    // Expired alerts were written to an archive file; then deleted from the database (or an expired file was deleted).
    public const RETENTION_ARCHIVED = 'RETENTION_ARCHIVED';

    public const RETENTION_PURGED = 'RETENTION_PURGED';

    public const BACKUP_CREATED = 'BACKUP_CREATED';

    public const BACKUP_RESTORED = 'BACKUP_RESTORED';

    /** Every event code, for the activity-log filter and its validation. @return list<string> */
    public static function all(): array
    {
        $codes = array_values(array_unique((new \ReflectionClass(self::class))->getConstants()));
        sort($codes);

        return $codes;
    }

    /**
     * The events shown on the case audit trail tab (wireframe 15, FR-10): every case change
     * (CASE_*), the target monitor's flags (TARGET_NEAR, TARGET_BREACH), the incident behind the
     * case (INCIDENT_*, ALERTS_MOVED), false positives that changed it and evidence integrity failures. Downloads and extracts
     * of a case, and a client opening it (EXPORT and SENSITIVE_VIEW with the case as subject), are added by the query, not listed here.
     * The same goes for the REPORT_* events of an incident report.
     * TARGETS_UPDATED is configuration, not a case event, so it stays on the activity log only.
     *
     * @return list<string>
     */
    public static function caseTrail(): array
    {
        return array_values(array_filter(self::all(), fn (string $code) => str_starts_with($code, 'CASE_')
            || str_starts_with($code, 'INCIDENT_')
            || in_array($code, [self::TARGET_NEAR, self::TARGET_BREACH, self::ALERTS_MOVED, self::ALERT_FALSE_POSITIVE, self::EVIDENCE_INTEGRITY_FAILED], true)));
    }
}
