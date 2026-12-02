<?php

namespace Xepress\Database;

/**
 * Timestamps are stored as "YYYY-MM-DD HH:MM:SS" in UTC: sortable as text, portable across databases.
 */
final class Clock
{
    public static function Now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** Parses a datetime-local form value (in UTC) into a stored timestamp, or null if it isn't one. */
    public static function FromInput(string $value): ?string
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new \DateTimeZone('UTC'))
            ?: \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, new \DateTimeZone('UTC'));
        return $time === false ? null : $time->format('Y-m-d H:i:s');
    }

    /** A stored timestamp as a datetime-local form value. */
    public static function ToInput(?string $stored): string
    {
        return $stored === null ? '' : str_replace(' ', 'T', substr($stored, 0, 16));
    }

    /** A stored timestamp for people: "Dec 2, 2026". */
    public static function Human(?string $stored): string
    {
        return $stored === null ? '' : gmdate('M j, Y', strtotime($stored . ' UTC'));
    }
}
