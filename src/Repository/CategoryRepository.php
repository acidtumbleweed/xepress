<?php

namespace Xepress\Repository;

use Xepress\Content\Slug;
use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Security\Visibility;

/**
 * Article categories: each article may be filed under one. Categories have one level of sub-categories; a category's
 * page (/category/<slug>) lists its own articles and its sub-categories' articles, in its own order.
 */
final class CategoryRepository
{
    public const SORTS = ['newest' => 'Newest first', 'oldest' => 'Oldest first (a guide, read in order)', 'title' => 'By title'];
    public const MAX = 200;

    private ?array $all = null;

    private ?array $visible = null;
    private ?Visibility $viewer = null;

    public function __construct(private readonly Database $db) {}

    /**
     * Every category, in order (position, then name), each with its article counts.
     *
     * @return array<int, array{id: int, parent_id: ?int, slug: string, name: string, description: string, sort: string, position: int, published: int, total: int}> by id
     */
    public function All(): array
    {
        if ($this->visible !== null)
            return $this->visible;
        $all = $this->Everything();
        if ($this->viewer === null || $this->viewer->SeesAll())
            return $this->visible = $all;
        // Only the categories the viewer may see, with counts of only the articles they may see.
        $levels = $this->viewer->Levels();
        $counts = [];
        foreach ($this->db->All('SELECT a.category_id, COUNT(*) AS published FROM articles a
            LEFT JOIN categories c ON c.id = a.category_id LEFT JOIN categories pc ON pc.id = c.parent_id
            WHERE a.category_id IS NOT NULL AND a.status = ? AND a.published_at <= ?
            AND COALESCE(a.visibility, c.visibility, pc.visibility, ?) IN (' . implode(', ', array_fill(0, count($levels), '?')) . ')
            GROUP BY a.category_id', [ArticleRepository::PUBLISHED, Clock::Now(), $this->viewer->Site(), ...$levels]) as $row)
            $counts[(int)$row['category_id']] = (int)$row['published'];
        $this->visible = [];
        foreach ($all as $id => $category)
            if ($this->viewer->Sees($this->viewer->CategoryLevel($category, $category['parent_id'] === null ? null : ($all[$category['parent_id']] ?? null))))
                $this->visible[$id] = ['published' => $counts[$id] ?? 0] + $category;
        return $this->visible;
    }

    /** From now on, lists and lookups only hold the categories $viewer may see (the public site). */
    public function For(Visibility $viewer): self
    {
        $this->viewer = $viewer;
        $this->visible = null;
        return $this;
    }

    /** Every category, whoever is looking (in order, with counts). @return array<int, array> by id */
    public function Everything(): array
    {
        if ($this->all === null)
        {
            $counts = [];
            foreach ($this->db->All('SELECT category_id, COUNT(*) AS total, SUM(CASE WHEN status = ? AND published_at <= ? THEN 1 ELSE 0 END) AS published
                FROM articles WHERE category_id IS NOT NULL GROUP BY category_id', [ArticleRepository::PUBLISHED, Clock::Now()]) as $row)
                $counts[(int)$row['category_id']] = ['total' => (int)$row['total'], 'published' => (int)$row['published']];
            $this->all = [];
            foreach ($this->db->All('SELECT * FROM categories ORDER BY position, LOWER(name)') as $row)
            {
                $id = (int)$row['id'];
                $this->all[$id] = [
                    'id' => $id, 'parent_id' => $row['parent_id'] === null ? null : (int)$row['parent_id'], 'slug' => $row['slug'],
                    'name' => $row['name'], 'description' => $row['description'], 'sort' => isset(self::SORTS[$row['sort']]) ? $row['sort'] : 'newest',
                    'position' => (int)$row['position'], 'published' => $counts[$id]['published'] ?? 0, 'total' => $counts[$id]['total'] ?? 0,
                    'visibility' => Visibility::Clean($row['visibility'] ?? null),
                ];
            }
        }
        return $this->all;
    }

    public function Forget(): void
    {
        $this->all = $this->visible = null;
    }

    public function Find(int $id): ?array
    {
        return $this->All()[$id] ?? null;
    }

    public function FindBySlug(string $slug): ?array
    {
        foreach ($this->All() as $category)
            if ($category['slug'] === $slug)
                return $category;
        return null;
    }

    /** @return array<int, array> the categories directly in $parent (null = the top level), in order */
    public function Children(?int $parent): array
    {
        return array_values(array_filter($this->All(), fn(array $c) => $c['parent_id'] === $parent));
    }

    /**
     * The top-level categories, each with `children` (its sub-categories).
     *
     * @return array<int, array>
     */
    public function Tree(): array
    {
        return array_map(fn(array $c) => $c + ['children' => $this->Children($c['id'])], $this->Children(null));
    }

    /** @return int[] the category and its sub-categories: the articles its page lists */
    public function Family(int $id): array
    {
        return [$id, ...array_column($this->Children($id), 'id')];
    }

    /** "xepress › Getting started" */
    public function Label(int $id): string
    {
        $category = $this->Find($id);
        if ($category === null)
            return '';
        $parent = $category['parent_id'] === null ? null : $this->Find($category['parent_id']);
        return $parent === null ? $category['name'] : "{$parent['name']} › {$category['name']}";
    }

    /**
     * For a select: every category in tree order with its label and depth.
     *
     * @return array<int, array{id: int, label: string, name: string, depth: int}>
     */
    public function Options(): array
    {
        $options = [];
        foreach ($this->Tree() as $top)
        {
            $options[] = ['id' => $top['id'], 'label' => $top['name'], 'name' => $top['name'], 'depth' => 0];
            foreach ($top['children'] as $child)
                $options[] = ['id' => $child['id'], 'label' => "{$top['name']} › {$child['name']}", 'name' => $child['name'], 'depth' => 1];
        }
        return $options;
    }

    /**
     * Creates ($id null) or updates a category.
     *
     * @param array{name: string, slug?: string, description?: string, parent_id?: ?int, sort?: string, position?: int} $input
     * @throws \InvalidArgumentException with a message for the owner
     */
    public function Save(?int $id, array $input): int
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$input['name'])), 0, 100);
        if ($name === '')
            throw new \InvalidArgumentException('Give the category a name.');
        $existing = $id === null ? null : $this->Find($id);
        if ($id !== null && $existing === null)
            throw new \InvalidArgumentException('That category doesn\'t exist anymore.');
        if ($existing === null && count($this->All()) >= self::MAX)
            throw new \InvalidArgumentException('There are already ' . self::MAX . ' categories.');

        $parent = $input['parent_id'] ?? null;
        if ($parent !== null)
        {
            $parentRow = $this->Find($parent);
            if ($parentRow === null || $parent === $id)
                throw new \InvalidArgumentException('Choose a category to put it in, or none.');
            if ($parentRow['parent_id'] !== null)
                throw new \InvalidArgumentException("“{$parentRow['name']}” is a sub-category itself: categories go one level deep.");
            if ($id !== null && $this->Children($id) !== [])
                throw new \InvalidArgumentException("“{$name}” has sub-categories of its own, so it can't go inside another one.");
        }

        $slug = Slug::Unique(Slug::From(($input['slug'] ?? '') !== '' ? $input['slug'] : $name),
            fn(string $s) => (bool)$this->db->Value('SELECT 1 FROM categories WHERE slug = ? AND id <> ?', [$s, $id ?? 0]));
        $values = [
            'parent_id' => $parent,
            'slug' => $slug,
            'name' => $name,
            'description' => mb_substr(trim((string)($input['description'] ?? '')), 0, 1000),
            'sort' => isset(self::SORTS[$input['sort'] ?? '']) ? $input['sort'] : 'newest',
            'position' => max(-9999, min(9999, (int)($input['position'] ?? 0))),
            'visibility' => array_key_exists('visibility', $input) ? Visibility::Clean($input['visibility']) : ($existing['visibility'] ?? null),
            'updated_at' => Clock::Now(),
        ];
        $this->all = $this->visible = null;
        if ($existing === null)
            return $this->db->Insert('INSERT INTO categories (parent_id, slug, name, description, sort, position, visibility, updated_at, created_at)
                VALUES (:parent_id, :slug, :name, :description, :sort, :position, :visibility, :updated_at, :created_at)', $values + ['created_at' => Clock::Now()]);
        $this->db->Run('UPDATE categories SET parent_id = :parent_id, slug = :slug, name = :name, description = :description, sort = :sort,
            position = :position, visibility = :visibility, updated_at = :updated_at WHERE id = :id', $values + ['id' => $id]);
        return $id;
    }

    /**
     * Deletes a category. Its articles move to the category it was in (or none); its sub-categories move up a level.
     */
    /** The level a category needs (its own, its parent's, else the site's, from $viewer). */
    public function Level(array $category, Visibility $viewer): string
    {
        $parent = $category['parent_id'] === null ? null : ($this->Everything()[(int)$category['parent_id']] ?? null);
        return $viewer->CategoryLevel($category, $parent);
    }

    /** True when $viewer may see the category (and so its page and its place in lists and menus). */
    public function Sees(array $category, Visibility $viewer): bool
    {
        return $viewer->Sees($this->Level($category, $viewer));
    }

    public function Delete(int $id): bool
    {
        $category = $this->Find($id);
        if ($category === null)
            return false;
        $this->db->Transaction(function () use ($id, $category) {
            $this->db->Run('UPDATE articles SET category_id = ? WHERE category_id = ?', [$category['parent_id'], $id]);
            $this->db->Run('UPDATE categories SET parent_id = NULL WHERE parent_id = ?', [$id]);
            $this->db->Run('DELETE FROM categories WHERE id = ?', [$id]);
        });
        $this->all = $this->visible = null;
        return true;
    }
}
