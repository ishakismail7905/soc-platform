<?php

// Security parameters for the Ardia SOC system.
// Sources: Chapter 3 Table 3.1 (FR11) and client interview Q12.
return [

    'password' => [
        // FR11: minimum 12 characters.
        'min_length' => 12,
        // FR11 / Q12: mixed character types. NIST SP 800-63B-4 advises
        // against composition rules, so this can be switched off.
        'require_mixed_types' => (bool) env('SOC_PASSWORD_MIXED_TYPES', false),
        // FR11: no reuse of recent passwords (depth chosen in plan, open decision 3).
        'history' => 5,
    ],

    'lockout' => [
        // FR11: lock the account after 5 failed attempts.
        'max_attempts' => 5,
    ],

    // Decision D-5: the platform watches its own activity log and raises internal alerts.
    // threshold events within window_minutes; one alert per window per IP or account.
    'detections' => [
        // LOGIN_FAILED with an unknown email, counted per source IP.
        'password_spraying' => ['threshold' => 10, 'window_minutes' => 10],
        // TWO_FACTOR_FAILED for one account: the password has probably leaked.
        'two_factor_guessing' => ['threshold' => 3, 'window_minutes' => 10],
        // ACCESS_DENIED for one signed-in user: probing other clients' records.
        'idor_probing' => ['threshold' => 5, 'window_minutes' => 5],
    ],

    // FR-9: a case is flagged "near" once this share of a response target has been used
    // (Section 3.5.3.2); past the due time it is "breached".
    'targets' => [
        'near_percent' => 75,
    ],

    // The connection for the retention purge and backups (Plan 6). Never used by a web request.
    'admin_connection' => env('SOC_ADMIN_CONNECTION', 'mysql_admin'),

    // Backups (Plan 6 D-3): 32 random bytes in base64, kept apart from APP_KEY and from the backups.
    'backup_key' => env('BACKUP_KEY'),
    'backup_copies' => 14,
    // Scratch database for the restore check. Emptied and dropped by soc:restore, so never a real one.
    'restore_database' => env('SOC_RESTORE_DATABASE', 'soc_restore_check'),

    // NFR1: Content Security Policy header. Off locally for the Vite dev server.
    'csp_enabled' => (bool) env('SOC_CSP_ENABLED', true),

    // Demo accounts only (DemoSeeder). Never set in production.
    'seed_password' => env('SEED_PASSWORD'),
];
