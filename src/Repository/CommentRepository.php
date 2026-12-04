<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

/**
 * Comments on articles, by people signed in. Bodies are plain text as typed (escaped whenever they're shown). One level
 * of replies: parent_id = the top comment a reply belongs to. Status: visible | pending (waiting for approval) |
 * hidden (taken down by a moderator).
 */
final class CommentRepository
{
    public const VISIBLE = 'visible';
    public const PENDING = 'pending';
    public const HIDDEN = 'hidden';
    public const STATUSES = [self::VISIBLE, self::PENDING, self::HIDDEN];

    /** Longest comment, in characters. */
    public const MAX = 5000;

    private const COLUMNS = 'c.id, c.article_id, c.user_id, c.parent_id, c.body, c.status, c.created_at, c.updated_at,
        u.name AS user_name, u.slug AS user_slug, u.role AS user_role, u.avatar_path AS user_avatar';

    public function __construct(private readonly Database $db) {}

    /**
     * An article's comments for its page, oldest first, each top comment followed by its replies: the visible ones,
     * plus $viewer's own that wait for approval (they see theirs, marked).
     */
    public function ForArticle(int $article, ?int $viewer = null): array
    {
        $rows = $this->db->All('SELECT ' . self::COLUMNS . ' FROM comments c JOIN users u ON u.id = c.user_id
            WHERE c.article_id = ? AND (c.status = ? OR (c.status = ? AND c.user_id = ?))
            ORDER BY c.created_at, c.id', [$article, self::VISIBLE, self::PENDING, $viewer ?? 0]);
        $top = [];
        $replies = [];
        foreach ($rows as $row)
            if ($row['parent_id'] === null)
                $top[(int)$row['id']] = $row + ['replies' => []];
            else
                $replies[] = $row;
        foreach ($replies as $reply)
            // A reply whose top comment isn't shown (hidden, or waiting) isn't either.
            if (isset($top[(int)$reply['parent_id']]))
                $top[(int)$reply['parent_id']]['replies'][] = $reply;
        return array_values($top);
    }

    /** How many comments an article shows. */
    public function CountVisible(int $article): int
    {
        return (int)$this->db->Value('SELECT COUNT(*) FROM comments c LEFT JOIN comments p ON p.id = c.parent_id
            WHERE c.article_id = ? AND c.status = ? AND (c.parent_id IS NULL OR p.status = ?)', [$article, self::VISIBLE, self::VISIBLE]);
    }

    /** One comment, with its writer and its article (title, slug, author). */
    public function Find(int $id): ?array
    {
        return $this->db->One('SELECT ' . self::COLUMNS . ', a.title AS article_title, a.slug AS article_slug, a.author_id AS article_author
            FROM comments c JOIN users u ON u.id = c.user_id JOIN articles a ON a.id = c.article_id WHERE c.id = ?', [$id]);
    }

    /** Whether $user has a comment anyone can see already (moderation "first": their first one waits). */
    public function HasVisible(int $user): bool
    {
        return $this->db->Value('SELECT 1 FROM comments WHERE user_id = ? AND status = ? LIMIT 1', [$user, self::VISIBLE]) !== null;
    }

    public function Add(int $article, int $user, string $body, ?int $parent, string $status): int
    {
        $now = Clock::Now();
        return $this->db->Insert('INSERT INTO comments (article_id, user_id, parent_id, body, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$article, $user, $parent, $body, in_array($status, self::STATUSES, true) ? $status : self::PENDING, $now, $now]);
    }

    public function SetStatus(int $id, string $status): void
    {
        if (in_array($status, self::STATUSES, true))
            $this->db->Run('UPDATE comments SET status = ?, updated_at = ? WHERE id = ?', [$status, Clock::Now(), $id]);
    }

    /** Deletes a comment and its replies (MySQL ignores the column's REFERENCES, so this doesn't rely on it). */
    public function Delete(int $id): void
    {
        $this->db->Run('DELETE FROM comments WHERE parent_id = ?', [$id]);
        $this->db->Run('DELETE FROM comments WHERE id = ?', [$id]);
    }

    // region Moderation (Admin → Comments)

    /**
     * Comments for the moderation list, newest first: with a status (or every one), on $author's articles only when
     * given (authors moderate their own articles'), matching $search in the text, writer or article.
     */
    public function Moderation(?string $status, ?int $author, string $search, int $page, int $perPage): array
    {
        [$where, $params] = $this->Filter($status, $author, $search);
        return $this->db->All('SELECT ' . self::COLUMNS . ', a.title AS article_title, a.slug AS article_slug, a.author_id AS article_author,
            p.body AS parent_body, pu.name AS parent_name
            FROM comments c JOIN users u ON u.id = c.user_id JOIN articles a ON a.id = c.article_id
            LEFT JOIN comments p ON p.id = c.parent_id LEFT JOIN users pu ON pu.id = p.user_id
            WHERE ' . $where . ' ORDER BY c.created_at DESC, c.id DESC LIMIT ? OFFSET ?', [...$params, $perPage, max(0, $page - 1) * $perPage]);
    }

    public function CountModeration(?string $status, ?int $author, string $search): int
    {
        [$where, $params] = $this->Filter($status, $author, $search);
        return (int)$this->db->Value('SELECT COUNT(*) FROM comments c JOIN users u ON u.id = c.user_id JOIN articles a ON a.id = c.article_id WHERE ' . $where, $params);
    }

    /** @return array{visible: int, pending: int, hidden: int} */
    public function Counts(?int $author = null): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $sql = 'SELECT c.status, COUNT(*) AS n FROM comments c JOIN articles a ON a.id = c.article_id'
            . ($author === null ? '' : ' WHERE a.author_id = ?') . ' GROUP BY c.status';
        foreach ($this->db->All($sql, $author === null ? [] : [$author]) as $row)
            if (isset($counts[$row['status']]))
                $counts[$row['status']] = (int)$row['n'];
        return $counts;
    }

    private function Filter(?string $status, ?int $author, string $search): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($status !== null)
        {
            $where[] = 'c.status = ?';
            $params[] = $status;
        }
        if ($author !== null)
        {
            $where[] = 'a.author_id = ?';
            $params[] = $author;
        }
        foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $word)
        {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)) . '%';
            $where[] = "(LOWER(c.body) LIKE ? ESCAPE '!' OR LOWER(u.name) LIKE ? ESCAPE '!' OR LOWER(a.title) LIKE ? ESCAPE '!')";
            array_push($params, $like, $like, $like);
        }
        return [implode(' AND ', $where), $params];
    }

    // endregion
}
