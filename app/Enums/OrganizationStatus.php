<?php

namespace App\Enums;

enum OrganizationStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktivní',
            self::Suspended => 'Pozastavená',
            self::Archived => 'Archivovaná',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Active => 'text-bg-success',
            self::Suspended => 'text-bg-warning',
            self::Archived => 'text-bg-secondary',
        };
    }
}
