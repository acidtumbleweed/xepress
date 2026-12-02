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
        'registration' => 'open',      // open: anyone can make an account (a member) at /join; closed: only admins add people
        'comments' => 'off',           // on | off: signed-in people comment on articles (each article can close its own)
        'comments_moderation' => 'first', // none: shown at once; first: a person's first comment waits; all: every one waits
        'contact_page' => '',          // a page id: the contact form is drawn after its text (ContactController)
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
