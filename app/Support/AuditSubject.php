<?php

namespace App\Support;

use App\Models\Alert;
use App\Models\Incident;
use App\Models\IncidentCase;
use Illuminate\Support\Str;

/** The record an activity log row is about, named the way the screens name it (the CSV keeps the raw type and id). */
final class AuditSubject
{
    public static function label(?string $type, int|string|null $id): string
    {
        return match ($type) {
            null => '—',
            (new IncidentCase)->getMorphClass() => "CASE-{$id}",
            (new Incident)->getMorphClass() => "INC-{$id}",
            (new Alert)->getMorphClass() => "ALR-{$id}",
            default => Str::ucfirst(Str::snake(class_basename($type), ' '))." {$id}",
        };
    }
}
