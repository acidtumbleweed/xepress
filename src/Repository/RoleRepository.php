<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Security\Roles;

/**
 * The owner's changes to the roles (table `roles`; Security\Roles holds the defaults and answers who may do what).
 * Load() hands them to Roles once a request.
 */
final class RoleRepository
{
    public function __construct(private readonly Database $db) {}

    /** Gives Roles this site's roles. A site whose database predates the table keeps the defaults. */
    public function Load(): void
    {
        try
        {
            Roles::Define($this->db->All('SELECT slug, name, summary, role_rank, grants, removed FROM roles'));
        }
        catch (\Throwable)
        {
            Roles::Define([]);
        }
    }

    /** Saves a role (a built-in one's changes, or one of the owner's own) and reloads the roles. */
    public function Save(string $slug, string $name, string $summary, int $rank, array $grants): void
    {
        $now = Clock::Now();
        $json = json_encode(Roles::CleanGrants($grants), JSON_UNESCAPED_SLASHES);
        $values = [$name, $summary, max(1, min(99, $rank)), $json, $now, $slug];
        if ($this->db->Value('SELECT 1 FROM roles WHERE slug = ?', [$slug]) !== null)
            $this->db->Run('UPDATE roles SET name = ?, summary = ?, role_rank = ?, grants = ?, removed = 0, updated_at = ? WHERE slug = ?', $values);
        else
            $this->db->Run('INSERT INTO roles (name, summary, role_rank, grants, updated_at, slug, removed, created_at) VALUES (?, ?, ?, ?, ?, ?, 0, ?)', [...$values, $now]);
        $this->Load();
    }

    /**
     * Removes a role: its people move to $moveTo first. A built-in role stays marked removed (so it doesn't come
     * back); the owner's own role is deleted. The owner, admin and member roles can't be removed.
     */
    public function Remove(string $slug, string $moveTo): int
    {
        if (in_array($slug, Roles::CORE, true) || !Roles::Valid($moveTo) || $moveTo === $slug || $moveTo === Roles::OWNER)
            return 0;
        $moved = $this->db->Run('UPDATE users SET role = ? WHERE role = ?', [$moveTo, $slug]);
        if (isset(Roles::DEFAULTS[$slug]))
        {
            $now = Clock::Now();
            $this->db->Run('DELETE FROM roles WHERE slug = ?', [$slug]);
            $this->db->Run('INSERT INTO roles (slug, name, summary, role_rank, grants, removed, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
                [$slug, Roles::DEFAULTS[$slug]['name'], '', Roles::DEFAULTS[$slug]['rank'], '{}', $now, $now]);
        }
        else
            $this->db->Run('DELETE FROM roles WHERE slug = ?', [$slug]);
        $this->Load();
        return is_int($moved) ? $moved : 0;
    }

    /** A built-in role back as it came (also brings back a removed one). */
    public function Restore(string $slug): void
    {
        if (!isset(Roles::DEFAULTS[$slug]))
            return;
        $this->db->Run('DELETE FROM roles WHERE slug = ?', [$slug]);
        $this->Load();
    }

    /** Built-in roles the owner removed: slug => name. */
    public function Removed(): array
    {
        $out = [];
        try
        {
            foreach ($this->db->All('SELECT slug FROM roles WHERE removed = 1') as $row)
                if (isset(Roles::DEFAULTS[$row['slug']]))
                    $out[$row['slug']] = Roles::DEFAULTS[$row['slug']]['name'];
        }
        catch (\Throwable) {}
        return $out;
    }

    /** How many people have each role: slug => count. */
    public function People(): array
    {
        $out = [];
        foreach ($this->db->All('SELECT role, COUNT(*) AS n FROM users GROUP BY role') as $row)
            $out[$row['role']] = (int)$row['n'];
        return $out;
    }
}
