<?php

namespace Xepress\Content;

use Xepress\Config;
use Xepress\Database\Database;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\MediaFolderRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Theme\SiteTheme;
use Xepress\Theme\Themes;

/**
 * The site's content as a content file (docs/CONTENT.md), the same format ContentImport reads: site settings, the
 * active theme's settings/layout/CSS, media folders and files, categories, pages, articles and the menu. Links in bodies
 * to the site's own uploads, articles, pages and categories become media:, article:, page: and category: references,
 * so the file can be imported
 * anywhere. Users, passwords, plugins and theme code are never in it.
 */
final class ContentExport
{
    public function __construct(private readonly Database $db, private readonly Config $config) {}

    /**
     * @return array{data: array, files: array<string, string>} content.json's data, and the media files
     *         (path in the package => file on disk)
     */
    public function Build(): array
    {
        $settings = new SettingsRepository($this->db);
        $articles = new ArticleRepository($this->db);
        $pages = new PageRepository($this->db);
        $media = new MediaRepository($this->db);
        $folders = new MediaFolderRepository($this->db);
        $categories = new CategoryRepository($this->db);
        $menu = new Menu($settings, $pages, $categories);
        $siteTheme = new SiteTheme(new Themes($this->config), $settings, $media, $articles, $menu);

        $data = ['format' => ContentPackage::FORMAT, 'version' => ContentPackage::VERSION, 'title' => $settings->Get('title'), 'summary' => 'Exported ' . gmdate('Y-m-d H:i') . ' UTC'];

        $pageRows = $this->db->All('SELECT * FROM pages ORDER BY id');
        $pageSlugs = array_column($pageRows, 'slug', 'id');
        $front = (int)$settings->Get('front_page');
        $data['site'] = ['title' => $settings->Get('title'), 'tagline' => $settings->Get('tagline'), 'per_page' => (int)$settings->Get('per_page')]
            + (($v = \Xepress\Security\Visibility::Clean($settings->Get('visibility'))) !== null && $v !== 'public' ? ['visibility' => $v] : [])
            + ($settings->Get('comments') === 'on' ? ['comments' => 'on', 'comments_moderation' => (string)($settings->Get('comments_moderation') ?: 'first')] : [])
            + (isset($pageSlugs[$front]) ? ['front_page' => $pageSlugs[$front]] : [])
            + (isset($pageSlugs[(int)$settings->Get('contact_page')]) ? ['contact_page' => $pageSlugs[(int)$settings->Get('contact_page')]] : []);

        // Media: one key per file, from its name.
        $data['folders'] = array_map(fn(array $f) => str_replace(' / ', '/', $f['path']), $folders->Tree());
        $keys = [];
        $files = [];
        $data['media'] = [];
        foreach ($this->db->All('SELECT * FROM media WHERE deleted_at IS NULL ORDER BY id') as $row)
        {
            $file = $this->config->Uploads() . '/' . $row['path'];
            if (!is_file($file))
                continue;
            $key = Slug::Unique(Slug::From(pathinfo($row['original_name'], PATHINFO_FILENAME)), fn($k) => isset($files["media/$k." . pathinfo($row['path'], PATHINFO_EXTENSION)]) || in_array($k, $keys, true));
            $keys[$row['path']] = $key;
            $inPackage = "media/$key." . pathinfo($row['path'], PATHINFO_EXTENSION);
            $files[$inPackage] = $file;
            $entry = ['key' => $key, 'file' => $inPackage, 'name' => $row['original_name'], 'alt' => $row['alt']];
            if ($row['folder_id'] !== null)
                $entry['folder'] = implode('/', array_column($folders->Path((int)$row['folder_id']), 'name'));
            $data['media'][] = $entry;
        }

        // The active theme: images in its settings and layout are media ids here, media:<key> in the file.
        $idKeys = [];
        foreach ($this->db->All('SELECT id, path FROM media') as $row)
            if (isset($keys[$row['path']]))
                $idKeys[(int)$row['id']] = 'media:' . $keys[$row['path']];
        $theme = $siteTheme->Active();
        $data['theme'] = ['active' => $theme->slug, 'settings' => (object)ContentImport::MapImages($theme->settings, $siteTheme->Values($theme), fn($id) => $idKeys[$id] ?? 0)];
        if ($siteTheme->HasCustomLayout($theme))
            $data['theme']['layout'] = (object)ContentImport::MapLayoutImages($siteTheme->Layout($theme), fn($id) => $idKeys[$id] ?? 0);
        if ($siteTheme->Css($theme) !== '')
            $data['theme']['css'] = $siteTheme->Css($theme);

        // Categories, top-level ones first (a sub-category names its parent).
        $categorySlugs = array_column($categories->All(), 'slug', 'id');
        $data['categories'] = [];
        foreach ($categories->Tree() as $top)
            foreach ([$top, ...$top['children']] as $category)
                $data['categories'][] = array_filter([
                    'slug' => $category['slug'], 'name' => $category['name'], 'description' => $category['description'],
                    'parent' => $category['parent_id'] === null ? null : $categorySlugs[$category['parent_id']],
                    'sort' => $category['sort'] === 'newest' ? null : $category['sort'], 'position' => $category['position'] ?: null,
                    'visibility' => $category['visibility'] ?? null,
                ], fn($v) => $v !== null && $v !== '');
        if ($data['categories'] === [])
            unset($data['categories']);

        $articleRows = $this->db->All('SELECT a.*, m.path AS cover_path FROM articles a LEFT JOIN media m ON m.id = a.cover_id ORDER BY a.published_at IS NULL, a.published_at, a.id');
        $articleSlugs = array_column($articleRows, 'slug');
        $references = fn(string $html) => $this->References($html, $keys, $articleSlugs, array_values($pageSlugs), $pageSlugs[$front] ?? null, array_values($categorySlugs));

        $data['pages'] = [];
        foreach ($pageRows as $row)
        {
            $options = json_decode((string)$row['options'], true);
            $data['pages'][] = array_filter([
                'slug' => $row['slug'], 'title' => $row['title'], 'kind' => $row['kind'], 'status' => $row['status'],
                'description' => $row['description'], 'per_page' => $row['kind'] === PageRepository::FEED ? (int)($options['per_page'] ?? 0) : null,
                ...self::FeedCategories($row['kind'] === PageRepository::FEED ? $options : null, $categorySlugs),
                'visibility' => $row['visibility'] ?? null,
                'html' => $references((string)$row['body_html']),
            ], fn($v) => $v !== null && $v !== '');
        }
        $data['articles'] = [];
        foreach ($articleRows as $row)
        {
            $data['articles'][] = array_filter([
                'slug' => $row['slug'], 'title' => $row['title'], 'status' => $row['status'], 'published_at' => $row['published_at'],
                'excerpt' => $row['excerpt'] === Html::Excerpt((string)$row['body_html']) ? null : $row['excerpt'],
                'cover' => $row['cover_path'] !== null && isset($keys[$row['cover_path']]) ? $keys[$row['cover_path']] : null,
                'category' => $row['category_id'] === null ? null : ($categorySlugs[(int)$row['category_id']] ?? null),
                'visibility' => $row['visibility'] ?? null,
                'comments' => (int)($row['comments_closed'] ?? 0) ? 'closed' : null,
                'html' => $references((string)$row['body_html']),
            ], fn($v) => $v !== null && $v !== '');
        }

        $data['menu'] = [];
        foreach ($menu->Items() as $item)
        {
            $entry = $this->MenuItem($item, $pageSlugs, $categorySlugs);
            if ($entry !== null)
            {
                foreach ($item['children'] as $child)
                    if (($sub = $this->MenuItem($child, $pageSlugs, $categorySlugs)) !== null)
                        $entry['children'][] = $sub;
                $data['menu'][] = $entry;
            }
        }
        return ['data' => $data, 'files' => $files];
    }

