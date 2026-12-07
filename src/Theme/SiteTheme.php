<?php

namespace Xepress\Theme;

use Xepress\Content\Menu;
use Xepress\Plugin\Components;
use Xepress\Plugin\Registry;
use Xepress\Http\Request;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * What the site owner chose for the themes, kept in the settings table:
 *
 *   theme                  the active theme's slug
 *   theme.<slug>.settings  its settings (JSON; theme.json "settings")
 *   theme.<slug>.layout    its blocks per region (JSON; else theme.json "layout")
 *   theme.<slug>.css       additional CSS
 *
 * and turning that into the variables every site template gets:
 *
 *   {theme[...]}   the theme's settings (images as URLs, toggles as true/false), plus name, slug, version,
 *                  assets (the URL of its assets/ folder) and style (a <style> with --theme-* variables + the CSS)
 *   {layout[...]}  per region, the blocks that show on this page, ready to draw with <region blocks="..." />
 *   {page}         home | article | page | not-found
 *   {menu}         the site menu: label, url, active, children (Admin → Pages → Menu)
 */
final class SiteTheme
{
    public function __construct(
        private readonly Themes $themes,
        private readonly SettingsRepository $settings,
        private readonly MediaRepository $media,
        private readonly ArticleRepository $articles,
        private readonly ?Menu $menu = null,
        private readonly ?Registry $plugins = null,
        private readonly ?CategoryRepository $categories = null,
    ) {}

    /** Draws plugin components with a theme's build (for blocks and for components in articles and pages). */
    public function Components(Theme $theme, Request $request): ?Components
    {
        return $this->plugins === null ? null : new Components($this->plugins, $this->themes->BuildDirectory($theme->slug), $request);
    }

    private ?array $menuLinks = null;

    /** The site menu for templates (see Menu::Links), worked out once per request. */
    public function MenuLinks(Request $request): array
    {
        if ($this->menu === null)
            return [];
        $front = (int)$this->settings->Get('front_page');
        return $this->menuLinks ??= $this->menu->Links($request, $front > 0 ? $front : null);
    }

    /** @var array<string, bool> */
    private array $drawsComments = [];

    /**
     * Whether a theme places an article's comments itself ({comments} in a component or override). Themes that
     * don't get them after the article's text.
     */
    public function DrawsComments(Theme $theme): bool
    {
        if (isset($this->drawsComments[$theme->slug]))
            return $this->drawsComments[$theme->slug];
        $found = false;
        $files = array_merge(\Xepress\Support\Files::Glob($theme->directory . '/components/*.html') ?: [], \Xepress\Support\Files::Glob($theme->directory . '/overrides/*.html') ?: [],
            \Xepress\Support\Files::Glob($theme->directory . '/overrides/*/*.html') ?: []);
        foreach ($files as $file)
            if (preg_match('/\{comments\??\}/', (string)file_get_contents($file)))
            {
                $found = true;
                break;
            }
        return $this->drawsComments[$theme->slug] = $found;
    }

    public function Themes(): Themes
    {
        return $this->themes;
    }

    /** The theme the site uses: the chosen one if it works and is built, else the default. */
    public function Active(): Theme
    {
        $chosen = $this->themes->Get($this->ActiveSlug());
        if ($chosen !== null && $this->themes->IsBuilt($chosen->slug))
            return $chosen;
        return $this->themes->Get(Themes::DEFAULT) ?? throw new ThemeException('The default theme (themes/default) is missing.');
    }

    public function ActiveSlug(): string
    {
        return $this->settings->Get('theme') ?: Themes::DEFAULT;
    }

    /** @throws ThemeException when the theme isn't built */
    public function Activate(Theme $theme): void
    {
        if (!$this->themes->IsBuilt($theme->slug))
            $this->themes->Build($theme);
        $this->settings->Save(['theme' => $theme->slug]);
    }

    // region Settings

    /** The theme's settings: what was saved, else each field's default. @return array<string, mixed> */
    public function Values(Theme $theme): array
    {
        $saved = json_decode($this->settings->Get("theme.$theme->slug.settings") ?: '[]', true);
        $saved = is_array($saved) ? $saved : [];
        $values = [];
        foreach ($theme->settings as $field)
            $values[$field['key']] = array_key_exists($field['key'], $saved) ? Fields::Clean($field, $saved[$field['key']]) : $field['default'];
        return $values;
    }

