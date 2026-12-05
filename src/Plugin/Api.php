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
        private readonly ?SiteServices $site = null,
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

    /**
     * The address of one of the plugin's own routes: /p/<slug><path>, or /<address><path> once the plugin claimed an
     * address with Address(). Link('/') is its front page; Link('/topic/12') a route registered as '/topic/{id}'.
     */
    public function Link(string $path = '/'): string
    {
        $base = isset($this->registry->addresses[$this->info->slug]) ? '/' . $this->registry->addresses[$this->info->slug] : "/p/{$this->info->slug}";
        $path = '/' . ltrim($path, '/');
        return $this->request->Url($path === '/' ? $base : $base . $path);
    }

    /**
     * Also answer at a top-level address the owner chose (usually a setting): Address('forum') makes /forum and
     * /forum/... reach the plugin's routes, like /p/<slug>/... always does, and Link() use it. Returns null when it
     * took, else why not (a name xepress uses, a page with that address, another plugin's; not a-z/0-9/dashes): show
     * that to the owner. Call it in Register(), every request; '' gives the address back.
     */
    public function Address(string $address): ?string
    {
        $address = strtolower(trim($address, " /"));
        unset($this->registry->addresses[$this->info->slug]);
        if ($address === '')
            return null;
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $address))
            return "“{$address}” isn't an address: use lower-case letters, digits and dashes.";
        if (in_array($address, \Xepress\Repository\PageRepository::RESERVED, true) || in_array($address, ['analytics', 'comments', 'plugin', 'go'], true))
            return "xepress uses /{$address} itself: choose another address.";
        if (($other = $this->registry->AtAddress($address)) !== null)
            return "The plugin “{$other}” already answers at /{$address}.";
        if ($this->site !== null && ($this->site->pageExists)($address))
            return "A page already has the address /{$address} (Admin → Pages): rename one of them.";
        $this->registry->addresses[$this->info->slug] = $address;
        return null;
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
     * The site's roles, highest first: slug => ['name' => 'Moderator', 'rank' => 35]. The owner names and adds them
     * (People → Roles); a person's profile says which one is theirs (`role`). 'member' is everyone without a role.
     * Good for letting owners choose roles in your settings ("who may post here"); to ask what someone may do in
     * the site itself, use Can().
     */
    public function Roles(): array
    {
        return array_map(fn(array $r) => ['name' => $r['name'], 'rank' => (int)$r['rank']], Roles::All());
    }

    /** The rank of a role (member 10 … owner 100), to compare: Rank($user['role']) >= Rank('moderator'). */
    public function Rank(?string $role): int
    {
        return Roles::Rank($role);
    }

    /**
     * The sign-in page, coming back to $next afterwards (default: the page being shown). Send visitors there before
     * they can post.
     */
    public function SignInUrl(?string $next = null): string
    {
        $next ??= $this->request->route . ($this->request->query === [] ? '' : '?' . http_build_query($this->request->query));
        return $this->request->Url('/signin') . '?next=' . rawurlencode($next);
    }

    /**
     * The CSRF token for forms on your pages: put it in a hidden field named _token (or send it as _token with a
     * fetch()) and check CsrfValid($request) before changing anything on a POST. (Admin pages do this for you.)
     */
    public function CsrfToken(): string
    {
        return $this->site?->csrf->Token() ?? '';
    }

    public function CsrfValid(Request $request): bool
    {
        return $this->site !== null && $this->site->csrf->Valid($request);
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
     *
     * Only people whose role has Plugins reach it, unless $allow(Api $api): bool lets someone else in too (say, the
     * roles an owner chose to run a forum): signed in, and it says yes. Settings and switching the plugin stay with
     * Plugins.
     */
    public function AdminPage(string $title, string $view, ?callable $handler = null, string $page = '', ?callable $allow = null): self
    {
        if ($page !== '' && (!preg_match('/^[a-z0-9-]{1,40}$/', $page) || in_array($page, ['settings', 'enable', 'disable', 'delete'], true)))
            throw new PluginException("{$this->info->slug}: admin page names are lower-case letters, digits and dashes, and not settings/enable/disable/delete.");
        if (!is_file("{$this->info->directory}/admin/$view.html"))
            throw new PluginException("{$this->info->slug}: the admin page needs admin/$view.html.");
        $this->registry->adminPages[$this->info->slug][$page] = ['title' => mb_substr($title, 0, 60), 'view' => $view, 'handler' => $handler,
            'allow' => $allow === null ? null : fn() => (bool)$allow($this)];
        return $this;
    }

    /**
     * A link to one of your admin pages in the admin bar, in one of its groups (Content, Community, Analytics, Site),
     * for whoever may open that page (Plugins, or the page's $allow).
     */
    public function AdminMenu(string $label, string $group = 'Community', string $page = ''): self
    {
        if (!in_array($group, ['Content', 'Community', 'Analytics', 'Site'], true))
            throw new PluginException("{$this->info->slug}: admin menu groups are Content, Community, Analytics and Site.");
        $this->registry->adminMenu[] = ['slug' => $this->info->slug, 'label' => mb_substr($label, 0, 30), 'group' => $group, 'page' => $page];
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

    /**
     * One of your pages drawn inside the site's theme, like the site's own pages (header, menu, footer): the body is
     * components/<view>.html from your plugin (compiled into every theme with your components), given $variables
     * plus {plugin} and {id}. Return it from a Route handler. Options: 'description' (the lead line and the page's
     * meta description), 'parent' => [name, url] (the theme's small link above the title), 'status' (200, 403…),
     * 'manage' (an address for staff's "Edit this page" link; default: your main admin page).
     */
    public function Page(string $title, string $view, array $variables = [], array $options = []): \Xepress\Http\Response
    {
        if ($this->site === null)
            throw new PluginException('Pages need the site (this Api was made without it).');
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $view) || !is_file("{$this->info->directory}/components/$view.html"))
            throw new PluginException("{$this->info->slug}: the page \"$view\" needs components/$view.html.");
        return ($this->site->page)($this->info, mb_substr($title, 0, 200), $this->info->Prefix() . $view, $variables, $options + ['manage' => $this->AdminUrl()]);
    }

    /** The site's "not found" page (themed), to return from a route when there's no such thing. */
    public function NotFound(): \Xepress\Http\Response
    {
        return $this->site === null ? \Xepress\Http\Response::Text('Not found', 404) : ($this->site->notFound)();
    }

    /**
     * What a member wrote (Markdown) as HTML that's safe to print with Html(): strict (no styles, scripts, frames or
     * components; links marked nofollow/ugc), line breaks kept. $images: 'all' (any http(s) picture), 'local' (only
     * the site's own uploads, e.g. from StoreImage()) or 'none' (pictures become links).
     */
    public function Markdown(string $markdown, string $images = 'all'): \Acidtumbleweed\Phpxe\Assembly\Variable\Variables\HtmlVariable
    {
        return $this->Html(\Xepress\Content\UserHtml::FromMarkdown($markdown, in_array($images, \Xepress\Content\UserHtml::IMAGES, true) ? $images : 'none',
            $this->request->assetBase . '/uploads/'));
    }

    /**
     * Saves a picture someone uploaded ($request->files[0]: uploads come as a list) for your plugin: only images (JPEG, PNG, GIF,
     * WebP, AVIF; the type is read from the file), at most $maxBytes, made smaller when wider than $maxWidth (800,
     * 1280, 1600 or 1920), counted in the site's storage limit, in public/uploads/plugins/<slug>/. Returns
     * ['name' => 'YYYY/MM/x.webp' (keep it, to remove the file later), 'url', 'width', 'height', 'bytes'].
     *
     * @throws PluginException with a message for the person (too large, not a picture, no room left …)
     */
    public function StoreImage(array $file, int $maxBytes = 5 * 1024 * 1024, int $maxWidth = 1600): array
    {
        if ($this->site === null)
            throw new PluginException('Uploads aren\'t available here.');
        $store = new \Xepress\Content\MediaStore($this->ImageFolder(), max(1, $maxBytes), $this->site->realUploads, $this->site->quota);
        $tmp = (string)($file['tmp_name'] ?? '');
        $mime = $tmp !== '' && is_file($tmp) ? ((new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '') : '';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'], true))
            throw new PluginException('That isn\'t a picture: JPEG, PNG, GIF, WebP or AVIF, please.');
        try
        {
            $optimise = in_array($maxWidth, [800, 1280, 1600, 1920], true) && \Xepress\Content\Images::CanRead($mime)
                ? ['format' => \Xepress\Content\Images::CanWrite('webp') ? 'webp' : 'keep', 'quality' => 82, 'max' => $maxWidth] : null;
            $stored = $store->Store($file, ['variants' => false, 'optimise' => $optimise]);
        }
        catch (\RuntimeException $e)
        {
            throw new PluginException($e->getMessage(), 0, $e);
        }
        return ['name' => $stored['path'], 'url' => $this->ImageUrl($stored['path']), 'width' => $stored['width'], 'height' => $stored['height'], 'bytes' => $stored['size']];
    }

    /** The address of a picture StoreImage() saved, by its name. */
    public function ImageUrl(string $name): string
    {
        return \Xepress\View\Present::UploadUrl("plugins/{$this->info->slug}/" . ltrim($name, '/'), $this->request);
    }

    /** Removes a picture StoreImage() saved (by its name); false when there was none. */
    public function RemoveImage(string $name): bool
    {
        if ($this->site === null || !preg_match('#^[A-Za-z0-9/_.-]+$#', $name) || str_contains($name, '..'))
            return false;
        $exists = is_file($this->ImageFolder() . '/' . $name);
        (new \Xepress\Content\MediaStore($this->ImageFolder(), 1, false, $this->site->quota))->Remove($name);
        return $exists;
    }

    private function ImageFolder(): string
    {
        return $this->site->uploads . "/plugins/{$this->info->slug}";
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
