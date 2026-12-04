<?php

namespace Xepress\Content;

use Xepress\Config;
use Xepress\Database\Database;
use Xepress\Plugin\Registry;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\MediaFolderRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Visibility;
use Xepress\Theme\Blocks;
use Xepress\Theme\Fields;
use Xepress\Theme\SiteTheme;
use Xepress\Theme\ThemeException;
use Xepress\Theme\Themes;

/**
 * Imports a content file (ContentPackage, format in docs/CONTENT.md) into the site: site settings, the theme's
 * settings and layout, media (with folders), pages, articles and the menu.
 *
 * Plan() reads the whole file and says what would happen, changing nothing; Apply() does exactly that. Problems in the
 * file are errors (nothing is imported until they're fixed); things that can be imported without are warnings.
 * Everything goes through the same code the admin uses: bodies through Html::Clean, files through MediaStore (type by
 * content, allow-listed), settings through Fields / Blocks.
 *
 * Existing articles and pages (same slug) are left alone, or updated with "update". Media files already in the library
 * (same name and content) are reused, never stored twice, so a file can be imported again.
 *
 * In bodies, src/href "media:<key>" becomes that file's URL, "article:<slug>" and "page:<slug>" links to that article
 * or page (from the file or already on the site).
 */
final class ContentImport
{
    public const MAX_ITEMS = 2000;
    public const SECTIONS = ['format', 'version', 'title', 'summary', 'site', 'theme', 'folders', 'media', 'categories', 'pages', 'articles', 'menu'];
    /**
     * update: replace what's already there (same slug); site, theme, menu, pages: import those parts; categories: null =
     * every article, or a list of category slugs (each with its sub-categories; "" = articles without a category):
     * only those articles and the categories they need.
     */
    public const DEFAULTS = ['update' => false, 'site' => true, 'theme' => true, 'menu' => true, 'pages' => true, 'categories' => null];

    private readonly SettingsRepository $settings;
    private readonly ArticleRepository $articles;
    private readonly PageRepository $pages;
    private readonly MediaRepository $media;
    private readonly MediaFolderRepository $folders;
    private readonly Menu $menu;
    private readonly CategoryRepository $categories;
    private readonly Themes $themes;

    private array $errors = [];
    private array $warnings = [];

