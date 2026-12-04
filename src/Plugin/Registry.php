<?php

namespace Xepress\Plugin;

/**
 * Everything the enabled plugins added during this request (they register on every request): components, admin
 * pages, public routes, settings, scripts and styles, content filters.
 */
final class Registry
{
    /** @var array<string, array> "slug/name" => component (see Api::Component) */
    public array $components = [];
    /** @var array<string, array<string, array>> slug => page => [title, view, handler] */
    public array $adminPages = [];
    /** @var array<int, array{method: string, slug: string, path: string, handler: callable}> */
    public array $routes = [];
    /** @var array<string, array<int, array>> slug => settings fields */
    public array $settings = [];
    /** @var array{site: array<int, array>, editor: array<int, array>} [type css|js, url] */
    public array $assets = ['site' => [], 'editor' => []];
    /** @var array<string, array<int, callable>> filter name => callables */
    public array $filters = [];
    /** @var array<string, array<int, callable>> event name => listeners (Api::On) */
    public array $events = [];
    /** @var array<string, array{slug: string, type: string, label: string, describe: callable, actions: array}> "slug/type" => what can be reported (Api::Reportable) */
    public array $reportables = [];
    /** @var array<string, string> slug => the top-level address it also answers at (Api::Address): "forum" = /forum/... */
    public array $addresses = [];
    /** @var array<int, array{slug: string, label: string, group: string, page: string}> links in the admin bar (Api::AdminMenu) */
    public array $adminMenu = [];
    /** @var array<string, PluginInfo> the plugins that registered */
    public array $plugins = [];

    /** @return array{key: string, slug: string, name: string, template: string, label: string, description: string, icon: string, fields: array, data: ?callable}|null */
    public function Component(string $key): ?array
    {
        return $this->components[$key] ?? null;
    }

    /** The plugin answering at a top-level address ("forum"), or null. */
    public function AtAddress(string $first): ?string
    {
        $slug = array_search($first, $this->addresses, true);
        return $slug === false ? null : $slug;
    }

    /** Runs a filter: each plugin's callable gets the value (and $context) and returns it changed. */
    public function Filter(string $name, mixed $value, array $context = []): mixed
    {
        foreach ($this->filters[$name] ?? [] as $filter)
        {
            try
            {
                $value = $filter($value, $context);
            }
            catch (\Throwable $e)
            {
                error_log("xepress: a plugin's \"$name\" filter failed: " . $e->getMessage());
            }
        }
        return $value;
    }

    /**
     * Tells the plugins that something happened ("user.deleted", "user.banned" ...). A listener that fails is logged
     * and skipped: it never stops what xepress was doing.
     */
    public function Fire(string $event, mixed ...$args): void
    {
        foreach ($this->events[$event] ?? [] as $listener)
        {
            try
            {
                $listener(...$args);
            }
            catch (\Throwable $e)
            {
                error_log("xepress: a plugin's \"$event\" listener failed: " . $e->getMessage());
            }
        }
    }

    /** The <link>/<script> tags of one place's assets ('site' or 'editor'). */
    public function AssetTags(string $where): string
    {
        $tags = '';
        foreach ($this->assets[$where] as [$type, $url])
        {
            $url = htmlspecialchars($url, ENT_QUOTES);
            $tags .= $type === 'css' ? "<link rel=\"stylesheet\" href=\"$url\">\n" : "<script src=\"$url\" defer></script>\n";
        }
        return $tags;
    }

    /** What the editors need to insert components: key, label, icon, description, fields. */
    public function EditorComponents(): array
    {
        return array_values(array_map(fn(array $c) => [
            'key' => $c['key'], 'label' => $c['label'], 'icon' => $c['icon'], 'description' => $c['description'],
            'plugin' => $this->plugins[$c['slug']]->name ?? $c['slug'], 'fields' => $c['fields'],
        ], $this->components));
    }
}
