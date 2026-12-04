<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

/**
 * Reports people send about comments, people, articles, pages and plugins' things (table `reports`). Moderators see
 * them grouped by the thing reported, and close every open report of one thing together.
 */
final class ReportRepository
{
    public const OPEN = 'open';
    public const RESOLVED = 'resolved';
    public const DISMISSED = 'dismissed';

    /** Why someone reports something: key => label. */
    public const REASONS = [
        'spam' => 'Spam or advertising',
        'abuse' => 'Harassment or bullying',
        'hate' => 'Hate or discrimination',
        'sexual' => 'Sexual or violent content',
        'illegal' => 'Something illegal',
        'false' => 'False or misleading',
        'other' => 'Something else',
    ];

    public const NOTE_MAX = 1000;
    public const PER_PAGE = 30;

    public function __construct(private readonly Database $db) {}

    /**
     * A report from $reporter about one thing. Someone who already has an open report about it changes theirs instead
     * (one each). Returns the report's id and whether it's new.
     *
     * @param array{kind: string, id: string, title: string, url: string, owner: ?int} $target
     * @return array{0: int, 1: bool}
     */
    public function Add(array $target, int $reporter, string $reason, string $note): array
    {
        $note = $note === '' ? null : $note;
        $mine = $this->db->Value('SELECT id FROM reports WHERE kind = ? AND target = ? AND reporter_id = ? AND status = ?',
            [$target['kind'], $target['id'], $reporter, self::OPEN]);
        if ($mine !== null)
        {
            $this->db->Run('UPDATE reports SET reason = ?, note = ?, title = ?, url = ? WHERE id = ?',
                [$reason, $note, mb_substr($target['title'], 0, 255), mb_substr($target['url'], 0, 500), (int)$mine]);
            return [(int)$mine, false];
        }
        $id = $this->db->Insert('INSERT INTO reports (kind, target, title, url, owner_id, reporter_id, reason, note, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$target['kind'], $target['id'], mb_substr($target['title'], 0, 255), mb_substr($target['url'], 0, 500), $target['owner'], $reporter, $reason, $note, self::OPEN, Clock::Now()]);
        return [$id, true];
    }

    /** How many things have open reports (for the admin menu). */
    public function OpenCount(): int
    {
        return (int)$this->db->Value('SELECT COUNT(*) FROM (SELECT kind, target FROM reports WHERE status = ? GROUP BY kind, target) t', [self::OPEN]);
    }

    /**
     * The things with open reports, the most recently reported first, each with its reports (oldest first).
     *
     * @return array<int, array{kind: string, target: string, title: string, url: string, owner_id: ?int, owner_name: ?string, count: int, last: string, reports: array}>
     */
    public function OpenGroups(int $page = 1): array
    {
        $groups = $this->db->All('SELECT kind, target, COUNT(*) AS n, MAX(created_at) AS last FROM reports WHERE status = ?
            GROUP BY kind, target ORDER BY MAX(created_at) DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::PER_PAGE, [self::OPEN]);
        $out = [];
        foreach ($groups as $g)
        {
            $reports = $this->db->All('SELECT r.id, r.reason, r.note, r.created_at, r.title, r.url, r.owner_id, r.reporter_id, u.name AS reporter_name, o.name AS owner_name
                FROM reports r LEFT JOIN users u ON u.id = r.reporter_id LEFT JOIN users o ON o.id = r.owner_id
                WHERE r.kind = ? AND r.target = ? AND r.status = ? ORDER BY r.created_at, r.id', [$g['kind'], $g['target'], self::OPEN]);
            $latest = end($reports);
            $out[] = [
                'kind' => $g['kind'], 'target' => (string)$g['target'], 'title' => (string)$latest['title'], 'url' => (string)$latest['url'],
                'owner_id' => $latest['owner_id'] === null ? null : (int)$latest['owner_id'], 'owner_name' => $latest['owner_name'],
                'count' => (int)$g['n'], 'last' => (string)$g['last'], 'reports' => $reports,
            ];
        }
        return $out;
    }

    /** Closed reports, the most recently closed first. */
    public function Closed(int $page = 1): array
    {
        return $this->db->All('SELECT r.*, u.name AS reporter_name, c.name AS closer_name FROM reports r
            LEFT JOIN users u ON u.id = r.reporter_id LEFT JOIN users c ON c.id = r.closed_by
            WHERE r.status <> ? ORDER BY r.closed_at DESC, r.id DESC LIMIT ' . self::PER_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::PER_PAGE, [self::OPEN]);
    }

    /** How many open reports one thing has. */
    public function OpenFor(string $kind, string $target): int
    {
        return (int)$this->db->Value('SELECT COUNT(*) FROM reports WHERE kind = ? AND target = ? AND status = ?', [$kind, $target, self::OPEN]);
    }

    /** Closes every open report about one thing. Returns how many. */
    public function Close(string $kind, string $target, string $status, int $by, string $outcome): int
    {
        return $this->db->Run('UPDATE reports SET status = ?, closed_by = ?, closed_at = ?, outcome = ? WHERE kind = ? AND target = ? AND status = ?',
            [$status, $by, Clock::Now(), mb_substr($outcome, 0, 255), $kind, $target, self::OPEN]);
    }
}
