<?php

namespace Xepress\Plugin;

use Xepress\Config;
use Xepress\Http\Request;
use Xepress\Repository\SettingsRepository;
use Xepress\Theme\Fields;

/**
 * What a plugin can do: everything here is meant for plugins, and nothing here hands out passwords, sessions, the
 * database connection or the site's configuration. (A plugin's PHP runs with the server's rights, so this is a
 * contract, not a sandbox: see docs/PLUGINS.md, "Security".)
 *
 * One Api per plugin per request, given to Plugin::Register().
 */
final class Api
{
    private ?Http $http = null;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Registry $registry,
        private readonly SettingsRepository $settings,
        private readonly Config $config,
        private readonly Request $request,
        private readonly ?array $user,
        private readonly \Closure $rebuild,
    ) {}

    // region About the plugin and the site

    public function Slug(): string
    {
        return $this->info->slug;
    }

    public function Name(): string
    {
        return $this->info->name;
    }

    /** The site's address for a path: Url('/') is the front page, Url('/p/' . $api->Slug() . '/feed') a route of yours. */
    public function Url(string $path = '/'): string
    {
        return $this->request->Url($path);
    }

    /** The address of a file in the plugin's assets/ folder. */
    public function AssetUrl(string $path): string
    {
        return $this->request->Url("/plugin/{$this->info->slug}/" . Plugins::AssetVersion($this->info) . '/' . ltrim($path, '/'));
    }

    /** The address of one of the plugin's admin pages ('' = its main page, 'settings' = its settings). */
    public function AdminUrl(string $page = ''): string
    {
        return $this->request->Url("/admin/plugins/{$this->info->slug}" . ($page === '' ? '' : "/$page"));
    }

    /** The signed-in owner (name and email only), or null for visitors. */
    public function User(): ?array
    {
        return $this->user === null ? null : ['name' => $this->user['name'], 'email' => $this->user['email']];
    }

    // endregion

    // region Components: things owners place in articles, pages and theme regions

    /**
     * A component owners can put in an article or a page (the editor's "Component" button) and in any theme region
     * (Appearance → Layout). It's drawn by components/<name>.html in the plugin, a phpxe template, with:
     *   - each field's value ({zone}, {label} ...), checked like theme settings (Fields::TYPES),
     *   - whatever $data returns for those values (fn(array $values, Api $api): array), e.g. {time},
     *   - {id}: a unique id for this copy on the page, {plugin}: assets (URL of assets/), slug.
     *
     * @param array<int, array> $fields field definitions: key, label, type, default, help, options...
     */
    public function Component(string $name, string $label, array $fields = [], ?callable $data = null, string $description = '', string $icon = '🧩'): self
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $name))
            throw new PluginException("{$this->info->slug}: component names are lower-case letters, digits and dashes (\"$name\").");
        if (!is_file("{$this->info->directory}/components/$name.html"))
            throw new PluginException("{$this->info->slug}: the component \"$name\" needs components/$name.html.");
        $key = "{$this->info->slug}/$name";
        $this->registry->components[$key] = [
            'key' => $key,
            'slug' => $this->info->slug,
            'name' => $name,
            'template' => $this->info->Prefix() . $name,
            'label' => mb_substr($label, 0, 60),
            'description' => mb_substr($description, 0, 200),
            'icon' => mb_substr($icon, 0, 4),
            'fields' => array_map(fn(array $f) => $this->Field($f, "{$this->info->slug} component $name"), $fields),
            'data' => $data === null ? null : fn(array $values) => $data($values, $this),
        ];
        return $this;
    }

    // endregion

    // region Settings and storage

    /** The plugin's settings, shown as a form at Admin → Plugins → (plugin) → Settings. Same field types as themes. */
    public function Settings(array $fields): self
    {
        $this->registry->settings[$this->info->slug] = array_map(fn(array $f) => $this->Field($f, "{$this->info->slug} settings"), $fields);
        return $this;
    }

    /** A field definition, with the types themes have but plugins don't (categories: site data plugins never read). */
    private function Field(array $raw, string $where): array
    {
        $field = Fields::Define($raw, $where);
        if ($field['type'] === 'categories')
            throw new PluginException("$where ({$field['key']}): the \"categories\" type is for themes only.");
        return $field;
    }

    /** A setting's value (or its default). */
    public function Setting(string $key): mixed
    {
        $values = self::Values($this->settings, $this->info->slug, $this->registry->settings[$this->info->slug] ?? []);
        return $values[$key] ?? null;
    }

    /** @return array<string, mixed> every setting of a plugin, cleaned, with defaults */
    public static function Values(SettingsRepository $settings, string $slug, array $fields): array
    {
        $saved = json_decode($settings->Get("plugin.$slug.settings") ?: '[]', true);
        $values = [];
        foreach ($fields as $field)
            $values[$field['key']] = is_array($saved) && array_key_exists($field['key'], $saved) ? Fields::Clean($field, $saved[$field['key']]) : $field['default'];
        return $values;
    }

    /** Something the plugin keeps (any JSON value), by name. */
    public function Get(string $key, mixed $default = null): mixed
    {
        $value = $this->settings->Get("plugin.{$this->info->slug}.data." . self::Key($key));
        return $value === '' ? $default : json_decode($value, true);
    }

    public function Set(string $key, mixed $value): void
    {
        $this->settings->Save(["plugin.{$this->info->slug}.data." . self::Key($key) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    private static function Key(string $key): string
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $key))
            throw new PluginException('Storage keys are letters, digits, dots, dashes and underscores (up to 60).');
        return $key;
    }

    // endregion

    // region The admin, routes, assets, filters

    /**
     * An admin page at Admin → Plugins → (plugin): $view is a template in the plugin's admin/ folder (use
     * <admin-layout> and the Bulma components, like xepress's own screens), $handler(Request, Api) returns its
     * variables (or a Response). $page '' is the main page; others are /admin/plugins/<slug>/<page>. POSTs are
     * checked for the CSRF token before your handler runs; put <csrf-field /> in your forms.
     */
    public function AdminPage(string $title, string $view, ?callable $handler = null, string $page = ''): self
    {
        if ($page !== '' && (!preg_match('/^[a-z0-9-]{1,40}$/', $page) || in_array($page, ['settings', 'enable', 'disable', 'delete'], true)))
            throw new PluginException("{$this->info->slug}: admin page names are lower-case letters, digits and dashes, and not settings/enable/disable/delete.");
        if (!is_file("{$this->info->directory}/admin/$view.html"))
            throw new PluginException("{$this->info->slug}: the admin page needs admin/$view.html.");
        $this->registry->adminPages[$this->info->slug][$page] = ['title' => mb_substr($title, 0, 60), 'view' => $view, 'handler' => $handler];
        return $this;
    }

    /**
     * A public address of the plugin: /p/<slug>/<path> (path may contain {name} parts). $handler(Request, array
     * $params, Api) returns a Response, an array (sent as JSON) or a string (sent as HTML). Visitors reach it without
     * signing in: check $api->User() for owner-only things. Webhooks from shops and other services land here.
     */
    public function Route(string $method, string $path, callable $handler): self
    {
        $this->registry->routes[] = ['method' => strtoupper($method), 'slug' => $this->info->slug, 'path' => '/' . trim($path, '/'), 'handler' => fn(Request $r, array $p) => $handler($r, $p, $this)];
        return $this;
    }

    /** A stylesheet or script from assets/ on every page of the site. */
    public function SiteAsset(string $path): self
    {
        $this->registry->assets['site'][] = [str_ends_with($path, '.css') ? 'css' : 'js', $this->AssetUrl($path)];
        return $this;
    }

    /**
     * A stylesheet or script from assets/ in the article and page editors: a script can add a toolbar button through
     * window.xepressEditor.addButton(...) (see docs/PLUGINS.md).
     */
    public function EditorAsset(string $path): self
    {
        $this->registry->assets['editor'][] = [str_ends_with($path, '.css') ? 'css' : 'js', $this->AssetUrl($path)];
        return $this;
    }

    /**
     * Changes something xepress shows. Filters: "content" (an article's or page's HTML, $context: type, id, url) and
     * "head" (extra HTML for every site page's <head>). $filter(mixed $value, array $context) returns the new value.
     */
    public function Filter(string $name, callable $filter): self
    {
        $this->registry->filters[$name][] = $filter;
        return $this;
    }

    // endregion

    // region Services

    /** An HTTP client for third-party APIs (with a cache for GETs). */
    public function Http(): Http
    {
        return $this->http ??= new Http($this->config->storage . '/cache/http', 'xepress/' . Config::VERSION . " ({$this->info->slug})");
    }

    /**
     * Markup you built yourself, to print as-is in a template (values are escaped otherwise). Escape everything that
     * came from outside (htmlspecialchars) before putting it in.
     */
    public function Html(string $html): \Acidtumbleweed\Phpxe\Assembly\Variable\Variables\HtmlVariable
    {
        return new \Acidtumbleweed\Phpxe\Assembly\Variable\Variables\HtmlVariable($html);
    }

    /** Rebuilds the themes and the plugin's admin pages with the admin compiler (after changing templates). */
    public function Rebuild(): array
    {
        return ($this->rebuild)();
    }

    /** Writes to the server's error log, marked with the plugin's name. */
    public function Log(string $message): void
    {
        error_log("xepress plugin {$this->info->slug}: $message");
    }

    // endregion
}