    /** Saves settings from a form: every field is cleaned; a missing toggle is off. */
    public function SaveValues(Theme $theme, array $input): void
    {
        $values = [];
        foreach ($theme->settings as $field)
            $values[$field['key']] = Fields::Clean($field, $input[$field['key']] ?? ($field['type'] === 'toggle' ? false : null));
        $this->settings->Save(["theme.$theme->slug.settings" => json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    public function ResetValues(Theme $theme): void
    {
        $this->settings->Save(["theme.$theme->slug.settings" => '[]']);
    }

    public function Css(Theme $theme): string
    {
        return $this->settings->Get("theme.$theme->slug.css");
    }

    public function SaveCss(Theme $theme, string $css): void
    {
        $this->settings->Save(["theme.$theme->slug.css" => mb_substr(str_replace("\r\n", "\n", $css), 0, 100000)]);
    }

    // endregion

    // region Layout

    /** @return array<string, array<int, array>> every region with its blocks */
    public function Layout(Theme $theme): array
    {
        $saved = json_decode($this->settings->Get("theme.$theme->slug.layout") ?: 'null', true);
        return is_array($saved) ? Blocks::CleanLayout($saved, $theme->regions) : $theme->layout;
    }

    public function HasCustomLayout(Theme $theme): bool
    {
        return $this->settings->Get("theme.$theme->slug.layout") !== '';
    }

    public function SaveLayout(Theme $theme, mixed $layout): void
    {
        $clean = Blocks::CleanLayout($layout, $theme->regions);
        $this->settings->Save(["theme.$theme->slug.layout" => json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    /** True when the theme's layout has a Site menu block somewhere. */
    public function ShowsMenu(Theme $theme): bool
    {
        foreach ($this->Layout($theme) as $blocks)
            foreach ($blocks as $block)
                if ($block['type'] === 'menu')
                    return true;
        return false;
    }

    /**
     * Puts the Site menu into a theme's layout: in place of the old hand-made "Home | /" links block if there is
     * one, else at the start of its "menu" region (or its first region). Returns the region's label, or null when
     * the theme has no regions.
     */
    public function PlaceMenu(Theme $theme): ?string
    {
        if ($theme->regions === [])
            return null;
        $layout = $this->Layout($theme);
        $menu = ['id' => bin2hex(random_bytes(4)), 'type' => 'menu', 'show' => 'everywhere', 'title' => '', 'style' => 'inline'];
        foreach ($layout as $region => $blocks)
        {
            foreach ($blocks as $i => $block)
            {
                $links = array_column(Fields::ParseLinks((string)($block['links'] ?? '')), 'url');
                if ($block['type'] === 'links' && $links === ['/'])
                {
                    $layout[$region][$i] = $menu + ['style' => $block['style'] === 'list' ? 'list' : 'inline'];
                    $this->SaveLayout($theme, $layout);
                    return $theme->regions[$region]['label'];
                }
            }
        }
        $region = isset($theme->regions['menu']) ? 'menu' : array_key_first($theme->regions);
        array_unshift($layout[$region], $menu);
        $this->SaveLayout($theme, $layout);
        return $theme->regions[$region]['label'];
    }

    public function ResetLayout(Theme $theme): void
    {
        $this->settings->Save(["theme.$theme->slug.layout" => '']);
    }

    // endregion

    // region What templates get

    /** @return array{theme: array, layout: array, page: string} */
    public function Globals(Theme $theme, string $page, Request $request): array
    {
        $values = $this->Values($theme);
        $vars = [];
        foreach ($theme->settings as $field)
        {
            $value = $values[$field['key']];
            if ($field['type'] === 'image')
            {
                $image = $this->Image((int)$value, $request);
                $vars[$field['key']] = $image['url'] ?? '';
                $vars[$field['key'] . '_alt'] ??= $image['alt'] ?? '';
                $vars[$field['key'] . '_thumb'] ??= $image['thumb'] ?? '';
                $vars[$field['key'] . '_srcset'] ??= $image['srcset'] ?? '';
            }
            elseif ($field['type'] === 'font')
                $vars[$field['key']] = Fields::FontStack((string)$value);
            elseif ($field['type'] === 'url')
                $vars[$field['key']] = Fields::Href((string)$value, $request->base);
            elseif ($field['type'] === 'html')
                $vars[$field['key']] = View::Html((string)$value);
            elseif ($field['type'] === 'links')
                $vars[$field['key']] = $this->Links((string)$value, $request);
            elseif ($field['type'] === 'categories')
                $vars[$field['key']] = $this->CategoriesBySlug((array)$value, $request);
            else
                $vars[$field['key']] = $value;
        }

        $vars += [
            'name' => $theme->name,
            'slug' => $theme->slug,
            'version' => $theme->version,
            'assets' => $request->Url("/theme/$theme->slug/" . $this->themes->AssetVersion($theme->slug)),
            'style' => View::Html($this->Style($theme, $values) . $this->PluginHead($request)),
        ];

        $layout = [];
        $components = $this->Components($theme, $request);
        foreach ($this->Layout($theme) as $region => $blocks)
        {
            $layout[$region] = [];
            foreach ($blocks as $block)
                if (Blocks::ShowsOn($block, $page))
                    $layout[$region][] = $this->Prepare($block, $request, $components);
        }

        return ['theme' => $vars, 'layout' => $layout, 'page' => $page, 'menu' => $this->MenuLinks($request)];
    }

    /**
     * <style> with a CSS variable per colour, font and number setting (--theme-accent, --theme-heading-font ...),
     * then the additional CSS.
     */
    public function Style(Theme $theme, array $values): string
    {
        $lines = [];
        foreach ($theme->settings as $field)
        {
            $name = '--theme-' . str_replace('_', '-', $field['key']);
            $value = $values[$field['key']];
            if ($field['type'] === 'color')
                $lines[] = "$name: $value;";
            elseif ($field['type'] === 'font')
                $lines[] = "$name: " . Fields::FontStack((string)$value) . ';';
            elseif ($field['type'] === 'number')
                $lines[] = "$name: $value" . ($field['unit'] ?? '') . ';';
        }
        $css = $lines === [] ? '' : ":root {\n    " . implode("\n    ", $lines) . "\n}\n";
        $css .= $this->Css($theme);
        if (trim($css) === '')
            return '';
        // Nothing in the CSS can close the <style> element early.
        return "<style>\n" . str_ireplace('</style', '<\\/style', $css) . "\n</style>";
    }

    /**
     * What enabled plugins add to every page's <head> (their site styles and scripts, and the "head" filter). It
     * rides along in {theme[style]}, which every theme prints in its <head>.
     */
    private function PluginHead(Request $request): string
    {
        // Placed components and the account menu: on every site page, with or without plugins.
        $components = $request->assetBase . \Xepress\Content\Embeds::STYLESHEET . '?v=' . @filemtime(dirname(__DIR__, 2) . '/public' . \Xepress\Content\Embeds::STYLESHEET);
        $link = "\n" . '<link rel="stylesheet" href="' . htmlspecialchars($components, ENT_QUOTES) . '">';
        // Links with data-window open in a window of their own (an app window in the desktop app).
        $link .= "\n" . '<script src="' . htmlspecialchars($request->assetBase . '/assets/windows.js?v=' . @filemtime(dirname(__DIR__, 2) . '/public/assets/windows.js'), ENT_QUOTES) . '" defer></script>';
        // Clicks on links to other sites, for Admin → Analytics (unless it's off).
        if ($this->settings->Get(\Xepress\Analytics\Analytics::SETTING) !== 'off')
            $link .= "\n" . '<script src="' . htmlspecialchars($request->assetBase . '/assets/analytics.js?v=' . @filemtime(dirname(__DIR__, 2) . '/public/assets/analytics.js'), ENT_QUOTES)
                . '" data-endpoint="' . htmlspecialchars($request->Url('/analytics/click'), ENT_QUOTES) . '" defer></script>';
        if ($this->plugins === null)
            return $link;
        return $link . $this->plugins->AssetTags('site') . (string)$this->plugins->Filter('head', '');
    }

    /** A block with every key a template might read, so templates never hit a missing value. */
    private function Prepare(array $block, Request $request, ?Components $components = null): array
    {
        $prepared = [
            'id' => $block['id'], 'type' => $block['type'], 'title' => $block['title'] ?? '', 'html' => '', 'text' => '',
            'items' => [], 'image' => null, 'caption' => '', 'link' => '', 'label' => '', 'url' => '', 'wide' => false,
            'style' => '', 'dates' => false, 'counts' => false, 'plugin' => false, 'articles' => [], 'join' => '',
        ];
        $type = Blocks::Types()[$block['type']] ?? null;
        if (isset($type['component']))
        {
            $prepared['plugin'] = true;
            $prepared['title'] = '';
            $prepared['html'] = View::Html($components?->Render($type['component'], $block) ?? '');
            return $prepared;
        }
        if ($block['type'] === 'menu')
        {
            $prepared['items'] = $this->MenuLinks($request);
            $prepared['style'] = $block['style'];
        }
        switch ($block['type'])
        {
            case 'text':
                $prepared['html'] = View::Html((string)$block['body']);
                break;
            case 'links':
                $prepared['items'] = $this->Links((string)$block['links'], $request);
                $prepared['style'] = $block['style'];
                break;
            case 'recent':
                $prepared['dates'] = (bool)$block['dates'];
                foreach ($this->articles->Published(1, (int)$block['count']) as $row)
                {
                    $article = Present::Article($row, $request);
                    $prepared['items'][] = ['label' => $article['title'], 'url' => $article['url'], 'date' => $article['date'], 'datetime' => $article['datetime'], 'active' => $article['url'] === $request->Url($request->route)];
                }
                break;
            case 'categories':
                $prepared['counts'] = (bool)$block['counts'];
                $prepared['items'] = $this->CategoryLinks($request, (bool)$block['empty']);
                break;
            case 'contents':
                [$prepared['items'], $prepared['articles']] = $this->ContentsTree($request, (array)$block['categories'], (bool)$block['open']);
                break;
            case 'image':
                $prepared['image'] = $this->Image((int)$block['image'], $request);
                $prepared['caption'] = $block['caption'];
                $prepared['link'] = $block['link'] === '' ? '' : Fields::Href($block['link'], $request->base);
                $prepared['wide'] = (bool)$block['wide'];
                break;
            case 'account':
                $prepared['style'] = $block['style'];
                $prepared['join'] = $block['join'] ? '' : 'no';
                $prepared['label'] = $block['signin'] !== '' ? $block['signin'] : 'Sign in';
                $prepared['text'] = $block['join_label'] !== '' ? $block['join_label'] : 'Join';
                break;
            case 'button':
                $prepared['text'] = $block['text'];
                $prepared['label'] = $block['label'];
                $prepared['url'] = Fields::Href($block['url'], $request->base);
                break;
        }
        return $prepared;
    }

    /** The most articles a category shows in a Contents tree. */
    private const CONTENTS_MAX = 300;

    /**
     * Every category, in order, for a "categories" field's checkboxes: slug, name, and whether it's a sub-category.
     *
     * @return array<int, array{slug: string, name: string, sub: bool}>
     */
    public function CategoryChoices(): array
    {
        $choices = [];
        foreach ($this->categories?->Tree() ?? [] as $top)
        {
            $choices[] = ['slug' => $top['slug'], 'name' => $top['name'], 'sub' => false];
            foreach ($top['children'] as $child)
                $choices[] = ['slug' => $child['slug'], 'name' => $child['name'], 'sub' => true];
        }
        return $choices;
    }

    /** A "categories" setting for templates: the chosen categories that exist, each with name, slug and url. */
    private function CategoriesBySlug(array $slugs, Request $request): array
    {
        $list = [];
        foreach ($slugs as $slug)
            if (is_string($slug) && ($category = $this->categories?->FindBySlug($slug)) !== null)
                $list[] = ['name' => $category['name'], 'slug' => $category['slug'], 'url' => Present::CategoryUrl($category['slug'], $request)];
        return $list;
    }

    /**
     * The Contents block: categories as branches with their published articles as leaves (in each category's own order),
     * the branch holding this page open and the page marked. With $slugs, only those categories: a top-level one shows
     * its own articles first (as `articles`, when it's the only one) then its sub-categories as branches.
     *
     * @return array{0: array, 1: array} branches, and loose articles to list before them
     */
    private function ContentsTree(Request $request, array $slugs, bool $allOpen): array
    {
        if ($this->categories === null)
            return [[], []];
        $here = $request->Url($request->route);
        $leaves = function (array $category) use ($request, $here): array {
            if ($category['published'] === 0)
                return [];
            $list = [];
            foreach ($this->articles->Published(1, self::CONTENTS_MAX, [$category['id']], $category['sort']) as $row)
            {
                $article = Present::Article($row, $request);
                $list[] = ['label' => $article['title'], 'url' => $article['url'], 'current' => $article['url'] === $here, 'active' => $article['url'] === $here];
            }
            return $list;
        };
        $branch = function (array $category, bool $withChildren) use ($request, $here, $allOpen, $leaves, &$branch): ?array {
            $children = [];
            if ($withChildren)
                foreach ($this->categories->Children($category['id']) as $child)
                    if (($node = $branch($child, false)) !== null)
                        $children[] = $node;
            $articles = $leaves($category);
            if ($articles === [] && $children === [])
                return null;
            $url = Present::CategoryUrl($category['slug'], $request);
            $holdsHere = $url === $here || in_array(true, array_column($articles, 'current'), true) || in_array(true, array_column($children, 'open'), true);
            return ['label' => $category['name'], 'url' => $url, 'current' => $url === $here, 'active' => $holdsHere,
                'open' => $allOpen || $holdsHere, 'articles' => $articles, 'children' => $children, 'count' => count($articles)];
        };

        $chosen = [];
        foreach ($slugs as $slug)
            if (is_string($slug) && ($category = $this->categories->FindBySlug($slug)) !== null)
                $chosen[$category['id']] = $category;
        if ($chosen === [])
        {
            // Every category; a site with one top-level category (a single guide) reads like it was chosen.
            $tops = array_values(array_filter($this->categories->Children(null), fn(array $c) => $c['published'] > 0
                || array_sum(array_column($this->categories->Children($c['id']), 'published')) > 0));
            $chosen = count($tops) === 1 ? [$tops[0]['id'] => $tops[0]] : $this->categories->Children(null);
        }
        if (count($chosen) === 1)
        {
            // One category: its articles at the top level and its sub-categories as the branches, like a book.
            $only = reset($chosen);
            $branches = [];
            foreach ($this->categories->Children($only['id']) as $child)
                if (($node = $branch($child, false)) !== null)
                    $branches[] = $node;
            return [$branches, $leaves($only)];
        }

        $branches = [];
        foreach ($chosen as $category)
            if (($node = $branch($category, $category['parent_id'] === null)) !== null)
                $branches[] = $node;
        return [$branches, []];
    }

    /**
     * The categories for the Categories block: label, url, count (published, its sub-categories' included), active,
     * children.
     */
    private function CategoryLinks(Request $request, bool $empty): array
    {
        $here = $request->Url($request->route);
        $link = fn(array $c, int $count) => ['label' => $c['name'], 'url' => Present::CategoryUrl($c['slug'], $request), 'count' => $count,
            'active' => Present::CategoryUrl($c['slug'], $request) === $here, 'current' => Present::CategoryUrl($c['slug'], $request) === $here, 'children' => []];
        $links = [];
        foreach ($this->categories?->Tree() ?? [] as $top)
        {
            $item = $link($top, $top['published'] + array_sum(array_column($top['children'], 'published')));
            foreach ($top['children'] as $child)
                if ($empty || $child['published'] > 0)
                    $item['children'][] = $link($child, $child['published']);
            if ($empty || $item['count'] > 0)
                $links[] = $item;
        }
        return $links;
    }

    /** @return array<int, array{label: string, url: string, active: bool}> */
    private function Links(string $text, Request $request): array
    {
        $here = $request->Url($request->route);
        return array_map(function (array $link) use ($request, $here) {
            $url = Fields::Href($link['url'], $request->base);
            return ['label' => $link['label'], 'url' => $url, 'active' => $url === $here, 'date' => '', 'datetime' => ''];
        }, Fields::ParseLinks($text));
    }

    /** @return array{url: string, alt: string, width: ?int, height: ?int}|null */
    private function Image(int $id, Request $request): ?array
    {
        if ($id <= 0)
            return null;
        $row = $this->media->Find($id);
        if ($row === null || !str_starts_with($row['mime'], 'image/'))
            return null;
        return ['url' => Present::UploadUrl($row['path'], $request), 'alt' => $row['alt'], 'width' => $row['width'] === null ? null : (int)$row['width'], 'height' => $row['height'] === null ? null : (int)$row['height']]
            + Present::Sizes($row['path'], $row['variants'] ?? null, $row['width'] === null ? null : (int)$row['width'], $request);
    }

    // endregion
}
