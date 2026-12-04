<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

/**
 * The admin's audit log (table admin_log): who changed theme code or confirmed their password, when, from where.
 * Shown in Admin → Tools. Entries are only ever added.
 */
final class AdminLog
{
    public const LABELS = [
        'file.save' => 'Saved a theme file', 'file.new' => 'Added a theme file', 'file.delete' => 'Deleted a theme file',
        'theme.submit' => 'Submitted a theme', 'theme.copy' => 'Copied a theme', 'theme.delete' => 'Deleted a theme',
        'theme.activate' => 'Activated a theme', 'confirm.ok' => 'Confirmed their password', 'confirm.failed' => 'Wrong password when confirming',
        'code.refused' => 'Code change refused',
        'plugin.install' => 'Installed a plugin', 'plugin.enable' => 'Switched a plugin on', 'plugin.disable' => 'Switched a plugin off',
        'plugin.delete' => 'Deleted a plugin', 'plugin.settings' => 'Changed a plugin\'s settings',
        'content.import' => 'Imported content', 'site.update' => 'Updated xepress',
        'site.create' => 'Made a sub-site', 'site.remove' => 'Removed a sub-site',
        'role.create' => 'Made a role', 'role.change' => 'Changed a role', 'role.remove' => 'Removed a role', 'role.restore' => 'Put a role back as it came',
        'report.close' => 'Dealt with reports',
        'analytics.setting' => 'Switched analytics on or off',
        'analytics.clear' => 'Cleared analytics',
    ];

    public function __construct(private readonly Database $db) {}

    public function Add(string $action, string $subject, string $detail, ?int $userId, string $ip): void
    {
        $this->db->Run('INSERT INTO admin_log (action, subject, detail, user_id, ip, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$action, mb_substr($subject, 0, 200), mb_substr($detail, 0, 2000), $userId, mb_substr($ip, 0, 45), Clock::Now()]);
    }

    /** @return array<int, array<string, mixed>> newest first */
    public function Recent(int $limit = 30, ?string $subjectPrefix = null): array
    {
        $where = $subjectPrefix === null ? '' : 'WHERE l.subject = ? OR l.subject LIKE ?';
        $params = $subjectPrefix === null ? [] : [$subjectPrefix, $subjectPrefix . '/%'];
        return $this->db->All("SELECT l.*, u.name AS user FROM admin_log l LEFT JOIN users u ON u.id = l.user_id $where ORDER BY l.id DESC LIMIT " . max(1, $limit), $params);
    }

    /** A short fingerprint of some file contents, for "before → after" in the log. */
    public static function Hash(?string $contents): string
    {
        return $contents === null ? 'none' : substr(hash('sha256', $contents), 0, 12);
    }
}