    /** The content as one .json file (media inside as base64). */
    public function Json(): string
    {
        $built = $this->Build();
        $data = $built['data'];
        $byFile = array_flip(array_map(fn($p) => $p, array_keys($built['files'])));
        foreach ($data['media'] as &$entry)
        {
            if (isset($byFile[$entry['file']]))
                $entry['data'] = base64_encode((string)file_get_contents($built['files'][$entry['file']]));
            unset($entry['file']);
        }
        unset($entry);
        return self::Encode($data);
    }

    /** Writes the content as a .zip (content.json + media/) to $target. */
    public function Zip(string $target): void
    {
        if (!class_exists(\ZipArchive::class))
            throw new ContentException('Exporting a .zip needs PHP\'s zip extension (php-zip). Export to .json instead.');
        $built = $this->Build();
        $zip = new \ZipArchive();
        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true)
            throw new ContentException("Can't write $target.");
        $zip->addFromString('content.json', self::Encode($built['data']));
        foreach ($built['files'] as $inPackage => $file)
            $zip->addFile($file, $inPackage);
        $zip->close();
    }

    public static function Encode(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private function MenuItem(array $item, array $pageSlugs, array $categorySlugs): ?array
    {
        $entry = match ($item['kind']) {
            'home' => ['home' => true],
            'page' => isset($pageSlugs[$item['page']]) ? ['page' => $pageSlugs[$item['page']]] : null,
            'category' => isset($categorySlugs[$item['category']]) ? ['category' => $categorySlugs[$item['category']]] : null,
            default => ['url' => $item['url']],
        };
        if ($entry === null)
            return null;
        return ($item['label'] !== '' ? ['label' => $item['label']] : []) + $entry + (($item['show'] ?? '') !== '' ? ['show' => $item['show']] : []);
    }

    /** Links to the site's own uploads, articles, pages and categories → media:, article:, page:, category: (wherever the site was installed). */
    private function References(string $html, array $mediaKeys, array $articleSlugs, array $pageSlugs, ?string $frontSlug, array $categorySlugs = []): string
    {
        return preg_replace_callback('/\b(src|href|poster)="([^"]*)"/', function ($m) use ($mediaKeys, $articleSlugs, $pageSlugs, $categorySlugs) {
            $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5);
            if (!str_starts_with($url, '/') || str_starts_with($url, '//'))
                return $m[0];
            $path = parse_url($url, PHP_URL_PATH) ?? '';
            if (preg_match('#/uploads/(.+)$#', $path, $u) && isset($mediaKeys[rawurldecode($u[1])]))
                return "{$m[1]}=\"media:" . $mediaKeys[rawurldecode($u[1])] . '"';
            if (preg_match('#/article/([a-z0-9-]+)/?$#', $path, $a) && in_array($a[1], $articleSlugs, true) && !str_contains($url, '#'))
                return "{$m[1]}=\"article:{$a[1]}\"";
            if (preg_match('#/category/([a-z0-9-]+)/?$#', $path, $c) && in_array($c[1], $categorySlugs, true) && !str_contains($url, '#'))
                return "{$m[1]}=\"category:{$c[1]}\"";
            if (preg_match('#^(?:/[^/]*)*?/([a-z0-9-]+)/?$#', $path, $p) && in_array($p[1], $pageSlugs, true) && !str_contains($url, '#') && !str_contains($path, '/uploads/'))
                return "{$m[1]}=\"page:{$p[1]}\"";
            return $m[0];
        }, $html);
    }

    /** A feed page's categories for the file: "category" when there's one, "categories" when there are several. */
    private static function FeedCategories(?array $options, array $categorySlugs): array
    {
        if ($options === null)
            return [];
        $slugs = array_values(array_filter(array_map(fn(int $id) => $categorySlugs[$id] ?? null, PageRepository::FeedCategories($options))));
        return match (count($slugs)) { 0 => [], 1 => ['category' => $slugs[0]], default => ['categories' => $slugs] };
    }
}
