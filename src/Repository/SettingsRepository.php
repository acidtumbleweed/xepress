<?php

namespace Xepress\Repository;

use Xepress\Database\Database;

/**
 * Site settings (title, tagline, ...) as name/value pairs, with defaults.
 */
final class SettingsRepository
{
    public const DEFAULTS = [
        'title' => 'My xepress site',
        'tagline' => 'Thoughts, notes and stories.',
        'per_page' => '6',
    ];

    private ?array $cache = null;

    public function __construct(private readonly Database $db) {}

    /** @return array<string, string> */
    public function All(): array
    {
        if ($this->cache === null)
        {
            $this->cache = self::DEFAULTS;
            foreach ($this->db->All('SELECT name, value FROM settings') as $row)
                $this->cache[$row['name']] = $row['value'];
        }
        return $this->cache;
    }

    public function Get(string $name): string
    {
        return $this->All()[$name] ?? '';
    }

    /** @param array<string, string> $values */
    public function Save(array $values): void
    {
        foreach ($values as $name => $value)
        {
            if ($this->db->Run('UPDATE settings SET value = ? WHERE name = ?', [$value, $name]) === 0)
                $this->db->Run('INSERT INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
        }
        $this->cache = null;
    }
}