    /**
     * @param string $base      Prefix for links to the site's routes ("", "/blog", "/index.php"): Request::$base.
     * @param string $assetBase Prefix for files in public/ ("", "/blog"): Request::$assetBase.
     */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly string $base = '',
        private readonly string $assetBase = '',
    ) {
        $this->settings = new SettingsRepository($db);
        $this->articles = new ArticleRepository($db);
        $this->pages = new PageRepository($db);
        $this->media = new MediaRepository($db);
        $this->folders = new MediaFolderRepository($db);
        $this->categories = new CategoryRepository($db);
        $this->menu = new Menu($this->settings, $this->pages, $this->categories);
        $this->themes = new Themes($config);
    }

    /** @return array{update: bool, site: bool, theme: bool, menu: bool, pages: bool, categories: ?string[]} */
    public static function Options(array $options): array
    {
        $clean = [];
        foreach (self::DEFAULTS as $key => $default)
            $clean[$key] = array_key_exists($key, $options) ? (bool)$options[$key] : $default;
        $chosen = $options['categories'] ?? null;
        $clean['categories'] = is_array($chosen)
            ? array_values(array_unique(array_map(fn($slug) => trim((string)$slug) === '' ? '' : Slug::From((string)$slug), $chosen)))
            : null;
        return $clean;
    }

    /**
     * What importing would do, changing nothing.
     *
     * @return array{errors: string[], warnings: string[], items: array<int, array{section: string, label: string, detail: string, action: string}>, counts: array<string, int>, has: array<string, bool>}
     */
    public function Plan(ContentPackage $package, array $options = []): array
    {
        $options = self::Options($options);
        $content = $this->Read($package);
        $all = $content;
        $content = $this->Choose($content, $options);
        $this->CheckRoom($content);
        $items = $this->errors === [] ? $this->Items($content, $options) : [];
        return $this->Report($items, $all);
    }

    /**
     * Imports the file. Nothing is imported when it has errors (the report says why).
     *
     * @param ?int $authorId The articles' author (null: the site's first user).
     * @return array the same report as Plan(), with "applied" true when it was imported
     */
    public function Apply(ContentPackage $package, array $options, ?int $authorId): array
    {
        $options = self::Options($options);
        $content = $this->Read($package);
        $all = $content;
        $content = $this->Choose($content, $options);
        $this->CheckRoom($content);
        if ($this->errors !== [])
            return $this->Report([], $all) + ['applied' => false];
        $items = $this->Items($content, $options);
        $authorId ??= (($first = $this->db->Value('SELECT id FROM users ORDER BY id LIMIT 1')) === null ? null : (int)$first);

        // Files first (outside the transaction); if anything fails after, the ones stored are removed again.
        $store = new MediaStore($this->config->Uploads(), ContentPackage::MAX_FILE, false, new \Xepress\Storage\Quota($this->config));
        $stored = [];
        try
        {
            foreach ($content['media'] as $key => $file)
                if ($file['existing'] === null)
                    $stored[$key] = $this->Store($store, $package, $file);

            $this->db->Transaction(function () use ($content, $options, $authorId, $stored) {
                $this->Write($content, $options, $authorId, $stored);
            });
        }
        catch (\Throwable $e)
        {
            foreach ($stored as $file)
                $store->RemoveMedia($file);
            throw $e instanceof ContentException ? $e : new ContentException('The import stopped and nothing was kept: ' . $e->getMessage(), 0, $e);
        }

        // The theme is activated last: it may need building, which isn't part of the database.
        if ($options['theme'] && isset($content['theme']['active']) && $content['theme']['active'] !== (new SiteTheme($this->themes, $this->settings, $this->media, $this->articles))->ActiveSlug())
        {
            try
            {
                $theme = $this->themes->Get($content['theme']['active']);
                if ($theme !== null)
                    (new SiteTheme($this->themes, $this->settings, $this->media, $this->articles, $this->menu, new Registry()))->Activate($theme);
            }
            catch (ThemeException $e)
            {
                $this->warnings[] = "The theme “{$content['theme']['active']}” couldn't be switched on: " . $e->getMessage();
            }
        }
        return $this->Report($items, $all) + ['applied' => true];
    }

    // region Reading the file

    /** The file's content, checked and normalised; problems go to $this->errors / $this->warnings. */
    private function Read(ContentPackage $package): array
    {
        $this->errors = [];
        $this->warnings = [];
        $data = $package->data;
        foreach (array_keys($data) as $key)
            if (!in_array($key, self::SECTIONS, true))
                $this->warnings[] = "“{$key}” isn't something xepress imports; it was left out.";

        $content = ['site' => $this->ReadSite($data['site'] ?? null), 'theme' => $this->ReadTheme($data['theme'] ?? null), 'folders' => [], 'media' => [], 'categories' => [], 'pages' => [], 'articles' => [], 'menu' => null];
        foreach ($this->ListOf($data, 'folders') as $n => $path)
        {
            $folder = is_string($path) ? self::FolderPath($path) : null;
            if ($folder === null)
                $this->errors[] = "folders[$n]: a folder path like \"Docs/Screens\".";
            else
                $content['folders'][implode('/', $folder)] = $folder;
        }
        foreach ($this->ListOf($data, 'media') as $n => $raw)
            if (($file = $this->ReadMedia($package, $raw, "media[$n]")) !== null)
            {
                if (isset($content['media'][$file['key']]))
                    $this->errors[] = "media[$n]: the key “{$file['key']}” is used twice.";
                $content['media'][$file['key']] = $file;
                if ($file['folder'] !== [])
                    $content['folders'][implode('/', $file['folder'])] = $file['folder'];
            }
        foreach ($this->ListOf($data, 'categories') as $n => $raw)
            if (($category = $this->ReadCategory($raw, "categories[$n]")) !== null)
            {
                if (isset($content['categories'][$category['slug']]))
                    $this->errors[] = "categories[$n]: the slug “{$category['slug']}” is used twice.";
                $content['categories'][$category['slug']] = $category;
            }
        $this->CheckCategories($content['categories']);
        foreach (['pages' => 'page', 'articles' => 'article'] as $section => $kind)
            foreach ($this->ListOf($data, $section) as $n => $raw)
                if (($entry = $this->ReadEntry($package, $raw, $kind, "{$section}[$n]")) !== null)
                {
                    if (isset($content[$section][$entry['slug']]))
                        $this->errors[] = "{$section}[$n]: the slug “{$entry['slug']}” is used twice.";
                    $content[$section][$entry['slug']] = $entry;
                }
        if (array_key_exists('menu', $data))
            $content['menu'] = $this->ReadMenu($data['menu']);

        $this->CheckReferences($content);
        return $content;
    }

    private function ListOf(array $data, string $section): array
    {
        if (!array_key_exists($section, $data))
            return [];
        if (!is_array($data[$section]) || !array_is_list($data[$section]))
        {
            $this->errors[] = "“{$section}” should be a list: [ … ].";
            return [];
        }
        if (count($data[$section]) > self::MAX_ITEMS)
        {
            $this->errors[] = "“{$section}” has more than " . self::MAX_ITEMS . ' entries; split the file.';
            return [];
        }
        return $data[$section];
    }

    private function ReadSite(mixed $site): array
    {
        if ($site === null)
            return [];
        if (!is_array($site) || array_is_list($site))
        {
            $this->errors[] = '“site” should be an object: {"title": …}.';
            return [];
        }
        $clean = [];
        foreach ($site as $key => $value)
        {
            switch ($key)
            {
                case 'title':
                case 'tagline':
                    if (!is_string($value) || ($key === 'title' && trim($value) === ''))
                        $this->errors[] = "site.$key: text.";
                    else
                        $clean[$key] = mb_substr(trim($value), 0, $key === 'title' ? 100 : 200);
                    break;
                case 'per_page':
                    if (!is_int($value) || $value < 1 || $value > 100)
                        $this->errors[] = 'site.per_page: a number from 1 to 100.';
                    else
                        $clean[$key] = (string)$value;
                    break;
                case 'visibility':
                    if (Visibility::Clean($value) === null)
                        $this->errors[] = 'site.visibility: one of ' . implode(', ', array_keys(Visibility::LEVELS)) . '.';
                    else
                        $clean[$key] = $value;
                    break;
                case 'comments':
                    if (!in_array($value, ['on', 'off'], true))
                        $this->errors[] = 'site.comments: "on" or "off".';
                    else
                        $clean[$key] = $value;
                    break;
                case 'comments_moderation':
                    if (!in_array($value, ['none', 'first', 'all'], true))
                        $this->errors[] = 'site.comments_moderation: "none", "first" or "all".';
                    else
                        $clean[$key] = $value;
                    break;
                case 'front_page':
                case 'contact_page':
                    if (!is_string($value))
                        $this->errors[] = "site.$key: a page's slug.";
                    else
                        $clean[$key] = Slug::From($value);
                    break;
                default:
                    $this->warnings[] = "site.$key isn't a setting xepress imports; it was left out.";
            }
        }
        return $clean;
    }

    private function ReadTheme(mixed $theme): array
    {
        if ($theme === null)
            return [];
        if (!is_array($theme) || array_is_list($theme))
        {
            $this->errors[] = '“theme” should be an object: {"active": "default", "settings": {…}}.';
            return [];
        }
        $clean = [];
        if (isset($theme['active']))
        {
            if (!is_string($theme['active']) || !preg_match('/^[a-z0-9-]+$/', $theme['active']))
                $this->errors[] = 'theme.active: a theme\'s folder name, like "default".';
            elseif ($this->themes->Get($theme['active']) === null)
                $this->warnings[] = "There's no theme “{$theme['active']}” here: the site keeps its theme, and the theme's settings, layout and CSS aren't imported.";
            else
                $clean['active'] = $theme['active'];
        }
        foreach (['settings', 'layout'] as $key)
            if (isset($theme[$key]))
            {
                if (!is_array($theme[$key]) || ($theme[$key] !== [] && array_is_list($theme[$key])))
                    $this->errors[] = "theme.$key should be an object.";
                elseif (!isset($theme['active']) || isset($clean['active']))
                    $clean[$key] = $theme[$key];
            }
        if (isset($theme['css']))
        {
            if (!is_string($theme['css']))
                $this->errors[] = 'theme.css: text.';
            elseif (!isset($theme['active']) || isset($clean['active']))
                $clean['css'] = $theme['css'];
        }
        foreach (array_diff(array_keys($theme), ['active', 'settings', 'layout', 'css']) as $key)
            $this->warnings[] = "theme.$key isn't something xepress imports; it was left out.";
        return $clean;
    }

    /** @return ?string[] the folder names from the top, or null when it isn't a usable path */
    private static function FolderPath(string $path): ?array
    {
        $names = array_values(array_filter(array_map(fn($n) => MediaFolderRepository::CleanName($n), explode('/', $path)), fn($n) => $n !== ''));
        return $names === [] || count($names) > 10 ? null : $names;
    }

    private function ReadMedia(ContentPackage $package, mixed $raw, string $where): ?array
    {
        if (!is_array($raw) || !is_string($raw['key'] ?? null) || !preg_match('/^[A-Za-z0-9][\w.-]{0,99}$/', $raw['key']))
        {
            $this->errors[] = "$where: needs a \"key\" (letters, digits, - _ .) to refer to it as media:<key>.";
            return null;
        }
        $key = $raw['key'];
        try
        {
            if (is_string($raw['file'] ?? null))
                $bytes = $package->Read($raw['file']);
            elseif (is_string($raw['data'] ?? null))
            {
                $bytes = base64_decode(preg_replace('/^data:[^,]*,/', '', $raw['data']), true);
                if ($bytes === false)
                    throw new ContentException('"data" isn\'t valid base64.');
                if (strlen($bytes) > ContentPackage::MAX_FILE)
                    throw new ContentException('the file is bigger than ' . MediaStore::Bytes(ContentPackage::MAX_FILE) . '.');
            }
            else
                throw new ContentException('needs a "file" (a path in the .zip) or "data" (base64).');
        }
        catch (ContentException $e)
        {
            $this->errors[] = "$where (“{$key}”): " . $e->getMessage();
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        if (!isset(MediaStore::TYPES[$mime]))
        {
            $this->errors[] = "$where (“{$key}”): files of this type can't be in the media library ($mime).";
            return null;
        }
        $name = is_string($raw['name'] ?? null) && trim($raw['name']) !== '' ? basename(trim($raw['name']))
            : (is_string($raw['file'] ?? null) ? basename($raw['file']) : $key);
        if (pathinfo($name, PATHINFO_EXTENSION) === '')
            $name .= '.' . MediaStore::TYPES[$mime];
        $folder = [];
        if (isset($raw['folder']))
        {
            $folder = is_string($raw['folder']) ? self::FolderPath($raw['folder']) : null;
            if ($folder === null)
            {
                $this->errors[] = "$where (“{$key}”): \"folder\" should be a path like \"Docs/Screens\".";
                $folder = [];
            }
        }
        return [
            'key' => $key,
            'source' => is_string($raw['file'] ?? null) ? ['file' => $raw['file']] : ['data' => $raw['data']],
            'name' => mb_substr($name, 0, 200),
            'alt' => is_string($raw['alt'] ?? null) ? mb_substr(trim($raw['alt']), 0, 300) : null,
            'folder' => $folder,
            'mime' => $mime,
            'size' => strlen($bytes),
            'existing' => $this->ExistingMedia($name, $bytes),
        ];
    }

    /** A file already in the library with the same name and content: ['id', 'path'], else null. */
    private function ExistingMedia(string $name, string $bytes): ?array
    {
        $hash = sha1($bytes);
        foreach ($this->db->All('SELECT id, path FROM media WHERE original_name = ? AND size = ? AND deleted_at IS NULL', [$name, strlen($bytes)]) as $row)
        {
            $file = $this->config->Uploads() . '/' . $row['path'];
            if (is_file($file) && sha1_file($file) === $hash)
                return ['id' => (int)$row['id'], 'path' => $row['path']];
        }
        return null;
    }

    private function ReadEntry(ContentPackage $package, mixed $raw, string $kind, string $where): ?array
    {
        if (!is_array($raw) || array_is_list($raw))
        {
            $this->errors[] = "$where: should be an object: {\"title\": …, \"markdown\": …}.";
            return null;
        }
        $title = is_string($raw['title'] ?? null) ? trim($raw['title']) : '';
        if ($title === '')
        {
            $this->errors[] = "$where: needs a \"title\".";
            return null;
        }
        $where .= " (“{$title}”)";
        $slug = Slug::From(is_string($raw['slug'] ?? null) && $raw['slug'] !== '' ? $raw['slug'] : $title);
        if ($kind === 'page' && in_array($slug, PageRepository::RESERVED, true))
            $this->warnings[] = "$where: “{$slug}” belongs to xepress, so the page gets the address “{$slug}-page”.";

        // The body: exactly one of html, markdown or file (.md / .html in the package).
        $given = array_values(array_filter(['html', 'markdown', 'file'], fn($k) => isset($raw[$k])));
        $html = '';
        if (count($given) > 1)
            $this->errors[] = "$where: give the body once: \"html\", \"markdown\" or \"file\".";
        elseif ($given !== [])
        {
            $source = $raw[$given[0]];
            if (!is_string($source))
                $this->errors[] = "$where: \"{$given[0]}\" should be text.";
            elseif ($given[0] === 'file')
            {
                $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
                if (!in_array($extension, ['md', 'markdown', 'html', 'htm'], true))
                    $this->errors[] = "$where: \"file\" should be a .md or .html file.";
                else
                {
                    try
                    {
                        $text = $package->Read($source);
                        $html = in_array($extension, ['md', 'markdown'], true) ? Markdown::ToHtml($text) : $text;
                    }
                    catch (ContentException $e)
                    {
                        $this->errors[] = "$where: " . $e->getMessage();
                    }
                }
            }
            else
                $html = $given[0] === 'markdown' ? Markdown::ToHtml($source) : $source;
        }
        if (strlen($html) > 2_000_000)
            $this->errors[] = "$where: the body is longer than 2 MB.";

        $status = $raw['status'] ?? 'published';
        if (!in_array($status, ['published', 'draft'], true))
        {
            $this->errors[] = "$where: \"status\" is \"published\" or \"draft\".";
            $status = 'draft';
        }
        $entry = ['slug' => $slug, 'title' => mb_substr($title, 0, 255), 'html' => $html, 'status' => $status, 'where' => $where,
            'visibility' => $this->ReadVisibility($raw, $where)];

        if ($kind === 'article')
        {
            $entry['excerpt'] = is_string($raw['excerpt'] ?? null) ? mb_substr(trim($raw['excerpt']), 0, 500) : '';
            $entry['published_at'] = null;
            if (isset($raw['published_at']))
            {
                $entry['published_at'] = is_string($raw['published_at']) ? self::Date($raw['published_at']) : null;
                if ($entry['published_at'] === null)
                    $this->errors[] = "$where: \"published_at\" should be a date like \"2026-12-01\" or \"2026-12-01 09:30\" (UTC).";
            }
            $entry['category'] = $this->CategoryRef($raw, $where);
            // "comments": "closed" = no new comments on it, "open" = it takes them; missing = it keeps what it has.
            $entry['comments'] = null;
            if (isset($raw['comments']))
            {
                if (!in_array($raw['comments'], ['open', 'closed'], true))
                    $this->errors[] = "$where: \"comments\" is \"open\" or \"closed\".";
                else
                    $entry['comments'] = $raw['comments'];
            }
            $entry['cover'] = null;
            if (isset($raw['cover']))
            {
                if (!is_string($raw['cover']))
                    $this->errors[] = "$where: \"cover\" is a media key.";
                else
                    $entry['cover'] = preg_replace('/^media:/', '', $raw['cover']);
            }
        }
        else
        {
            $pageKind = $raw['kind'] ?? PageRepository::CONTENT;
            if (!isset(PageRepository::KINDS[$pageKind]))
                $this->errors[] = "$where: \"kind\" is \"content\" or \"feed\".";
            $entry['kind'] = isset(PageRepository::KINDS[$pageKind]) ? $pageKind : PageRepository::CONTENT;
            $entry['description'] = is_string($raw['description'] ?? null) ? $raw['description'] : '';
            $entry['options'] = isset($raw['per_page']) && is_int($raw['per_page']) ? ['per_page' => $raw['per_page']] : [];
            $entry['category'] = null;
            $entry['categories'] = $this->CategoryRefs($raw, $where);
            if ($entry['categories'] !== [] && $entry['kind'] !== PageRepository::FEED)
            {
                $this->warnings[] = "$where: only a feed page lists categories' articles; its categories were left out.";
                $entry['categories'] = [];
            }
            $entry['menu'] = match (true) {
                ($raw['menu'] ?? false) === true => '',
                is_string($raw['menu'] ?? null) => mb_substr(trim($raw['menu']), 0, 80),
                default => null,
            };
            $entry['front'] = ($raw['front'] ?? false) === true;
        }
        foreach (array_diff(array_keys($raw), ['slug', 'title', 'html', 'markdown', 'file', 'status', 'excerpt', 'published_at', 'cover', 'kind', 'description', 'per_page', 'menu', 'front', 'category', 'categories', 'visibility', ...($kind === 'article' ? ['comments'] : [])]) as $key)
            $this->warnings[] = "$where: “{$key}” isn't imported.";
        return $entry;
    }

    /** The new files have to fit the storage limits (and the disk) all together, or nothing is imported. */
    private function CheckRoom(array $content): void
    {
        $bytes = array_sum(array_map(fn(array $f) => $f['existing'] === null ? $f['size'] : 0, $content['media']));
        $room = $bytes === 0 ? null : (new \Xepress\Storage\Quota($this->config))->Room();
        if ($room !== null && $bytes > $room)
            $this->errors[] = 'The new files take ' . \Xepress\Storage\Quota::Size($bytes) . ', but there\'s only room for '
                . \Xepress\Storage\Quota::Size($room) . ' more (Admin → Tools → Storage). Empty the bin or delete files you don\'t need first.';
    }

    /** "2026-12-01", "2026-12-01 09:30", "2026-12-01T09:30:00Z" … → "2026-12-01 09:30:00" (UTC), or null. */
    private static function Date(string $date): ?string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/', trim($date)))
            return null;
        try
        {
            return (new \DateTimeImmutable(trim($date), new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        catch (\Exception)
        {
            return null;
        }
    }

    private function ReadMenu(mixed $menu, bool $children = true, string $where = 'menu'): array
    {
        if (!is_array($menu) || !array_is_list($menu))
        {
            $this->errors[] = "$where should be a list of items.";
            return [];
        }
        $items = [];
        foreach ($menu as $n => $raw)
        {
            $at = "{$where}[$n]";
            if (!is_array($raw))
            {
                $this->errors[] = "$at: {\"label\": …, \"page\": \"slug\"} or {\"label\": …, \"url\": …} or {\"home\": true}.";
                continue;
            }
            $label = is_string($raw['label'] ?? null) ? $raw['label'] : '';
            if (($raw['home'] ?? false) === true)
                $item = ['kind' => 'home', 'label' => $label ?: 'Home'];
            elseif (is_string($raw['page'] ?? null))
                $item = ['kind' => 'page', 'label' => $label, 'slug' => Slug::From($raw['page'])];
            elseif (is_string($raw['category'] ?? null))
                $item = ['kind' => 'category', 'label' => $label, 'slug' => Slug::From($raw['category'])];
            elseif (is_string($raw['url'] ?? null) && Fields::SafeUrl(trim($raw['url'])))
                $item = ['kind' => 'link', 'label' => $label, 'url' => trim($raw['url'])];
            else
            {
                $this->errors[] = "$at: needs \"page\" (a page's slug), \"category\" (a category's slug), a safe \"url\" (https://…, /path, mailto:) or \"home\": true.";
                continue;
            }
            $item['show'] = '';
            if (isset($raw['show']))
            {
                if (is_string($raw['show']) && $raw['show'] !== '' && isset(Menu::ShowOptions()[$raw['show']]))
                    $item['show'] = $raw['show'];
                else
                    $this->warnings[] = "$at: \"show\" is \"visitors\" or one of " . implode(', ', array_slice(array_keys(Visibility::LEVELS), 1)) . '; it shows to everyone who may see where it goes.';
            }
            $item['children'] = [];
            if (isset($raw['children']))
            {
                if ($children)
                    $item['children'] = $this->ReadMenu($raw['children'], false, "$at.children");
                else
                    $this->warnings[] = "$at: the menu has one level of children; deeper ones were left out.";
            }
            $items[] = $item;
        }
        return $items;
    }

    /** A category: {"slug", "name", "description", "parent": "<slug>", "sort": "newest|oldest|title", "position"}. */
    private function ReadCategory(mixed $raw, string $where): ?array
    {
        if (!is_array($raw) || array_is_list($raw))
        {
            $this->errors[] = "$where: should be an object: {\"name\": …, \"slug\": …}.";
            return null;
        }
        $name = is_string($raw['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $raw['name'])) : '';
        if ($name === '')
        {
            $this->errors[] = "$where: needs a \"name\".";
            return null;
        }
        $where .= " (“{$name}”)";
        $sort = $raw['sort'] ?? 'newest';
        if (!isset(CategoryRepository::SORTS[$sort]))
        {
            $this->warnings[] = "$where: \"sort\" is newest, oldest or title; it's newest.";
            $sort = 'newest';
        }
        if (isset($raw['parent']) && !is_string($raw['parent']))
            $this->errors[] = "$where: \"parent\" is a category's slug.";
        if (isset($raw['position']) && !is_int($raw['position']))
            $this->errors[] = "$where: \"position\" is a whole number.";
        foreach (array_diff(array_keys($raw), ['slug', 'name', 'description', 'parent', 'sort', 'position', 'visibility']) as $key)
            $this->warnings[] = "$where: “{$key}” isn't imported.";
        return [
            'slug' => Slug::From(is_string($raw['slug'] ?? null) && $raw['slug'] !== '' ? $raw['slug'] : $name),
            'name' => mb_substr($name, 0, 100),
            'description' => is_string($raw['description'] ?? null) ? mb_substr(trim($raw['description']), 0, 1000) : '',
            'parent' => is_string($raw['parent'] ?? null) && trim($raw['parent']) !== '' ? Slug::From($raw['parent']) : null,
            'sort' => $sort,
            'position' => is_int($raw['position'] ?? null) ? max(-9999, min(9999, $raw['position'])) : 0,
            'visibility' => $this->ReadVisibility($raw, $where),
            'where' => $where,
        ];
    }

    /** "visibility": who may see it (a level from Visibility::LEVELS), or null = like its category / the site. */
    private function ReadVisibility(array $raw, string $where): ?string
    {
        if (!isset($raw['visibility']))
            return null;
        $level = Visibility::Clean($raw['visibility']);
        if ($level === null)
            $this->errors[] = "$where: \"visibility\" is one of " . implode(', ', array_keys(Visibility::LEVELS)) . '.';
        return $level;
    }

    /** Categories go one level deep; a parent is in the file or on the site. */
    private function CheckCategories(array &$categories): void
    {
        foreach ($categories as $slug => &$category)
        {
            $parent = $category['parent'];
            if ($parent === null)
                continue;
            if ($parent === $slug)
                $this->errors[] = "{$category['where']}: a category can't be inside itself.";
            elseif (isset($categories[$parent]))
            {
                if ($categories[$parent]['parent'] !== null)
                    $this->errors[] = "{$category['where']}: “{$parent}” is a sub-category itself; categories go one level deep.";
            }
            elseif (($onSite = $this->categories->FindBySlug($parent)) !== null)
            {
                if ($onSite['parent_id'] !== null)
                    $this->errors[] = "{$category['where']}: “{$parent}” is a sub-category on this site; categories go one level deep.";
            }
            else
            {
                $this->warnings[] = "{$category['where']}: there's no category “{$parent}” to put it in; it's a top-level category.";
                $category['parent'] = null;
            }
        }
        unset($category);
    }

    /** An article's or page's "category" (a slug), or null. */
    private function CategoryRef(array $raw, string $where): ?string
    {
        if (!isset($raw['category']))
            return null;
        if (!is_string($raw['category']) || trim($raw['category']) === '')
        {
            $this->errors[] = "$where: \"category\" is a category's slug.";
            return null;
        }
        return Slug::From($raw['category']);
    }

    /** A feed page's categories: "category" (one slug) or "categories" (a list of slugs). @return string[] */
    private function CategoryRefs(array $raw, string $where): array
    {
        if (!isset($raw['categories']))
            return ($one = $this->CategoryRef($raw, $where)) === null ? [] : [$one];
        if (!is_array($raw['categories']) || !array_is_list($raw['categories']))
        {
            $this->errors[] = "$where: \"categories\" is a list of categories' slugs.";
            return [];
        }
        $slugs = [];
        foreach ($raw['categories'] as $slug)
            if (is_string($slug) && trim($slug) !== '')
                $slugs[Slug::From($slug)] = true;
            else
                $this->errors[] = "$where: \"categories\" is a list of categories' slugs.";
        return array_keys($slugs);
    }

    private function CategoryKnown(array $content, string $slug): bool
    {
        return isset($content['categories'][$slug]) || $this->categories->FindBySlug($slug) !== null;
    }

    /**
     * Only what the options ask for: no pages when "pages" is off; with "categories", only the articles filed under
     * those categories (and their sub-categories; "" = articles without one) and the categories they need.
     */
    private function Choose(array $content, array $options): array
    {
        if (!$options['pages'])
            $content['pages'] = [];
        $chosen = $options['categories'];
        if ($chosen === null)
            return $content;

        $selected = [];
        foreach ($chosen as $slug)
        {
            if ($slug === '')
                continue;
            if (!$this->CategoryKnown($content, $slug))
                $this->warnings[] = "There's no category “{$slug}” in the file.";
            $selected[$slug] = true;
            foreach ($content['categories'] as $child)
                if ($child['parent'] === $slug)
                    $selected[$child['slug']] = true;
            if (($onSite = $this->categories->FindBySlug($slug)) !== null)
                foreach ($this->categories->Children($onSite['id']) as $child)
                    $selected[$child['slug']] = true;
        }
        $content['articles'] = array_filter($content['articles'], fn(array $a) => $a['category'] === null ? in_array('', $chosen, true) : isset($selected[$a['category']]));
        $keep = [];
        foreach ($content['categories'] as $slug => $category)
            if (isset($selected[$slug]))
            {
                $keep[$slug] = true;
                if ($category['parent'] !== null)
                    $keep[$category['parent']] = true;
            }
        $content['categories'] = array_filter($content['categories'], fn(array $c) => isset($keep[$c['slug']]));
        return $content;
    }

    /**
     * The file's categories to choose from (Admin → Tools → Import's check screen): tree order, each with how many
     * articles are filed directly under it, plus "" for the articles without a category.
     *
     * @return array<int, array{slug: string, name: string, label: string, child: bool, articles: int}>
     */
    private function CategoryChoices(array $content): array
    {
        $counts = array_count_values(array_map(fn(array $a) => $a['category'] ?? '', $content['articles']));
        $choices = [];
        foreach ($content['categories'] as $slug => $category)
        {
            if ($category['parent'] !== null && isset($content['categories'][$category['parent']]))
                continue;
            $choices[] = ['slug' => $slug, 'name' => $category['name'], 'label' => $category['name'], 'child' => false, 'articles' => $counts[$slug] ?? 0];
            foreach ($content['categories'] as $childSlug => $child)
                if ($child['parent'] === $slug)
                    $choices[] = ['slug' => $childSlug, 'name' => $child['name'], 'label' => "{$category['name']} › {$child['name']}", 'child' => true, 'articles' => $counts[$childSlug] ?? 0];
        }
        if ($choices !== [] && isset($counts['']))
            $choices[] = ['slug' => '', 'name' => 'No category', 'label' => 'Articles without a category', 'child' => false, 'articles' => $counts['']];
        return $choices;
    }

    /** media:, article:, page: and category: references in bodies, covers and the menu point at something real. */
    private function CheckReferences(array $content): void
    {
        foreach (['articles', 'pages'] as $section)
            foreach ($content[$section] as $entry)
            {
                foreach ([...(($entry['category'] ?? null) === null ? [] : [$entry['category']]), ...($entry['categories'] ?? [])] as $slug)
                    if (!$this->CategoryKnown($content, $slug))
                        $this->warnings[] = "{$entry['where']}: there's no category “{$slug}” in the file or on the site; it was left out.";
                foreach (self::References($entry['html']) as [$type, $key])
                {
                    if ($type === 'media' && !isset($content['media'][$key]))
                        $this->errors[] = "{$entry['where']}: there's no media with the key “{$key}”.";
                    if ($type === 'article' && !isset($content['articles'][$key]) && !$this->db->Value('SELECT 1 FROM articles WHERE slug = ?', [$key]))
                        $this->warnings[] = "{$entry['where']}: links to an article “{$key}” that isn't in the file or on the site.";
                    if ($type === 'page' && !isset($content['pages'][$key]) && !$this->db->Value('SELECT 1 FROM pages WHERE slug = ?', [$key]))
                        $this->warnings[] = "{$entry['where']}: links to a page “{$key}” that isn't in the file or on the site.";
                    if ($type === 'category' && !$this->CategoryKnown($content, $key))
                        $this->warnings[] = "{$entry['where']}: links to a category “{$key}” that isn't in the file or on the site.";
                }
                if (($entry['cover'] ?? null) !== null)
                {
                    if (!isset($content['media'][$entry['cover']]))
                        $this->errors[] = "{$entry['where']}: there's no media with the key “{$entry['cover']}” for the cover.";
                    elseif (!str_starts_with($content['media'][$entry['cover']]['mime'], 'image/'))
                        $this->errors[] = "{$entry['where']}: the cover “{$entry['cover']}” isn't an image.";
                }
            }
        foreach ($content['menu'] ?? [] as $item)
            foreach ([$item, ...$item['children']] as $entry)
            {
                if ($entry['kind'] === 'page' && !isset($content['pages'][$entry['slug']]) && !$this->db->Value('SELECT 1 FROM pages WHERE slug = ?', [$entry['slug']]))
                    $this->warnings[] = "The menu's “" . ($entry['label'] ?: $entry['slug']) . "” is for a page “{$entry['slug']}” that isn't in the file or on the site; it was left out.";
                if ($entry['kind'] === 'category' && !$this->CategoryKnown($content, $entry['slug']))
                    $this->warnings[] = "The menu's “" . ($entry['label'] ?: $entry['slug']) . "” is for a category “{$entry['slug']}” that isn't in the file or on the site; it was left out.";
            }
        $themeRefs = [];
        array_walk_recursive($content['theme'], function ($value) use (&$themeRefs) {
            if (is_string($value) && preg_match('/^media:([A-Za-z0-9][\w.-]*)$/', $value, $m))
                $themeRefs[] = $m[1];
        });
        foreach ($themeRefs as $key)
            if (!isset($content['media'][$key]))
                $this->errors[] = "theme: there's no media with the key “{$key}”.";
        $front = $content['site']['front_page'] ?? null;
        if ($front !== null && !isset($content['pages'][$front]) && !$this->db->Value('SELECT 1 FROM pages WHERE slug = ?', [$front]))
            $this->warnings[] = "site.front_page: there's no page “{$front}”.";
        $contact = $content['site']['contact_page'] ?? null;
        if ($contact !== null && !isset($content['pages'][$contact]) && !$this->db->Value('SELECT 1 FROM pages WHERE slug = ?', [$contact]))
            $this->warnings[] = "site.contact_page: there's no page “{$contact}”.";
    }

    /** @return array<int, array{0: string, 1: string}> [type, key] of every reference in some HTML */
    private static function References(string $html): array
    {
        preg_match_all('/\b(?:src|href|poster)=(["\'])(media|article|page|category):([A-Za-z0-9][\w.-]*)\1/', $html, $m, PREG_SET_ORDER);
        return array_map(fn($r) => [$r[2], $r[2] === 'media' ? $r[3] : Slug::From($r[3])], $m);
    }

    // endregion

    // region What would happen

    private function Items(array $content, array $options): array
    {
        $items = [];
        $add = function (string $section, string $label, string $action, string $detail = '') use (&$items) {
            $items[] = ['section' => $section, 'label' => $label, 'action' => $action, 'detail' => $detail];
        };
        if ($content['site'] !== [])
            $add('Site', 'Settings', $options['site'] ? 'set' : 'skip', implode(', ', array_keys($content['site'])));
        if ($content['theme'] !== [])
            $add('Theme', $content['theme']['active'] ?? 'Active theme', $options['theme'] ? 'set' : 'skip', implode(', ', array_keys($content['theme'])));
        foreach ($content['folders'] as $path => $names)
            $add('Folders', str_replace('/', ' / ', $path), $this->FolderId($names, false) === null ? 'create' : 'same');
        foreach ($content['media'] as $file)
            $add('Media', $file['name'], $file['existing'] === null ? 'create' : 'same', MediaStore::Bytes($file['size']) . ($file['folder'] !== [] ? ' · ' . implode(' / ', $file['folder']) : ''));
        foreach ($content['categories'] as $category)
            $add('Categories', $category['name'], $this->categories->FindBySlug($category['slug']) !== null ? ($options['update'] ? 'update' : 'same') : 'create',
                '/category/' . $category['slug'] . ($category['parent'] !== null ? ' · in ' . ($content['categories'][$category['parent']]['name'] ?? $category['parent']) : ''));
        foreach (['pages' => 'Pages', 'articles' => 'Articles'] as $section => $label)
            foreach ($content[$section] as $entry)
            {
                $exists = $this->db->Value("SELECT 1 FROM $section WHERE slug = ?", [$entry['slug']]);
                $category = ($entry['category'] ?? null) === null ? '' : ' · ' . ($content['categories'][$entry['category']]['name'] ?? $entry['category']);
                $add($label, $entry['title'], $exists ? ($options['update'] ? 'update' : 'skip') : 'create', $entry['slug'] . ($entry['status'] === 'draft' ? ' · draft' : '') . ($section === 'articles' ? $category : ''));
            }
        if ($content['menu'] !== null)
            $add('Menu', count($content['menu']) . ' item' . (count($content['menu']) === 1 ? '' : 's'), $options['menu'] ? 'replace' : 'skip');
        return $items;
    }

    private function Report(array $items, array $content): array
    {
        $counts = ['create' => 0, 'update' => 0, 'skip' => 0, 'same' => 0, 'set' => 0, 'replace' => 0];
        foreach ($items as $item)
            $counts[$item['action']]++;
        return [
            'errors' => $this->errors,
            'warnings' => array_values(array_unique($this->warnings)),
            'items' => $items,
            'counts' => $counts,
            'has' => ['site' => $content['site'] !== [], 'theme' => $content['theme'] !== [], 'menu' => $content['menu'] !== null, 'pages' => $content['pages'] !== []],
            'categories' => $this->CategoryChoices($content),
        ];
    }

    // endregion

    // region Importing

    private function Store(MediaStore $store, ContentPackage $package, array $file): array
    {
        $bytes = isset($file['source']['file']) ? $package->Read($file['source']['file']) : base64_decode(preg_replace('/^data:[^,]*,/', '', $file['source']['data']), true);
        $tmp = tempnam(sys_get_temp_dir(), 'xpimport');
        file_put_contents($tmp, $bytes);
        try
        {
            return $store->Store(['name' => $file['name'], 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)]);
        }
        catch (\RuntimeException $e)
        {
            throw new ContentException("{$file['key']}: " . $e->getMessage(), 0, $e);
        }
        finally
        {
            @unlink($tmp);
        }
    }

    private function Write(array $content, array $options, ?int $authorId, array $stored): void
    {
        // Folders and media
        foreach ($content['folders'] as $names)
            $this->FolderId($names, true);
        $media = [];   // key => ['id', 'path']
        foreach ($content['media'] as $key => $file)
        {
            if ($file['existing'] !== null)
                $media[$key] = $file['existing'];
            else
            {
                $s = $stored[$key];
                $id = $this->media->Add($s['path'], $file['name'], $s['mime'], $s['size'], $s['width'], $s['height'], $this->FolderId($file['folder'], true), null, $s['variants'] ?? null);
                $media[$key] = ['id' => $id, 'path' => $s['path']];
            }
            if ($file['alt'] !== null && ($file['existing'] === null || $options['update']))
                $this->media->SetAlt($media[$key]['id'], $file['alt']);
        }

        // Categories, top-level ones first: articles, feed pages and the menu point at them.
        $categoryIds = $this->WriteCategories($content['categories'], $options);

        // Pages first (articles and the menu may link to them), then articles. Slugs map to the real ones: a page or
        // article may get another address when its own is taken or reserved.
        $slugs = ['pages' => [], 'articles' => []];
        $ids = ['pages' => [], 'articles' => []];
        foreach (['pages', 'articles'] as $section)
            foreach ($content[$section] as $slug => $entry)
            {
                $existing = $this->db->One("SELECT id, slug FROM $section WHERE slug = ?", [$slug]);
                if ($existing !== null && !$options['update'])
                {
                    $slugs[$section][$slug] = $existing['slug'];
                    $ids[$section][$slug] = (int)$existing['id'];
                    $content[$section][$slug]['skip'] = true;
                    continue;
                }
                // Saved once with an empty body to learn its address, then with the body (links between entries).
                $ids[$section][$slug] = $existing === null ? null : (int)$existing['id'];
            }

        $saved = [];
        foreach (['pages', 'articles'] as $section)
            foreach ($content[$section] as $slug => $entry)
            {
                if (!empty($entry['skip']))
                    continue;
                $id = $this->Save($section, $ids[$section][$slug], $entry, '', $media, $authorId, $categoryIds);
                $ids[$section][$slug] = $id;
                $slugs[$section][$slug] = (string)$this->db->Value("SELECT slug FROM $section WHERE id = ?", [$id]);
                $saved[] = [$section, $slug];
            }
        $front = $this->FrontPageId($content, $ids);
        foreach ($saved as [$section, $slug])
        {
            $entry = $content[$section][$slug];
            $this->Save($section, $ids[$section][$slug], $entry, $this->Resolve($entry['html'], $media, $slugs, $front, $categoryIds), $media, $authorId, $categoryIds);
        }

        // Site settings, the front page, the menu, the theme's settings
        if ($options['site'])
        {
            $site = array_intersect_key($content['site'], array_flip(['title', 'tagline', 'per_page', 'visibility', 'comments', 'comments_moderation']));
            if ($site !== [])
                $this->settings->Save($site);
        }
        if ($front !== null && ($options['site'] || $this->settings->Get('front_page') === ''))
        {
            if ($this->db->Value('SELECT status FROM pages WHERE id = ?', [$front]) === PageRepository::PUBLISHED)
                $this->settings->Save(['front_page' => (string)$front]);
            else
                $this->warnings[] = 'The front page has to be published; it wasn\'t set.';
        }
        // The page with the contact form: like the front page, a slug from the file or already on the site.
        $contactSlug = $content['site']['contact_page'] ?? null;
        if ($contactSlug !== null && ($options['site'] || $this->settings->Get('contact_page') === ''))
        {
            $contactId = $ids['pages'][$contactSlug] ?? $this->db->Value('SELECT id FROM pages WHERE slug = ?', [$contactSlug]);
            if ($contactId !== null)
                $this->settings->Save(['contact_page' => (string)$contactId]);
        }
        if ($content['menu'] !== null)
        {
            if ($options['menu'])
                $this->menu->Save($this->MenuItems($content['menu'], $ids['pages'], $categoryIds));
        }
        else
        {
            foreach ($content['pages'] as $slug => $entry)
                if ($entry['menu'] !== null && empty($entry['skip']))
                    $this->menu->SetPage($ids['pages'][$slug], true, $entry['menu']);
        }
        if ($options['theme'] && $content['theme'] !== [])
            $this->WriteTheme($content['theme'], $media);
    }

    private function Save(string $section, ?int $id, array $entry, string $html, array $media, ?int $authorId, array $categoryIds): int
    {
        $category = $entry['category'] === null ? null : $this->CategoryId($entry['category'], $categoryIds);
        // Who may see it: only when the file says (else it keeps what it has on the site, or follows its category).
        $visibility = $entry['visibility'] === null ? [] : ['visibility' => $entry['visibility']];
        if ($section === 'pages')
            return $this->pages->Save($id, $visibility + ['title' => $entry['title'], 'slug' => $entry['slug'], 'kind' => $entry['kind'], 'body' => $html,
                'description' => $entry['description'], 'status' => $entry['status'],
                'options' => $entry['options'] + ['categories' => array_values(array_filter(array_map(fn(string $slug) => $this->CategoryId($slug, $categoryIds), $entry['categories'])))]]);
        // An article without a category in the file keeps the one it has on the site.
        return $this->articles->Save($id, $visibility + ['title' => $entry['title'], 'slug' => $entry['slug'], 'body' => $html, 'excerpt' => $entry['excerpt'],
            'status' => $entry['status'], 'published_at' => $entry['published_at'], 'cover_id' => $entry['cover'] === null ? null : $media[$entry['cover']]['id']]
            + ($category === null ? [] : ['category_id' => $category])
            + ($entry['comments'] === null ? [] : ['comments_closed' => $entry['comments'] === 'closed']), $authorId);
    }

    /** A category's id: one written by this import, or one already on the site. */
    private function CategoryId(string $slug, array $categoryIds): ?int
    {
        return $categoryIds[$slug] ?? $this->categories->FindBySlug($slug)['id'] ?? null;
    }

    /** @return array<string, int> slug => id of every category in the file */
    private function WriteCategories(array $categories, array $options): array
    {
        $ids = [];
        $ordered = [...array_filter($categories, fn($c) => $c['parent'] === null || !isset($categories[$c['parent']])),
            ...array_filter($categories, fn($c) => $c['parent'] !== null && isset($categories[$c['parent']]))];
        foreach ($ordered as $slug => $category)
        {
            $existing = $this->categories->FindBySlug($slug);
            if ($existing !== null && !$options['update'])
            {
                $ids[$slug] = $existing['id'];
                continue;
            }
            $parent = $category['parent'] === null ? null : $this->CategoryId($category['parent'], $ids);
            try
            {
                $ids[$slug] = $this->categories->Save($existing['id'] ?? null, ['name' => $category['name'], 'slug' => $slug, 'description' => $category['description'],
                    'parent_id' => $parent, 'sort' => $category['sort'], 'position' => $category['position']]
                    + ($category['visibility'] === null ? [] : ['visibility' => $category['visibility']]));
            }
            catch (\InvalidArgumentException $e)
            {
                throw new ContentException("{$category['where']}: " . $e->getMessage(), 0, $e);
            }
        }
        $this->categories->Forget();
        return $ids;
    }

    /** media:, article: and page: references → real URLs. */
    private function Resolve(string $html, array $media, array $slugs, ?int $front, array $categoryIds = []): string
    {
        return preg_replace_callback('/\b(src|href|poster)=(["\'])(media|article|page|category):([A-Za-z0-9][\w.-]*)\2/', function ($m) use ($media, $slugs, $front, $categoryIds) {
            $url = match ($m[3]) {
                'media' => $this->assetBase . '/uploads/' . implode('/', array_map('rawurlencode', explode('/', $media[$m[4]]['path']))),
                'article' => $this->base . '/article/' . rawurlencode($slugs['articles'][Slug::From($m[4])] ?? Slug::From($m[4])),
                'category' => $this->base . '/category/' . rawurlencode(($this->categories->Find($this->CategoryId(Slug::From($m[4]), $categoryIds) ?? 0)['slug'] ?? null) ?? Slug::From($m[4])),
                default => $this->PageUrl($slugs['pages'][Slug::From($m[4])] ?? Slug::From($m[4]), $front),
            };
            return $m[1] . '=' . $m[2] . htmlspecialchars($url, ENT_QUOTES) . $m[2];
        }, $html);
    }

    private function PageUrl(string $slug, ?int $front): string
    {
        $id = $this->db->Value('SELECT id FROM pages WHERE slug = ?', [$slug]);
        return $id !== null && (int)$id === $front ? $this->base . '/' : $this->base . '/' . rawurlencode($slug);
    }

    private function FrontPageId(array $content, array $ids): ?int
    {
        $slug = $content['site']['front_page'] ?? null;
        foreach ($content['pages'] as $key => $entry)
            if ($entry['front'])
                $slug = $key;
        if ($slug === null)
            return null;
        if (isset($ids['pages'][$slug]))
            return $ids['pages'][$slug];
        $id = $this->db->Value('SELECT id FROM pages WHERE slug = ?', [$slug]);
        return $id === null ? null : (int)$id;
    }

    private function MenuItems(array $items, array $pageIds, array $categoryIds = []): array
    {
        $out = [];
        foreach ($items as $item)
        {
            $entry = ['kind' => $item['kind'], 'label' => $item['label'], 'page' => 0, 'category' => 0, 'url' => $item['url'] ?? '', 'show' => $item['show'] ?? '', 'children' => []];
            if ($item['kind'] === 'category')
            {
                $id = $this->CategoryId($item['slug'], $categoryIds);
                if ($id === null)
                    continue;
                $entry['category'] = $id;
            }
            if ($item['kind'] === 'page')
            {
                $id = $pageIds[$item['slug']] ?? $this->db->Value('SELECT id FROM pages WHERE slug = ?', [$item['slug']]);
                if ($id === null)
                    continue;
                $entry['page'] = (int)$id;
            }
            $entry['children'] = $this->MenuItems($item['children'], $pageIds, $categoryIds);
            $out[] = $entry;
        }
        return $out;
    }

    private function WriteTheme(array $theme, array $media): void
    {
        $id = fn(mixed $value) => is_string($value) && str_starts_with($value, 'media:') ? ($media[substr($value, 6)]['id'] ?? 0) : $value;
        $siteTheme = new SiteTheme($this->themes, $this->settings, $this->media, $this->articles, $this->menu, new Registry());
        $target = $this->themes->Get($theme['active'] ?? $siteTheme->ActiveSlug());
        if ($target === null)
            return;
        if (isset($theme['settings']))
        {
            $unknown = array_diff(array_keys($theme['settings']), array_column($target->settings, 'key'));
            if ($unknown !== [])
                $this->warnings[] = "The theme “{$target->slug}” has no setting" . (count($unknown) === 1 ? ' ' : 's ') . implode(', ', $unknown) . '; left out.';
            $siteTheme->SaveValues($target, array_merge($siteTheme->Values($target), self::MapImages($target->settings, $theme['settings'], $id)));
        }
        if (isset($theme['layout']))
        {
            $types = Blocks::Types();
            foreach ($theme['layout'] as $region => $blocks)
                foreach (is_array($blocks) ? $blocks : [] as $block)
                    if (is_array($block) && !isset($types[$block['type'] ?? '']))
                        $this->warnings[] = 'The layout has a “' . ($block['type'] ?? '?') . '” block, which isn\'t available here (a plugin that isn\'t switched on?); it was left out.';
            $siteTheme->SaveLayout($target, self::MapLayoutImages($theme['layout'], $id));
        }
        if (isset($theme['css']))
            $siteTheme->SaveCss($target, $theme['css']);
    }

    /** A settings object with every image field's value passed through $map (media id ⇄ "media:<key>"). */
    public static function MapImages(array $fields, array $values, callable $map): array
    {
        foreach ($fields as $field)
            if ($field['type'] === 'image' && array_key_exists($field['key'], $values))
                $values[$field['key']] = $map($values[$field['key']]);
        return $values;
    }

    /** The same for every block of a layout ({region: [block, …]}). */
    public static function MapLayoutImages(array $layout, callable $map): array
    {
        $types = Blocks::Types();
        foreach ($layout as $region => $blocks)
            if (is_array($blocks))
                foreach ($blocks as $n => $block)
                    if (is_array($block) && isset($types[$block['type'] ?? '']))
                        $layout[$region][$n] = self::MapImages($types[$block['type']]['fields'], $block, $map);
        return $layout;
    }

    /** The folder at a path (null = the top), created when $create. */
    private function FolderId(array $names, bool $create): ?int
    {
        $parent = null;
        foreach ($names as $name)
        {
            $found = null;
            foreach ($this->folders->Children($parent) as $folder)
                if (mb_strtolower($folder['name']) === mb_strtolower($name))
                    $found = $folder['id'];
            if ($found === null)
            {
                if (!$create)
                    return null;
                $found = $this->folders->Create($name, $parent);
            }
            $parent = $found;
        }
        return $parent;
    }

    // endregion
}
