<?php

namespace Xepress\Plugin;

use Xepress\Config;
use Xepress\Http\Request;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Roles;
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
    private ?Store $store = null;

    /** What plugins hear about (On): name => what the listener gets. */
    public const EVENTS = [
        'user.deleted' => 'int $userId, ?int $heirId (who got their articles)',
        'user.banned' => 'int $userId, ?string $until (UTC "Y-m-d H:i:s", null = for good)',
        'user.unbanned' => 'int $userId',
        'user.joined' => 'int $userId',
        'report.created' => 'int $reportId, string $kind ("comment", "user", "article", "page" or "<plugin>/<type>"), string $id',
        'report.closed' => 'string $kind, string $id, string $status ("resolved" or "dismissed"), string $outcome (what was done, in words)',
    ];

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Registry $registry,
        private readonly SettingsRepository $settings,
        private readonly Config $config,
        private readonly Request $request,
        private readonly ?array $user,
        private readonly \Closure $rebuild,
        private readonly ?UserRepository $users = null,
        /** fn(string $kind, string $id, string $reason, string $note): ?int (Controller\ReportsController::File) */
        private readonly ?\Closure $reports = null,
        private readonly ?\Xepress\Repository\MediaRepository $media = null,
        private readonly ?\Xepress\Security\CodeGate $gate = null,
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

    // endregion

    // region People: the site's accounts, for plugins that build on them (a forum, a members' area...)

    /**
     * The signed-in person, or null for visitors: their public profile (see Profile()) plus their role. Never their
     * email or anything to do with their password. Anyone can make an account, so check Can() before doing anything
     * only staff should. Banned people are signed out, so they're null here.
     */
    public function User(): ?array
    {
        return $this->user === null ? null : $this->Profile($this->user);
    }

    /** True when the signed-in person's role may do $what (src/Security/Roles.php CAN: 'site', 'articles.all' ...). */
    public function Can(string $what): bool
    {
        return Roles::Can($this->user, $what);
    }

    /**
     * Public profiles of these accounts (say, the authors of a page of forum posts), by id. Ids that don't exist
     * (deleted accounts) are missing from the result: show them as "a former member".
     *
     * @param int[] $ids
     * @return array<int, array> id => profile
     */
    public function Users(array $ids): array
    {
        return array_map(fn(array $row) => $this->Profile($row), $this->users?->Profiles($ids) ?? []);
    }

    /** One account's public profile by its address name (the slug in /author/<slug>), or null. */
    public function UserBySlug(string $slug): ?array
    {
        $row = $this->users?->FindBySlug($slug);
        return $row === null ? null : $this->Profile($row);
    }

    /**
     * What anyone may know about an account: id, name, slug, role (and its label), whether they're staff (any role)
     * or banned, bio, website, avatar (a URL or null), initials (for a placeholder avatar), joined (UTC), and
     * authorPage (their public page, for authors and up, else null).
     */
    private function Profile(array $row): array
    {
        $role = $row['role'] ?? Roles::MEMBER;
        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'slug' => $row['slug'] ?? '',
            'role' => $role,
            'roleLabel' => Roles::Label($role),
            'staff' => $role !== Roles::MEMBER,
            'banned' => ($row['status'] ?? 'active') === UserRepository::BANNED,
            'bio' => $row['bio'] ?? '',
            'website' => $row['website'] ?? '',
            'avatar' => \Xepress\Controller\AccountController::AvatarUrl($row, $this->request),
            'initials' => \Xepress\Controller\AccountController::Initials($row['name']),
            'joined' => $row['created_at'] ?? null,
            'authorPage' => Roles::Can($row, 'author.page') && ($row['slug'] ?? '') !== '' ? $this->request->Url('/author/' . rawurlencode($row['slug'])) : null,
        ];
    }

    /**
     * Listens for something happening to accounts (EVENTS): $api->On('user.deleted', fn(int $id) => ...) to remove
     * or anonymise what the plugin kept about them. A listener that throws is logged and skipped.
     */
    public function On(string $event, callable $listener): self
    {
        if (!isset(self::EVENTS[$event]))
            throw new PluginException("{$this->info->slug}: there's no event \"$event\" (there are: " . implode(', ', array_keys(self::EVENTS)) . ').');
        $this->registry->events[$event][] = $listener;
        return $this;
    }

    /**
     * The plugin's own database (a SQLite file of its own, kept when it's switched off, removed when it's deleted):
     * make tables with Database()->Migrate([1 => 'CREATE TABLE ...']), then All/One/Value/Run/Insert/Transaction.
     */
    public function Database(): Store
    {
        return $this->store ??= new Store(Store::FileFor($this->config->storage, $this->info->slug), $this->info->slug);
    }

    // endregion

    // region Reports: people report things, moderators deal with them

    /**
     * Lets people report one kind of your plugin's things (forum posts, say) with the site's own reports: they're
     * listed in Admin → Reports with everything else, for the people whose role deals with reports.
     *
     *  - $type: a short name (a-z, 0-9, dashes); the kind is "<your slug>/<type>".
     *  - $describe(string $id, Api $api): what the thing is, for the person reporting and the moderators:
     *    ['title' => 'Ada: “first line…” in General', 'url' => $api->Url('/p/forum/post/12'), 'owner' => $userId|null],
     *    or null when there's no such thing, or the person reporting can't see it ($api->User() is them).
     *  - $actions: what moderators can do to it from the report: key => [label, fn(string $id, Api $api): void], e.g.
     *    ['hide' => ['Hide the post', fn($id) => ...]]. Running one closes the thing's reports as resolved.
     *
     * Send people to ReportUrl($type, $id) (a form), or call Report() from your own form. You hear about reports with
     * On('report.created') and On('report.closed').
     */
    public function Reportable(string $type, string $label, callable $describe, array $actions = []): self
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,29}$/', $type))
            throw new PluginException("{$this->info->slug}: report types are lower-case letters, digits and dashes (\"$type\").");
        $clean = [];
        foreach ($actions as $key => $action)
        {
            if (!is_string($key) || !preg_match('/^[a-z0-9-]{1,30}$/', $key) || !is_array($action) || !is_string($action[0] ?? null) || !is_callable($action[1] ?? null))
                throw new PluginException("{$this->info->slug}: a report action is key => [label, callable] (\"$key\").");
            $run = $action[1];
            $clean[$key] = ['label' => mb_substr($action[0], 0, 60), 'run' => fn(string $id) => $run($id, $this)];
        }
        $this->registry->reportables["{$this->info->slug}/$type"] = [
            'slug' => $this->info->slug, 'type' => $type, 'label' => mb_substr($label, 0, 40),
            'describe' => fn(string $id) => $describe($id, $this), 'actions' => $clean,
        ];
        return $this;
    }

    /** The site's report form for one of your things (people who aren't signed in are asked to first). */
    public function ReportUrl(string $type, string $id): string
    {
        return $this->request->Url('/report') . '?kind=' . rawurlencode("{$this->info->slug}/$type") . '&id=' . rawurlencode($id);
    }

    /**
     * Files a report from the signed-in person (your own form): $reason one of Reports::REASONS' keys (spam, abuse,
     * hate, sexual, illegal, false, other). Returns false when nobody's signed in, the thing doesn't exist (your
     * describe says so), it's their own, or they've sent too many reports lately.
     */
    public function Report(string $type, string $id, string $reason, string $note = ''): bool
    {
        if ($this->reports === null)
            return false;
        return ($this->reports)("{$this->info->slug}/$type", $id, $reason, $note) !== null;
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
     * signing in: check $api->Can('site') (or another permission) for staff-only things. Webhooks from shops and other services land here.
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

    /**
     * An image from the media library by id (what an `image` field holds): url, alt, width, height and the smaller
     * copies (thumb, medium, srcset for <img srcset>). Null = not an image, or deleted.
     */
    public function Media(int $id): ?array
    {
        $row = $id > 0 ? $this->media?->Find($id) : null;
        if ($row === null || ($row['deleted_at'] ?? null) !== null || !str_starts_with((string)($row['mime'] ?? $row['type'] ?? ''), 'image/'))
            return null;
        $sizes = \Xepress\View\Present::Sizes((string)$row['path'], $row['variants'] ?? null, isset($row['width']) ? (int)$row['width'] : null, $this->request);
        return ['id' => (int)$row['id'], 'url' => \Xepress\View\Present::UploadUrl((string)$row['path'], $this->request), 'alt' => (string)($row['alt'] ?? ''),
            'width' => isset($row['width']) ? (int)$row['width'] : null, 'height' => isset($row['height']) ? (int)$row['height'] : null,
            'thumb' => $sizes['thumb'], 'medium' => $sizes['medium'], 'srcset' => $sizes['srcset']];
    }

    /**
     * Before saving HTML or JavaScript an owner typed that visitors' browsers will run (an ad network's code, an
     * embed): the same door as theme code. Null = go ahead (then log it with AdminLog); else why not, to show. The
     * server may forbid it ('theme_code' => false), and the person must have confirmed their password in the last
     * 15 minutes, or send it as a `password` field in the same POST.
     */
    public function CheckCode(string $what): ?string
    {
        if ($this->gate === null)
            return 'Code can\'t be changed here.';
        $refused = $this->gate->Check($this->request, "{$this->info->slug}: $what");
        return $refused === null ? null : $refused['message'];
    }

    /** Whether code changes would need the password now (to ask for it in your form up front). */
    public function CodeNeedsPassword(): bool
    {
        return $this->gate === null || !$this->gate->Ready();
    }

    /** A line in the admin log (Admin → Tools), as this plugin and the signed-in person: what was changed. */
    public function AdminLog(string $detail): void
    {
        $this->gate?->Log($this->request, 'plugin.change', $this->info->slug, mb_substr($detail, 0, 500));
    }

    /** True when this request comes from a robot, a link preview or a prefetch, not a person (don't count it). */
    public function Robot(): bool
    {
        return \Xepress\Analytics\Analytics::Robot($this->request);
    }

    /** True while the admin draws a preview (the editor's components): don't count views then. */
    public function Previewing(): bool
    {
        return str_starts_with($this->request->route, '/admin');
    }

    /** Writes to the server's error log, marked with the plugin's name. */
    public function Log(string $message): void
    {
        error_log("xepress plugin {$this->info->slug}: $message");
    }

    // endregion
}
