<?php

namespace Xepress\Theme;

/**
 * The blocks a site owner arranges in a theme's regions (Admin → Appearance → Layout). Every block has a type, an id,
 * where it shows (everywhere, the front page, articles) and the type's fields.
 *
 * Templates draw blocks with the core <region blocks="{layout[sidebar]}" /> component (views/site-components), which
 * a theme can replace by shipping overrides/region.html or overrides/block.html.
 */
final class Blocks
{
    public const SHOW = ['everywhere' => 'Every page', 'home' => 'Front page only', 'article' => 'Articles only', 'page' => 'Pages only', 'not-home' => 'Every page but the front page'];

    /** @var array<string, array> Block types from enabled plugins' components (set on every request by App). */
    private static array $pluginTypes = [];

    /** Turns the enabled plugins' components into block types, "p-<slug>-<name>". */
    public static function SetPluginComponents(array $components): void
    {
        self::$pluginTypes = [];
        foreach ($components as $component)
            self::$pluginTypes['p-' . str_replace('/', '-', $component['key'])] = [
                'label' => $component['label'], 'icon' => $component['icon'],
                'description' => $component['description'] ?: 'From a plugin.', 'fields' => $component['fields'],
                'component' => $component['key'],
            ];
    }

    /** @return array<string, array{label: string, icon: string, description: string, fields: array<int, array>, component?: string}> */
    public static function Types(): array
    {
        return self::CoreTypes() + self::$pluginTypes;
    }

