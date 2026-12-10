<?php

namespace App\Enums;

/**
 * The kind of NoQ deployment. All behaviour that differs between
 * environments is decided here, never by comparing host names.
 */
enum Instance: string
{
    case Local = 'local';
    case Staging = 'staging';
    case Demo = 'demo';
    case Production = 'production';

    /**
     * Unknown configuration falls back to Production, which unlocks nothing:
     * no demo accounts, no reset, no sample data.
     */
    public static function current(): self
    {
        return self::configured() ?? self::Production;
    }

    public static function configured(): ?self
    {
        $value = config('noq.instance');

        return is_string($value) ? self::tryFrom($value) : null;
    }

    public static function allowsIndexing(): bool
    {
        // Needs the explicit value: a forgotten setting must not expose staging to search engines.
        return self::configured() === self::Production;
    }

    public static function allowsSampleData(): bool
    {
        return in_array(self::configured(), [self::Local, self::Staging], true);
    }

    /**
     * A deployment reachable from the internet, where debug output is never acceptable.
     */
    public static function isPublicDeployment(): bool
    {
        return in_array(self::configured(), [self::Staging, self::Demo, self::Production], true);
    }
}
