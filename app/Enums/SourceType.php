<?php

namespace App\Enums;

/**
 * Kinds of alert source, from report Table 3.6 (answers 3 and 8) and wireframe 09.
 */
enum SourceType: string
{
    case ServerAuth = 'server_auth';
    case WebApp = 'web_app';
    case FirewallWaf = 'firewall_waf';
    case Edr = 'edr';
    case Ids = 'ids';
    case Uptime = 'uptime';
    case Cloud = 'cloud';
    case Email = 'email';
    case SocPlatform = 'soc_platform'; // the platform's own security events; internal only

    public function label(): string
    {
        return match ($this) {
            self::ServerAuth => 'Server auth',
            self::WebApp => 'Web application',
            self::FirewallWaf => 'Firewall / WAF',
            self::Edr => 'Endpoint detection',
            self::Ids => 'IDS',
            self::Uptime => 'Uptime',
            self::Cloud => 'Cloud',
            self::Email => 'Email',
            self::SocPlatform => 'SOC platform',
        };
    }

    /** Types an admin may register. The internal type is created by a migration only. @return list<self> */
    public static function registrable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $t) => $t !== self::SocPlatform));
    }
}
