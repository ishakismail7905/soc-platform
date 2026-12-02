<?php

namespace App\Enums;

/** The kind of asset an alert is about. FR-5 opens a case at once for malware on a server. */
enum AssetType: string
{
    case Server = 'server';
    case Workstation = 'workstation';
    case NetworkDevice = 'network_device';
    case WebApplication = 'web_application';
    case Cloud = 'cloud';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Server => 'Server',
            self::Workstation => 'Workstation',
            self::NetworkDevice => 'Network device',
            self::WebApplication => 'Web application',
            self::Cloud => 'Cloud',
            self::Other => 'Other',
        };
    }
}
