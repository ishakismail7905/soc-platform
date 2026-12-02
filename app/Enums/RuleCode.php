<?php

namespace App\Enums;

/**
 * Correlation rules R1 to R4 (FR-3, wireframe 08). AUTO marks an incident opened
 * straight away for a Critical alert or malware on a server (FR-5); it is not a row
 * in correlation_rules and has no threshold.
 */
enum RuleCode: string
{
    case R1 = 'R1';
    case R2 = 'R2';
    case R3 = 'R3';
    case R4 = 'R4';
    case Auto = 'AUTO';

    public function label(): string
    {
        return match ($this) {
            self::R1 => 'Same source IP',
            self::R2 => 'Brute force',
            self::R3 => 'Same asset, several tools',
            self::R4 => 'Same event on several hosts',
            self::Auto => 'Automatic case (Critical or malware on a server)',
        };
    }
}
