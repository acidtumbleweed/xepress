<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Theme\Theme;
use Xepress\Theme\ThemeException;
use Xepress\Theme\Themes;

/**
 * The plugin directory: one row per package the site knows about (themes for now). The files on disk are the truth
 * for what's installed; Sync() keeps the rows in step with them.
 */
final class PluginRepository
{
    public const THEME = 'theme';

    public function __construct(private readonly Database $db) {}

    /** @return array<int, array<string, mixed>> newest first, installed before removed */
    public function All(string $kind = self::THEME): array
    {
        return $this->db->All(
            "SELECT p.*, u.name AS submitter FROM plugins p LEFT JOIN users u ON u.id = p.submitted_by
             WHERE p.kind = ? ORDER BY p.status = 'installed' DESC, p.updated_at DESC, p.id DESC", [$kind]);
    }

    public function Find(string $kind, string $slug): ?array
    {
        return $this->db->One('SELECT * FROM plugins WHERE kind = ? AND slug = ?', [$kind, $slug]);
    }

    /** Records a theme as installed (a new row, or the existing one updated). */
    public function Record(Theme $theme, string $source, ?int $userId = null, string $checksum = '', int $size = 0, string $notes = ''): void
    {
        $now = Clock::Now();
        $values = [$theme->name, $theme->version, $theme->author, $theme->homepage, $theme->description, $source, $checksum, $size, mb_substr($notes, 0, 2000), $userId];
        $existing = $this->Find(self::THEME, $theme->slug);
        if ($existing === null)
            $this->db->Run(
                "INSERT INTO plugins (name, version, author, homepage, description, source, checksum, size, notes, submitted_by, kind, slug, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'installed', ?, ?)",
                [...$values, self::THEME, $theme->slug, $now, $now]);
        else
            $this->db->Run(
                "UPDATE plugins SET name = ?, version = ?, author = ?, homepage = ?, description = ?, source = ?, checksum = ?, size = ?,
                 notes = ?, submitted_by = COALESCE(?, submitted_by), status = 'installed', updated_at = ? WHERE id = ?",
                [...$values, $now, $existing['id']]);
    }

    public const PLUGIN = 'plugin';

    /** Records a plugin as installed (a new row, or the existing one updated). */
    public function RecordPlugin(\Xepress\Plugin\PluginInfo $plugin, string $source, ?int $userId = null, string $checksum = '', int $size = 0, string $notes = ''): void
    {
        $now = Clock::Now();
        $existing = $this->Find(self::PLUGIN, $plugin->slug);
        $values = [$plugin->name, $plugin->version, $plugin->author, $plugin->homepage, $plugin->description, $source, $checksum, $size, mb_substr($notes, 0, 2000), $userId];
        if ($existing === null)
            $this->db->Run("INSERT INTO plugins (name, version, author, homepage, description, source, checksum, size, notes, submitted_by, kind, slug, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'installed', ?, ?)", [...$values, self::PLUGIN, $plugin->slug, $now, $now]);
        else
            $this->db->Run("UPDATE plugins SET name = ?, version = ?, author = ?, homepage = ?, description = ?, source = ?, checksum = ?, size = ?,
                notes = ?, submitted_by = COALESCE(?, submitted_by), status = 'installed', updated_at = ? WHERE id = ?", [...$values, $now, $existing['id']]);
    }

    /** Keeps the plugin rows in step with the plugin folders. */
    public function SyncPlugins(\Xepress\Plugin\Plugins $plugins): void
    {
        $onDisk = [];
        foreach ($plugins->All() as $slug => $plugin)
        {
            if (!$plugin instanceof \Xepress\Plugin\PluginInfo)
                continue;
            $onDisk[$slug] = true;
            $row = $this->Find(self::PLUGIN, $slug);
            if ($row === null || $row['status'] !== 'installed' || $row['version'] !== $plugin->version)
                $this->RecordPlugin($plugin, $row['source'] ?? ($plugin->bundled ? 'bundled' : 'upload'), null, $row['checksum'] ?? '', (int)($row['size'] ?? 0), $row['notes'] ?? '');
        }
        foreach ($this->db->All("SELECT slug FROM plugins WHERE kind = ? AND status = 'installed'", [self::PLUGIN]) as $row)
            if (!isset($onDisk[$row['slug']]))
                $this->MarkRemoved(self::PLUGIN, $row['slug']);
    }

    public function MarkRemoved(string $kind, string $slug): void
    {
        $this->db->Run("UPDATE plugins SET status = 'removed', updated_at = ? WHERE kind = ? AND slug = ?", [Clock::Now(), $kind, $slug]);
    }

    /**
     * Adds a row for every theme on disk that has none (bundled ones, and copies made before the directory existed),
     * refreshes their name/version, and marks rows whose files are gone as removed.
     */
    public function Sync(Themes $themes): void
    {
        $onDisk = [];
        foreach ($themes->All() as $slug => $theme)
        {
            if ($theme instanceof ThemeException)
                continue;
            $onDisk[$slug] = true;
            $row = $this->Find(self::THEME, $slug);
            if ($row === null || $row['status'] !== 'installed' || $row['version'] !== $theme->version || $row['name'] !== $theme->name)
                $this->Record($theme, $row['source'] ?? ($theme->bundled ? 'bundled' : 'copy'), null, $row['checksum'] ?? '', (int)($row['size'] ?? 0), $row['notes'] ?? '');
        }
        foreach ($this->db->All("SELECT slug FROM plugins WHERE kind = ? AND status = 'installed'", [self::THEME]) as $row)
            if (!isset($onDisk[$row['slug']]))
                $this->MarkRemoved(self::THEME, $row['slug']);
    }
}
