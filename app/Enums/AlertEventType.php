<?php

namespace App\Enums;

/**
 * What happened, from a fixed list so the Sprint 3 correlation rules (FR-3, FR-5)
 * can match on it. Labels follow wireframe 05.
 */
enum AlertEventType: string
{
    case AuthFailure = 'auth_failure';
    case AuthSuccess = 'auth_success';
    case AccountLockout = 'account_lockout';
    case Malware = 'malware';
    case WebAttack = 'web_attack';
    case PortScan = 'port_scan';
    case FirewallBlock = 'firewall_block';
    case Availability = 'availability';
    case PolicyViolation = 'policy_violation';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::AuthFailure => 'Failed login',
            self::AuthSuccess => 'Successful login',
            self::AccountLockout => 'Account locked',
            self::Malware => 'Malware',
            self::WebAttack => 'Web attack',
            self::PortScan => 'Port scan',
            self::FirewallBlock => 'Blocked connection',
            self::Availability => 'Service down',
            self::PolicyViolation => 'Policy violation',
            self::Other => 'Other',
        };
    }
}
