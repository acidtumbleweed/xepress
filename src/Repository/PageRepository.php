<?php

namespace Xepress\Repository;

use Xepress\Content\Html;
use Xepress\Content\Slug;
use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Security\Visibility;

/**
 * Pages: content at /<slug>, written like articles, or an article feed (an introduction, then the latest articles).
 */
final class PageRepository
{
    public const CONTENT = 'content';
    public const FEED = 'feed';
    public const KINDS = [self::CONTENT => 'Content', self::FEED => 'Article feed'];

    public const PUBLISHED = 'published';
    public const DRAFT = 'draft';

    /** Addresses that belong to xepress itself, so no page can take them. */
    public const RESERVED = ['admin', 'article', 'articles', 'category', 'categories', 'install', 'theme', 'themes', 'assets', 'uploads', 'plugins', 'index-php', 'index', 'build', 'storage', 'vendor', 'feed', 'rss', 'sitemap', 'robots-txt', 'favicon-ico', 'signin', 'signout', 'join', 'account', 'author', 'authors', 'p', 'forgot', 'reset', 'verify', 'report'];

    public function __construct(
        private readonly Database $db,
        private readonly Html $html = new Html(),
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function All(): array
    {
        return $this->db->All('SELECT * FROM pages ORDER BY title COLLATE NOCASE');
    }

    private ?Visibility $viewer = null;

    /** From now on, Published() only lists the pages $viewer may see (the public site). */
    public function For(Visibility $viewer): self
    {
        $this->viewer = $viewer;
        return $this;
    }

    /** @return array<int, array<string, mixed>> published pages (that the viewer may see), by title */
    public function Published(): array
    {
        $pages = $this->db->All("SELECT * FROM pages WHERE status = 'published' ORDER BY title COLLATE NOCASE");
        return $this->viewer === null ? $pages : array_values(array_filter($pages, fn(array $p) => $this->viewer->Sees($this->viewer->PageLevel($p))));
    }

    public function Find(int $id): ?array
    {
        return self::Decode($this->db->One('SELECT * FROM pages WHERE id = ?', [$id]));
    }

    public function FindPublished(string $slug): ?array
    {
        return self::Decode($this->db->One("SELECT * FROM pages WHERE slug = ? AND status = 'published'", [$slug]));
    }

    /** @return array{published: int, draft: int} */
    public function Counts(): array
    {
        $counts = ['published' => 0, 'draft' => 0];
        foreach ($this->db->All('SELECT status, COUNT(*) AS n FROM pages GROUP BY status') as $row)
            $counts[$row['status']] = (int)$row['n'];
        return $counts;
    }

    /**
     * Creates ($id null) or updates a page. The slug is made from the title when empty, never one of RESERVED, and
     * unique.
     *
     * @param array{title: string, slug?: string, kind: string, body: string, description?: string, status: string, options?: array} $input
     */
    /** Top-level addresses plugins answer at (Api::Address), set by App: pages can't take them either. */
    public static array $taken = [];

    public function Save(?int $id, array $input): int
    {
        $now = Clock::Now();
        $kind = isset(self::KINDS[$input['kind']]) ? $input['kind'] : self::CONTENT;
        $slug = Slug::From(($input['slug'] ?? '') !== '' ? $input['slug'] : $input['title']);
        if (in_array($slug, self::RESERVED, true) || in_array($slug, self::$taken, true))
            $slug .= '-page';
        $slug = Slug::Unique($slug, fn(string $s) => (bool)$this->db->Value('SELECT 1 FROM pages WHERE slug = ? AND id <> ?', [$s, $id ?? 0]));

        $values = [
            'slug' => $slug,
            'title' => mb_substr($input['title'], 0, 255),
            'kind' => $kind,
            'body_html' => $this->html->Clean($input['body']),
            'description' => mb_substr(trim($input['description'] ?? ''), 0, 300),
            'options' => json_encode(self::CleanOptions($kind, $input['options'] ?? []), JSON_UNESCAPED_SLASHES),
            'status' => $input['status'] === self::PUBLISHED ? self::PUBLISHED : self::DRAFT,
            'visibility' => array_key_exists('visibility', $input) ? Visibility::Clean($input['visibility']) : ($id === null ? null : ($this->Find($id)['visibility'] ?? null)),
            'updated_at' => $now,
        ];
        if ($id === null || $this->Find($id) === null)
            return $this->db->Insert('INSERT INTO pages (slug, title, kind, body_html, description, options, status, visibility, updated_at, created_at)
                VALUES (:slug, :title, :kind, :body_html, :description, :options, :status, :visibility, :updated_at, :created_at)', $values + ['created_at' => $now]);
        $this->db->Run('UPDATE pages SET slug = :slug, title = :title, kind = :kind, body_html = :body_html, description = :description,
            options = :options, status = :status, visibility = :visibility, updated_at = :updated_at WHERE id = :id', $values + ['id' => $id]);
        return $id;
    }

    public function Delete(int $id): bool
    {
        return $this->db->Run('DELETE FROM pages WHERE id = ?', [$id]) > 0;
    }

    /**
     * A kind's options, checked: a feed's per_page (1-50, 0 = the site's setting) and categories (ids; none = every
     * article). Pages saved before feeds took several categories have one "category": it's read as a list of one.
     */
    public static function CleanOptions(string $kind, array $options): array
    {
        if ($kind === self::FEED)
            return ['per_page' => max(0, min(50, (int)($options['per_page'] ?? 0))), 'categories' => self::FeedCategories($options)];
        return [];
    }

    /** @return int[] a feed's category ids, from its options (either shape) */
    public static function FeedCategories(array $options): array
    {
        $ids = is_array($options['categories'] ?? null) ? $options['categories'] : [$options['category'] ?? 0];
        return array_slice(array_values(array_unique(array_filter(array_map(fn($id) => is_numeric($id) ? (int)$id : 0, $ids), fn(int $id) => $id > 0))), 0, 50);
    }

    private static function Decode(?array $row): ?array
    {
        if ($row === null)
            return null;
        $options = json_decode((string)$row['options'], true);
        $row['options'] = self::CleanOptions($row['kind'], is_array($options) ? $options : []);
        return $row;
    }
}
