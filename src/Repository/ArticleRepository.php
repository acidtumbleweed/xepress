<?php

namespace Xepress\Repository;

use Xepress\Security\Visibility;
use Xepress\Content\Html;
use Xepress\Content\Slug;
use Xepress\Database\Clock;
use Xepress\Database\Database;

/**
 * Articles. Bodies are rich HTML from the editor, cleaned by Html::Clean() on every save, so what is stored is safe to
 * display as-is.
 */
final class ArticleRepository
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    /** A contributor's draft, sent for review: an editor publishes it or sends it back. */
    public const PENDING = 'pending';

    private const COLUMNS = 'a.id, a.slug, a.title, a.excerpt, a.body_html, a.words, a.status, a.published_at,
        a.created_at, a.updated_at, a.author_id, u.name AS author_name, u.slug AS author_slug, u.role AS author_role, u.status AS author_status, a.comments_closed,
        a.cover_id, m.path AS cover_path, m.alt AS cover_alt, m.width AS cover_width, m.height AS cover_height, m.variants AS cover_variants,
        a.category_id, c.slug AS category_slug, c.name AS category_name,
        a.visibility, c.visibility AS category_visibility, pc.visibility AS parent_visibility';

    private const FROM = 'articles a LEFT JOIN users u ON u.id = a.author_id LEFT JOIN media m ON m.id = a.cover_id
        LEFT JOIN categories c ON c.id = a.category_id LEFT JOIN categories pc ON pc.id = c.parent_id';
    /** Who's looking (Security\Visibility): the site's lists leave out what they may not see. Null = no filter. */
    private ?Visibility $viewer = null;
    /** Whether rows carry comment_count (the comments each shows; setting `comments` on). */
    private bool $comments = false;

    /** How a category's page orders its articles (CategoryRepository::SORTS). */
    private const ORDER = [
        'newest' => 'a.published_at DESC, a.id DESC',
        'oldest' => 'a.published_at ASC, a.id ASC',
        'title' => 'LOWER(a.title) ASC, a.id ASC',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Html $html = new Html()
    ) {}

    // region Reading

    /** From now on, published lists and neighbours only hold what $viewer may see. */
    public function For(Visibility $viewer): self
    {
        $this->viewer = $viewer;
        return $this;
    }

    /** From now on, rows carry `comment_count`: the comments each article shows (0 while comments are off). */
    public function CountComments(bool $on): self
    {
        $this->comments = $on;
        return $this;
    }

    /** COLUMNS plus the comment count. */
    private function Columns(): string
    {
        return self::COLUMNS . ', ' . ($this->comments
            ? "(SELECT COUNT(*) FROM comments k LEFT JOIN comments kp ON kp.id = k.parent_id WHERE k.article_id = a.id AND k.status = 'visible' AND (k.parent_id IS NULL OR kp.status = 'visible'))"
            : '0') . ' AS comment_count';
    }

    /** The level an article row (with COLUMNS) needs: its own, its category's, the parent category's, the site's. */
    public function Level(array $row): string
    {
        return Visibility::Clean($row['visibility'] ?? null) ?? Visibility::Clean($row['category_visibility'] ?? null)
            ?? Visibility::Clean($row['parent_visibility'] ?? null) ?? ($this->viewer ?? Visibility::Everything())->Site();
    }

    /** The WHERE part (and its parameters) that keeps only what the viewer may see; '' when there's nothing to hide. */
    private function Visible(): array
    {
        if ($this->viewer === null || $this->viewer->SeesAll())
            return ['', []];
        $levels = $this->viewer->Levels();
        return [' AND COALESCE(a.visibility, c.visibility, pc.visibility, ?) IN (' . implode(', ', array_fill(0, count($levels), '?')) . ')',
            [$this->viewer->Site(), ...$levels]];
    }

    /**
     * Published articles, newest first (or in $sort's order). Articles scheduled for the future are not live yet.
     *
     * @param int[]|null $categories only articles filed under these categories (null = every article)
     * @param int|null $author only this person's articles
     */
    public function Published(int $page, int $perPage, ?array $categories = null, string $sort = 'newest', ?int $author = null): array
    {
        [$where, $params] = $this->Live($categories, $author);
        return $this->db->All('SELECT ' . $this->Columns() . ' FROM ' . self::FROM . " WHERE $where ORDER BY " . (self::ORDER[$sort] ?? self::ORDER['newest']) . ' LIMIT ? OFFSET ?',
            [...$params, $perPage, max(0, $page - 1) * $perPage]);
    }

    /** @param int[]|null $categories */
    public function CountPublished(?array $categories = null, ?int $author = null): int
    {
        [$where, $params] = $this->Live($categories, $author);
        return (int)$this->db->Value('SELECT COUNT(*) FROM ' . self::FROM . " WHERE $where", $params);
    }

    /** @return array{0: string, 1: array} the WHERE for live articles, optionally in some categories */
    private function Live(?array $categories, ?int $author = null): array
    {
        $where = 'a.status = ? AND a.published_at <= ?';
        $params = [self::PUBLISHED, Clock::Now()];
        if ($author !== null)
        {
            $where .= ' AND a.author_id = ?';
            $params[] = $author;
        }
        if ($categories !== null)
        {
            $ids = array_values(array_unique(array_map('intval', $categories)));
            $where .= $ids === [] ? ' AND 1 = 0' : ' AND a.category_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')';
            $params = [...$params, ...$ids];
        }
        [$visible, $more] = $this->Visible();
        return [$where . $visible, [...$params, ...$more]];
    }

    public function FindPublished(string $slug): ?array
    {
        return $this->db->One('SELECT ' . $this->Columns() . ' FROM ' . self::FROM . '
            WHERE a.slug = ? AND a.status = ? AND a.published_at <= ?', [$slug, self::PUBLISHED, Clock::Now()]);
    }

    /** The published articles just newer and older than $article (in its category, when it has one). */
    public function Neighbours(array $article): array
    {
        $category = $article['category_id'] ?? null;
        [$visible, $more] = $this->Visible();
        $sql = 'SELECT a.slug, a.title FROM ' . self::FROM . ' WHERE a.status = ? AND a.published_at <= ?' . ($category === null ? '' : ' AND a.category_id = ?')
            . str_replace('%', '%%', $visible)
            . ' AND (a.published_at %s ? OR (a.published_at = ? AND a.id %s ?)) ORDER BY a.published_at %s, a.id %s LIMIT 1';
        $params = [self::PUBLISHED, Clock::Now(), ...($category === null ? [] : [(int)$category]), ...$more, $article['published_at'], $article['published_at'], $article['id']];
        return [
            'newer' => $this->db->One(sprintf($sql, '>', '>', 'ASC', 'ASC'), $params),
            'older' => $this->db->One(sprintf($sql, '<', '<', 'DESC', 'DESC'), $params),
        ];
    }

    /** Every article for the admin list, most recently edited first. */
    public function All(): array
    {
        return $this->db->All('SELECT ' . $this->Columns() . ' FROM ' . self::FROM . ' ORDER BY a.updated_at DESC, a.id DESC');
    }

    public function Find(int $id): ?array
    {
        return $this->db->One('SELECT ' . $this->Columns() . ' FROM ' . self::FROM . ' WHERE a.id = ?', [$id]);
    }

    /** @return array{total: int, published: int, drafts: int, scheduled: int, pending: int} everyone's, or one author's */
    public function Counts(?int $author = null): array
    {
        $now = Clock::Now();
        $mine = $author === null ? '' : ' AND author_id = ' . (int)$author;
        return [
            'total' => (int)$this->db->Value('SELECT COUNT(*) FROM articles WHERE 1 = 1' . $mine),
            'published' => (int)$this->db->Value('SELECT COUNT(*) FROM articles WHERE status = ? AND published_at <= ?' . $mine, [self::PUBLISHED, $now]),
            'scheduled' => (int)$this->db->Value('SELECT COUNT(*) FROM articles WHERE status = ? AND published_at > ?' . $mine, [self::PUBLISHED, $now]),
            'drafts' => (int)$this->db->Value('SELECT COUNT(*) FROM articles WHERE status = ?' . $mine, [self::DRAFT]),
            'pending' => (int)$this->db->Value('SELECT COUNT(*) FROM articles WHERE status = ?' . $mine, [self::PENDING]),
        ];
    }

    // endregion

    // region Writing

    /**
     * Creates ($id null) or updates an article.
     *
     * @param array{title: string, slug?: string, excerpt?: string, body: string, status: string, published_at?: ?string, cover_id?: ?int, category_id?: ?int} $input
     *        A missing category_id keeps the article's category; null files it under none.
     * @return int The article's id.
     */
    public function Save(?int $id, array $input, ?int $authorId): int
    {
        $now = Clock::Now();
        $existing = $id === null ? null : $this->Find($id);
        $status = in_array($input['status'], [self::PUBLISHED, self::PENDING], true) ? $input['status'] : self::DRAFT;

        // A published article keeps its date unless one is given; publishing for the first time stamps it now.
        $publishedAt = $input['published_at'] ?? null;
        if ($status === self::PUBLISHED)
            $publishedAt ??= $existing['published_at'] ?? $now;

        $slug = Slug::Unique(Slug::From(($input['slug'] ?? '') !== '' ? $input['slug'] : $input['title']),
            fn(string $slug) => (bool)$this->db->Value('SELECT 1 FROM articles WHERE slug = ? AND id <> ?', [$slug, $id ?? 0]));

        $body = $this->html->Clean($input['body']);
        $values = [
            'slug' => $slug,
            'title' => $input['title'],
            'excerpt' => ($input['excerpt'] ?? '') !== '' ? $input['excerpt'] : Html::Excerpt($body),
            'body_markdown' => '',
            'body_html' => $body,
            'words' => Html::Words($body),
            'status' => $status,
            'published_at' => $publishedAt,
            'cover_id' => $input['cover_id'] ?? null,
            'category_id' => array_key_exists('category_id', $input) ? $input['category_id'] : ($existing['category_id'] ?? null),
            'visibility' => array_key_exists('visibility', $input) ? Visibility::Clean($input['visibility']) : ($existing['visibility'] ?? null),
            'comments_closed' => array_key_exists('comments_closed', $input) ? ($input['comments_closed'] ? 1 : 0) : (int)($existing['comments_closed'] ?? 0),
            'updated_at' => $now,
        ];

        if ($existing === null)
        {
            return $this->db->Insert('INSERT INTO articles (slug, title, excerpt, body_markdown, body_html, words, status, published_at, cover_id, category_id, visibility, comments_closed, updated_at, created_at, author_id)
                VALUES (:slug, :title, :excerpt, :body_markdown, :body_html, :words, :status, :published_at, :cover_id, :category_id, :visibility, :comments_closed, :updated_at, :created_at, :author_id)',
                $values + ['created_at' => $now, 'author_id' => $authorId]);
        }

        $this->db->Run('UPDATE articles SET slug = :slug, title = :title, excerpt = :excerpt, body_markdown = :body_markdown,
            body_html = :body_html, words = :words, status = :status, published_at = :published_at, cover_id = :cover_id, category_id = :category_id, visibility = :visibility, comments_closed = :comments_closed, updated_at = :updated_at WHERE id = :id',
            $values + ['id' => $id]);
        return $id;
    }

    /** Only the status (e.g. a moderator unpublishing a reported article: back to a draft). */
    public function SetStatus(int $id, string $status): void
    {
        $this->db->Run('UPDATE articles SET status = ?, updated_at = ? WHERE id = ?', [$status, Clock::Now(), $id]);
    }

    public function Delete(int $id): bool
    {
        // Its comments too (MySQL doesn't keep SQLite's ON DELETE CASCADE from an added column).
        $this->db->Run('DELETE FROM comments WHERE article_id = ?', [$id]);
        return $this->db->Run('DELETE FROM articles WHERE id = ?', [$id]) > 0;
    }

    // endregion
}
