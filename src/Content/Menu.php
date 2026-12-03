<?php

namespace Xepress\Content;

use Xepress\Security\Visibility;
use Xepress\Http\Request;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Theme\Fields;

/**
 * The site menu (Admin → Pages → Menu), kept as JSON in the setting "menu": a list of items, each with up to one level
 * of children:
 *
 *   { "id": "a1b2c3d4", "kind": "home" | "page" | "category" | "link", "label": "...", "page": 12, "category": 3,
 *     "url": "https://...", "children": [...] }
 *
 * Home links to the front page; a page item follows its page (renamed, moved) and disappears while the page is a
 * draft or deleted; a category item links to the category's page and disappears when it's deleted; a link goes
 * anywhere safe. Never saved = just Home.
 */
final class Menu
{
    public const KINDS = ['home', 'page', 'category', 'link'];
    public const MAX_ITEMS = 40;
    /** Who an item shows to, besides who may see what it links to: '' everyone who may, 'visitors' only people not signed in, or a level (Visibility). */
    public const SHOW = ['' => 'Everyone', 'visitors' => 'Only visitors (not signed in)'];

    private ?Visibility $viewer = null;

    /** From now on, Links() leaves out what $viewer may not see, and items not meant for them. */
    public function For(Visibility $viewer): self
    {
        $this->viewer = $viewer;
        return $this;
    }

    /** The choices for an item's "Show to". @return array<string, string> */
    public static function ShowOptions(): array
    {
        $options = self::SHOW;
        foreach (Visibility::LEVELS as $level => $label)
            if ($level !== Visibility::PUBLIC)
                $options[$level] = 'Only ' . lcfirst($label);
        return $options;
    }

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly PageRepository $pages,
        private readonly ?CategoryRepository $categories = null,
    ) {}

    /** The menu as stored (cleaned): what the admin edits. */
    public function Items(): array
    {
        $saved = json_decode($this->settings->Get('menu') ?: 'null', true);
        return is_array($saved) ? self::Clean($saved) : [['id' => 'home0000', 'kind' => 'home', 'label' => 'Home', 'page' => 0, 'category' => 0, 'url' => '', 'show' => '', 'children' => []]];
    }

    public function Save(mixed $items): void
    {
        $this->settings->Save(['menu' => json_encode(self::Clean($items), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    /** True when a page has an item in the menu (at any level). */
    public function Has(int $pageId): bool
    {
        foreach ($this->Items() as $item)
            foreach ([$item, ...$item['children']] as $entry)
                if ($entry['kind'] === 'page' && $entry['page'] === $pageId)
                    return true;
        return false;
    }

    /** Adds a page at the end of the menu, or takes it out (wherever it is). */
    public function SetPage(int $pageId, bool $inMenu, string $label = ''): void
    {
        $items = $this->Items();
        if ($inMenu && !$this->Has($pageId))
            $items[] = ['id' => bin2hex(random_bytes(4)), 'kind' => 'page', 'label' => $label, 'page' => $pageId, 'category' => 0, 'url' => '', 'show' => '', 'children' => []];
        if (!$inMenu)
        {
            $keep = fn(array $item) => !($item['kind'] === 'page' && $item['page'] === $pageId);
            $items = array_values(array_filter($items, $keep));
            foreach ($items as &$item)
                $item['children'] = array_values(array_filter($item['children'], $keep));
            unset($item);
        }
        $this->Save($items);
    }

    /**
     * The menu ready for templates: label, url, active (this page, or a child of it), children. Pages that aren't
     * published are left out.
     *
     * @return array<int, array{label: string, url: string, active: bool, current: bool, children: array}>
     */
    public function Links(Request $request, ?int $frontPage): array
    {
        $published = [];
        foreach ($this->pages->Published() as $page)
            $published[(int)$page['id']] = $page;
        $here = $request->Url($request->route);

        $link = function (array $item) use ($published, $request, $here, $frontPage): ?array {
            if ($this->viewer !== null && $item['show'] !== '')
            {
                if ($item['show'] === 'visitors' ? !$this->viewer->IsVisitor() : !$this->viewer->Sees($item['show']))
                    return null;
            }
            switch ($item['kind'])
            {
                case 'home':
                    $url = $request->Url('/');
                    $label = $item['label'] ?: 'Home';
                    break;
                case 'page':
                    $page = $published[$item['page']] ?? null;
                    if ($page === null)
                        return null;
                    $url = (int)$page['id'] === $frontPage ? $request->Url('/') : $request->Url('/' . rawurlencode($page['slug']));
                    $label = $item['label'] ?: $page['title'];
                    break;
                case 'category':
                    $category = $this->categories?->Find($item['category']);
                    if ($category === null)
                        return null;
                    $url = $request->Url('/category/' . rawurlencode($category['slug']));
                    $label = $item['label'] ?: $category['name'];
                    break;
                default:
                    $url = Fields::Href($item['url'], $request->base);
                    $label = $item['label'] ?: $item['url'];
            }
            return ['label' => $label, 'url' => $url, 'current' => $url === $here, 'active' => $url === $here, 'children' => []];
        };

        $links = [];
        foreach ($this->Items() as $item)
        {
            $top = $link($item);
            if ($top === null)
                continue;
            foreach ($item['children'] as $child)
                if (($sub = $link($child)) !== null)
                    $top['children'][] = $sub;
            $top['active'] = $top['current'] || in_array(true, array_column($top['children'], 'current'), true);
            $links[] = $top;
        }
        return $links;
    }

    /** Only known kinds, safe links, one level of children, at most MAX_ITEMS. */
    public static function Clean(mixed $items, bool $children = true): array
    {
        if (!is_array($items))
            return [];
        $clean = [];
        foreach (array_values($items) as $raw)
        {
            if (!is_array($raw) || !in_array($raw['kind'] ?? '', self::KINDS, true) || count($clean) >= self::MAX_ITEMS)
                continue;
            $item = [
                'id' => is_string($raw['id'] ?? null) && preg_match('/^[a-z0-9]{4,16}$/', $raw['id']) ? $raw['id'] : bin2hex(random_bytes(4)),
                'kind' => $raw['kind'],
                'label' => mb_substr(trim(preg_replace('/\s+/', ' ', (string)($raw['label'] ?? ''))), 0, 80),
                'page' => $raw['kind'] === 'page' ? max(0, (int)($raw['page'] ?? 0)) : 0,
                'category' => $raw['kind'] === 'category' ? max(0, (int)($raw['category'] ?? 0)) : 0,
                'url' => '',
                'show' => is_string($raw['show'] ?? null) && isset(self::ShowOptions()[$raw['show']]) ? $raw['show'] : '',
                'children' => [],
            ];
            if ($raw['kind'] === 'link')
            {
                $url = trim((string)($raw['url'] ?? ''));
                if (!Fields::SafeUrl($url))
                    continue;
                $item['url'] = $url;
            }
            if (($raw['kind'] === 'page' && $item['page'] === 0) || ($raw['kind'] === 'category' && $item['category'] === 0))
                continue;
            if ($children)
                $item['children'] = self::Clean($raw['children'] ?? [], false);
            $clean[] = $item;
        }
        return $clean;
    }
}