    private static function CoreTypes(): array
    {
        static $types = null;
        if ($types !== null)
            return $types;

        $title = ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'help' => 'Optional heading above the block.'];
        $raw = [
            'text' => ['Text', '¶', 'A heading and some text: an introduction, an "about me", a notice.', [
                $title,
                ['key' => 'body', 'label' => 'Text', 'type' => 'html', 'help' => 'HTML is allowed (links, bold, lists...); it is cleaned like articles.'],
            ]],
            'menu' => ['Site menu', '🧭', 'The site\'s menu (Admin → Pages → Menu): home, pages and links, with sub-menus.', [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'help' => 'Optional heading above the menu.'],
                ['key' => 'style', 'label' => 'Show as', 'type' => 'select', 'options' => ['inline' => 'A row (sub-menus drop down)', 'list' => 'A list (sub-menus indented)']],
            ]],
            'links' => ['Links', '☰', 'A list of links of your own: profiles, other sites.', [
                $title,
                ['key' => 'links', 'label' => 'Links', 'type' => 'links', 'default' => "Home | /", 'help' => 'One per line: Label | URL. Use /path for pages on this site.'],
                ['key' => 'style', 'label' => 'Show as', 'type' => 'select', 'options' => ['list' => 'A list', 'inline' => 'A row', 'buttons' => 'Buttons']],
            ]],
            'recent' => ['Recent articles', '🕑', 'The newest published articles.', [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'default' => 'Recent articles'],
                ['key' => 'count', 'label' => 'How many', 'type' => 'number', 'min' => 1, 'max' => 10, 'default' => 5],
                ['key' => 'dates', 'label' => 'Show dates', 'type' => 'toggle', 'default' => true],
            ]],
            'categories' => ['Categories', '🗂', 'Every article category with a link to its page, sub-categories under their category.', [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'default' => 'Categories'],
                ['key' => 'counts', 'label' => 'Show how many articles', 'type' => 'toggle', 'default' => true],
                ['key' => 'empty', 'label' => 'Show empty categories', 'type' => 'toggle', 'help' => 'Categories with nothing published yet.'],
            ]],
            'contents' => ['Contents tree', '📑', 'Documentation-style contents: categories as folding branches with their articles inside, the page you\'re on opened and marked.', [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'default' => 'Contents'],
                ['key' => 'categories', 'label' => 'Categories', 'type' => 'categories', 'help' => 'Which categories to show. None ticked = every category. Tick just one to show its articles, then its sub-categories as chapters.'],
                ['key' => 'open', 'label' => 'Open every branch', 'type' => 'toggle', 'help' => 'Otherwise only the branch with the page you\'re on starts open.'],
            ]],
            'image' => ['Image', '🖼', 'A picture or banner from the media library, with an optional link.', [
                ['key' => 'image', 'label' => 'Image', 'type' => 'image'],
                ['key' => 'caption', 'label' => 'Caption', 'type' => 'text'],
                ['key' => 'link', 'label' => 'Link', 'type' => 'url', 'help' => 'Optional: where a click on the image goes.'],
                ['key' => 'wide', 'label' => 'Full width', 'type' => 'toggle', 'help' => 'Stretch across the region.'],
            ]],
            'account' => ['Account', '👤', 'Sign in and Join for visitors; for people signed in, their name with a menu (dashboard, write, their account, sign out).', [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'help' => 'Optional heading above it (handy in a sidebar).'],
                ['key' => 'style', 'label' => 'Show as', 'type' => 'select', 'options' => ['menu' => 'A menu under their name', 'links' => 'A row of links']],
                ['key' => 'join', 'label' => 'Show Join', 'type' => 'toggle', 'default' => true, 'help' => 'Only while the site takes new accounts (Settings → People).'],
                ['key' => 'signin', 'label' => 'Sign in label', 'type' => 'text', 'default' => 'Sign in'],
                ['key' => 'join_label', 'label' => 'Join label', 'type' => 'text', 'default' => 'Join'],
            ]],
            'button' => ['Call to action', '➜', 'A short pitch with a button: subscribe, contact, buy the book.', [
                $title,
                ['key' => 'text', 'label' => 'Text', 'type' => 'textarea'],
                ['key' => 'label', 'label' => 'Button label', 'type' => 'text', 'default' => 'Learn more'],
                ['key' => 'url', 'label' => 'Button link', 'type' => 'url', 'default' => '/'],
            ]],
        ];

        $types = [];
        foreach ($raw as $type => [$label, $icon, $description, $fields])
        {
            $types[$type] = [
                'label' => $label,
                'icon' => $icon,
                'description' => $description,
                'fields' => array_map(fn(array $f) => Fields::Define($f, "block $type"), $fields),
            ];
        }
        return $types;
    }

    /**
     * Checks a layout ({region: [block, ...]}) against the regions a theme has, cleaning every field.
     * Unknown regions and block types are dropped.
     *
     * @param array<string, mixed> $layout
     * @param array<string, array> $regions The theme's regions.
     * @return array<string, array<int, array>>
     */
    public static function CleanLayout(mixed $layout, array $regions): array
    {
        $clean = array_fill_keys(array_keys($regions), []);
        if (!is_array($layout))
            return $clean;
        $types = self::Types();
        $ids = [];
        foreach ($layout as $region => $blocks)
        {
            if (!isset($clean[$region]) || !is_array($blocks))
                continue;
            foreach (array_slice(array_values($blocks), 0, 40) as $block)
            {
                if (!is_array($block) || !isset($types[$block['type'] ?? '']))
                    continue;
                $type = $block['type'];
                $id = is_string($block['id'] ?? null) && preg_match('/^[a-z0-9]{4,16}$/', $block['id']) && !isset($ids[$block['id']])
                    ? $block['id'] : bin2hex(random_bytes(4));
                $ids[$id] = true;
                $out = ['id' => $id, 'type' => $type, 'show' => isset(self::SHOW[$block['show'] ?? '']) ? $block['show'] : 'everywhere'];
                foreach ($types[$type]['fields'] as $field)
                    $out[$field['key']] = Fields::Clean($field, $block[$field['key']] ?? null);
                $clean[$region][] = $out;
            }
        }
        return $clean;
    }

    /** Whether a block shows on a page ('home', 'article' or 'not-found'). */
    public static function ShowsOn(array $block, string $page): bool
    {
        return match ($block['show'] ?? 'everywhere')
        {
            'home' => $page === 'home',
            'article' => $page === 'article',
            'page' => $page === 'page',
            'not-home' => $page !== 'home',
            default => true,
        };
    }
}
