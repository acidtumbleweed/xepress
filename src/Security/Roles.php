<?php

namespace Xepress\Security;

/**
 * Who may do what. A person has one role. A role is a name, a rank and its grants:
 *
 *  - the MATRIX: for each kind of thing (articles, pages, media …) and each action (create, read, update, delete, and a
 *    few more like publish or ban) a scope: nothing, their own (`own`) or everything (`all`);
 *  - POWERS: whole admin sections (appearance, plugins, tools, settings …);
 *  - OWNER_ONLY things nobody else can ever be given (making admins, the mail server, updates, storage, sub-sites, roles).
 *
 * The site comes with DEFAULTS (owner > admin > editor > moderator > author > contributor > member). The owner may
 * change their grants, add roles of their own and remove the ones nobody needs (table `roles`, RoleRepository); the
 * owner, admin and member roles always exist, and the owner's can't be changed. `Define()` loads them once a request.
 *
 * The rank orders roles: people manage (change, ban, delete) only people whose role ranks below theirs, and give only
 * roles below theirs; a role's rank also says which visibility levels it sees (Visibility).
 *
 * The code asks with capability names (CAN: 'articles.all', 'media.upload' …), each read from the matrix, or straight
 * with a matrix key ('pages.delete'), or for one thing with Allows(). Every admin route is checked against ROUTES
 * before its controller runs (deny by default: an admin route not listed needs `site`).
 */
final class Roles
{
    public const OWNER = 'owner';
    public const ADMIN = 'admin';
    public const EDITOR = 'editor';
    public const MODERATOR = 'moderator';
    public const AUTHOR = 'author';
    public const CONTRIBUTOR = 'contributor';
    public const MEMBER = 'member';

    /** Roles that always exist. */
    public const CORE = [self::OWNER, self::ADMIN, self::MEMBER];

    public const OWN = 'own';
    public const EVERY = 'all';

    /**
     * Kinds of things and what can be done with each: action => the scopes it takes ([all] = yes/no, [own, all] =
     * their own or everyone's). `own` says what "their own" means there.
     */
    public const MATRIX = [
        'articles' => ['label' => 'Articles', 'own' => 'that they wrote', 'actions' => [
            'create' => [self::EVERY], 'read' => [self::OWN, self::EVERY], 'update' => [self::OWN, self::EVERY],
            'publish' => [self::OWN, self::EVERY], 'delete' => [self::OWN, self::EVERY]]],
        'pages' => ['label' => 'Pages', 'actions' => [
            'create' => [self::EVERY], 'read' => [self::EVERY], 'update' => [self::EVERY], 'delete' => [self::EVERY]]],
        'menu' => ['label' => 'Site menu', 'actions' => ['update' => [self::EVERY]]],
        'categories' => ['label' => 'Categories', 'actions' => [
            'create' => [self::EVERY], 'read' => [self::EVERY], 'update' => [self::EVERY], 'delete' => [self::EVERY]]],
        'media' => ['label' => 'Media library', 'own' => 'that they uploaded', 'actions' => [
            'create' => [self::EVERY], 'read' => [self::EVERY], 'update' => [self::OWN, self::EVERY], 'delete' => [self::OWN, self::EVERY]]],
        'comments' => ['label' => 'Comments', 'own' => 'on their own articles', 'actions' => [
            'create' => [self::EVERY], 'read' => [self::OWN, self::EVERY], 'update' => [self::OWN, self::EVERY], 'delete' => [self::OWN, self::EVERY]]],
        'reports' => ['label' => 'Reports', 'actions' => ['read' => [self::EVERY], 'update' => [self::EVERY]]],
        'people' => ['label' => 'People', 'note' => 'Only ever people ranked below them', 'actions' => [
            'create' => [self::EVERY], 'read' => [self::EVERY], 'update' => [self::EVERY], 'delete' => [self::EVERY], 'ban' => [self::EVERY]]],
    ];

    /** What each action means, for the role editor. */
    public const ACTIONS = [
        'create' => 'Create', 'read' => 'See', 'update' => 'Change', 'delete' => 'Delete', 'publish' => 'Publish', 'ban' => 'Ban',
    ];

    /** What an action means on one kind of thing, where it's not obvious. */
    public const HINTS = [
        'articles.read' => 'in the admin (the site shows published ones by visibility)',
        'articles.update' => 'without Publish, their own only until it\'s published',
        'articles.publish' => 'without it, "Publish" sends the article for review',
        'media.read' => 'browse the library and pick files',
        'media.create' => 'upload files',
        'comments.create' => 'write comments on the site',
        'comments.update' => 'approve, hide, show',
        'reports.update' => 'deal with reports: resolve, dismiss',
        'people.update' => 'change details and roles (of people ranked below)',
        'people.create' => 'make accounts',
        'people.ban' => 'ban and lift bans (of people ranked below)',
    ];

    /** Whole sections a role may be given. */
    public const POWERS = [
        'author.page' => 'A public author page at /author/<name>',
        'appearance' => 'Appearance: themes, customizing, layouts (theme code also needs the code-change password)',
        'plugins' => 'Plugins: install, switch on and off, their settings',
        'tools' => 'Tools: commands, import and export',
        'site' => 'Settings: the site\'s settings',
        'analytics' => 'Analytics: visits and views',
        'messages' => 'Messages: contact-form messages and answering them',
        'mail.templates' => 'Email designs: how the site\'s emails look and what they say',
    ];

    /** Only ever the owner's. */
    public const OWNER_ONLY = [
        'users.admins' => 'make and remove admins, hand the site over',
        'roles' => 'change roles',
        'mail.server' => 'the mail server and sender addresses',
        'updates' => 'update xepress',
        'storage' => 'storage limits',
        'sites' => 'sub-sites',
        'desktop' => 'the desktop app\'s lock',
    ];

    /**
     * The roles the site comes with. `rank` 1–99 (the owner is above everyone). Grants: matrix key => scope, power => true.
     */
    public const DEFAULTS = [
        self::OWNER => ['name' => 'Owner', 'rank' => 100, 'summary' => 'Everything, including making admins, roles and handing the site over. One per site.', 'grants' => []],
        self::ADMIN => ['name' => 'Admin', 'rank' => 50,
            'summary' => 'Everything but the owner\'s account and other admins: appearance, plugins, tools, settings and people.',
            'grants' => ['*' => true]],
        self::EDITOR => ['name' => 'Editor', 'rank' => 40,
            'summary' => 'Every article and page, categories, the menu, every file in the media library, comments, reports and analytics.',
            'grants' => ['articles.create' => 'all', 'articles.read' => 'all', 'articles.update' => 'all', 'articles.publish' => 'all', 'articles.delete' => 'all',
                'pages.create' => 'all', 'pages.read' => 'all', 'pages.update' => 'all', 'pages.delete' => 'all', 'menu.update' => 'all',
                'categories.create' => 'all', 'categories.read' => 'all', 'categories.update' => 'all', 'categories.delete' => 'all',
                'media.create' => 'all', 'media.read' => 'all', 'media.update' => 'all', 'media.delete' => 'all',
                'comments.create' => 'all', 'comments.read' => 'all', 'comments.update' => 'all', 'comments.delete' => 'all',
                'reports.read' => 'all', 'reports.update' => 'all', 'author.page' => true, 'analytics' => true]],
        self::MODERATOR => ['name' => 'Moderator', 'rank' => 35,
            'summary' => 'Keeps the conversation civil: every comment, the reports people send, and bans (of people ranked below).',
            'grants' => ['comments.create' => 'all', 'comments.read' => 'all', 'comments.update' => 'all', 'comments.delete' => 'all',
                'reports.read' => 'all', 'reports.update' => 'all', 'people.read' => 'all', 'people.ban' => 'all']],
        self::AUTHOR => ['name' => 'Author', 'rank' => 30,
            'summary' => 'Writes and publishes their own articles, uploads files and manages their own, has an author page.',
            'grants' => ['articles.create' => 'all', 'articles.read' => 'own', 'articles.update' => 'own', 'articles.publish' => 'own', 'articles.delete' => 'own',
                'media.create' => 'all', 'media.read' => 'all', 'media.update' => 'own', 'media.delete' => 'own',
                'comments.create' => 'all', 'comments.read' => 'own', 'comments.update' => 'own', 'comments.delete' => 'own', 'author.page' => true]],
        self::CONTRIBUTOR => ['name' => 'Contributor', 'rank' => 20,
            'summary' => 'Writes drafts and sends them for review; can\'t publish or upload. Uses files already in the library.',
            'grants' => ['articles.create' => 'all', 'articles.read' => 'own', 'articles.update' => 'own', 'articles.delete' => 'own',
                'media.read' => 'all', 'comments.create' => 'all']],
        self::MEMBER => ['name' => 'Member', 'rank' => 10,
            'summary' => 'No access to the admin: comments on articles and edits their own profile.',
            'grants' => ['comments.create' => 'all']],
    ];

    /** Capability names the code asks for => the matrix key that answers (any scope), or a power. */
    public const CAN = [
        'articles.write' => 'articles.create',
        'articles.publish' => 'articles.publish',
        'articles.all' => ['articles.update', self::EVERY],
        'media.upload' => 'media.create',
        'media.all' => ['media.update', self::EVERY],
        'pages' => 'pages.read',
        'categories' => 'categories.read',
        'comments.all' => ['comments.update', self::EVERY],
        'users' => 'people.read',
    ];

    /**
     * Admin routes by prefix (the longest match wins) and what they need. A route under /admin that matches nothing
     * here needs `site`. /admin/login and /admin/logout are open.
     */
    public const ROUTES = [
        '/admin' => 'articles.read',                  // the articles list (exactly /admin; others go to Home())
        '/admin/articles' => 'articles.read',
        '/admin/articles/new' => 'articles.create',
        '/admin/articles/categories' => 'categories.read',
        '/admin/comments' => 'comments.read',
        '/admin/reports' => 'reports.read',
        '/admin/media' => 'media.read',               // browsing, for pickers; changes are checked in MediaController
        '/admin/components/preview' => 'admin',
        '/admin/ping' => 'admin',                     // the editors keep the sign-in alive while they're open
        '/admin/pages' => 'pages.read',
        '/admin/pages/new' => 'pages.create',
        '/admin/pages/menu' => 'menu.update',
        '/admin/appearance' => 'appearance',
        '/admin/confirm' => 'admin',
        '/admin/plugins' => 'plugins',
        '/admin/tools' => 'tools',
        '/admin/tools/updates' => 'updates',
        '/admin/tools/storage' => 'storage',
        '/admin/desktop' => 'desktop',
        '/admin/settings' => 'site',
        '/admin/analytics' => 'analytics',
        '/admin/users' => 'people.read',
        '/admin/users/roles' => 'roles',
        '/admin/messages' => 'messages',
        '/admin/email' => 'mail.templates',
        '/admin/settings/email' => 'mail.server',
        '/admin/sites' => 'sites',
    ];

    /** @var array<string, array{name: string, rank: int, summary: string, grants: array, builtin: bool, changed: bool}>|null */
    private static ?array $roles = null;

    // region The roles

    /**
     * The site's roles: DEFAULTS with the owner's changes (rows from the `roles` table: slug, name, summary, rank,
     * grants (JSON), removed). Called once a request; before that (the command line, tests) the defaults apply.
     */
    public static function Define(array $rows): void
    {
        $roles = [];
        foreach (self::DEFAULTS as $slug => $role)
            $roles[$slug] = $role + ['builtin' => true, 'changed' => false];
        foreach ($rows as $row)
        {
            $slug = (string)$row['slug'];
            if ($slug === self::OWNER || !self::GoodSlug($slug))
                continue;
            if (!empty($row['removed']))
            {
                if (!in_array($slug, self::CORE, true))
                    unset($roles[$slug]);
                continue;
            }
            $grants = json_decode((string)($row['grants'] ?? ''), true);
            $builtin = isset(self::DEFAULTS[$slug]);
            $roles[$slug] = [
                'name' => (string)$row['name'] !== '' ? (string)$row['name'] : ($builtin ? self::DEFAULTS[$slug]['name'] : $slug),
                // Built-in roles keep their place; the owner places their own.
                'rank' => $builtin ? self::DEFAULTS[$slug]['rank'] : max(1, min(99, (int)$row['role_rank'])),
                'summary' => (string)($row['summary'] ?? ''),
                'grants' => self::CleanGrants(is_array($grants) ? $grants : []),
                'builtin' => $builtin,
                'changed' => true,
            ];
        }
        uasort($roles, fn(array $a, array $b) => $b['rank'] <=> $a['rank']);
        self::$roles = $roles;
    }

    /** Back to the defaults (tests). */
    public static function Reset(): void
    {
        self::$roles = null;
    }

    /** Every role, highest first: slug => {name, rank, summary, grants, builtin, changed}. */
    public static function All(): array
    {
        if (self::$roles === null)
            self::Define([]);
        return self::$roles;
    }

    /** Role slugs, highest first. */
    public static function Slugs(): array
    {
        return array_keys(self::All());
    }

    public static function Valid(string $role): bool
    {
        return isset(self::All()[$role]);
    }

    public static function Label(?string $role): string
    {
        return self::All()[$role ?? '']['name'] ?? self::All()[self::MEMBER]['name'];
    }

    public static function Summary(?string $role): string
    {
        return self::All()[$role ?? '']['summary'] ?? '';
    }

    /** The role's rank: member 10 … admin 50, owner 100; an unknown role counts as a member. */
    public static function Rank(?string $role): int
    {
        return self::All()[$role ?? '']['rank'] ?? self::All()[self::MEMBER]['rank'];
    }

    /** A slug the `users.role` column takes: a-z, 0-9 and dashes, up to 20. */
    public static function GoodSlug(string $slug): bool
    {
        return (bool)preg_match('/^[a-z][a-z0-9-]{0,19}$/', $slug);
    }

    /** Keeps only grants that exist, with a scope the action takes. */
    public static function CleanGrants(array $grants): array
    {
        $out = [];
        foreach (self::MATRIX as $kind => $def)
            foreach ($def['actions'] as $action => $scopes)
            {
                $scope = $grants["$kind.$action"] ?? '';
                if (is_string($scope) && in_array($scope, $scopes, true))
                    $out["$kind.$action"] = $scope;
                elseif ($scope === self::EVERY && $scopes === [self::OWN, self::EVERY])
                    $out["$kind.$action"] = self::EVERY;
            }
        foreach (array_keys(self::POWERS) as $power)
            if (!empty($grants[$power]))
                $out[$power] = true;
        return $out;
    }

    // region Asking

    /**
     * What $role may do with $key (a matrix key like 'articles.update'): '' (nothing), 'own' or 'all'; a power or an
     * owner-only thing: 'all' or ''.
     */
    public static function Scope(?string $role, string $key): string
    {
        $role ??= self::MEMBER;
        if ($role === self::OWNER)
            return self::Exists($key) ? self::EVERY : '';
        if (isset(self::OWNER_ONLY[$key]))
            return '';
        $def = self::All()[$role] ?? self::All()[self::MEMBER];
        $grants = $def['grants'];
        // The admin role: everything there is, unless the owner changed it.
        if (isset($grants['*']))
            return self::Exists($key) ? self::EVERY : '';
        $scope = $grants[$key] ?? '';
        return $scope === true ? self::EVERY : (string)$scope;
    }

    private static function Exists(string $key): bool
    {
        if (isset(self::POWERS[$key]) || isset(self::OWNER_ONLY[$key]))
            return true;
        [$kind, $action] = array_pad(explode('.', $key, 2), 2, '');
        return isset(self::MATRIX[$kind]['actions'][$action]);
    }

    /** Every grant a role has, written out ('*' expanded): key => scope. */
    public static function Grants(string $role): array
    {
        $out = [];
        foreach (self::MATRIX as $kind => $def)
            foreach (array_keys($def['actions']) as $action)
                if (($scope = self::Scope($role, "$kind.$action")) !== '')
                    $out["$kind.$action"] = $scope;
        foreach (array_keys(self::POWERS) as $power)
            if (self::Scope($role, $power) !== '')
                $out[$power] = true;
        return $out;
    }

    /**
     * True when $user (a users row, or null for a visitor) may do $what: a capability (CAN), a matrix key (any scope),
     * a power, an owner-only thing, or `admin` (open the admin: any grant beyond commenting and an author page).
     * Suspended and banned people can do nothing.
     */
    public static function Can(?array $user, string $what): bool
    {
        if ($user === null || ($user['status'] ?? 'active') !== 'active')
            return false;
        $role = (string)($user['role'] ?? self::MEMBER);
        if ($what === 'admin')
            return self::OpensAdmin($role);
        $ask = self::CAN[$what] ?? $what;
        [$key, $need] = is_array($ask) ? $ask : [$ask, null];
        $scope = self::Scope($role, $key);
        return $need === null ? $scope !== '' : $scope === $need;
    }

    /** Whether a role opens the admin at all. */
    public static function OpensAdmin(string $role): bool
    {
        foreach (self::Grants($role) as $key => $_)
            if ($key !== 'comments.create' && $key !== 'author.page')
                return true;
        return $role === self::OWNER;
    }

    /**
     * True when $user may do $kind.$action to one thing whose owner is $ownerId (its author, uploader; for comments
     * the article's author; null = nobody's).
     */
    public static function Allows(?array $user, string $kind, string $action, ?int $ownerId = null): bool
    {
        if ($user === null || ($user['status'] ?? 'active') !== 'active')
            return false;
        $scope = self::Scope((string)($user['role'] ?? self::MEMBER), "$kind.$action");
        return $scope === self::EVERY || ($scope === self::OWN && $ownerId !== null && $ownerId === (int)$user['id']);
    }

    /** What an admin route needs (the longest matching prefix; unknown routes need `site`). */
    public static function ForRoute(string $route): string
    {
        $route = rtrim($route, '/') ?: '/';
        if ($route === '/admin')
            return self::ROUTES['/admin'];
        $best = null;
        foreach (self::ROUTES as $prefix => $what)
            if ($prefix !== '/admin' && ($route === $prefix || str_starts_with($route, $prefix . '/')) && ($best === null || strlen($prefix) > strlen($best)))
                $best = $prefix;
        return $best === null ? 'site' : self::ROUTES[$best];
    }

    /**
     * Where /admin takes someone who can't see the articles list: the first admin section they can open (a
     * moderator's comments, say). Null = nowhere (or they can see the articles).
     */
    public static function Home(?array $user): ?string
    {
        if (self::Can($user, self::ROUTES['/admin']))
            return null;
        foreach (['/admin/comments', '/admin/reports', '/admin/users', '/admin/pages', '/admin/media', '/admin/analytics', '/admin/appearance',
            '/admin/plugins', '/admin/messages', '/admin/tools', '/admin/settings', '/admin/email'] as $route)
            if (self::Can($user, self::ForRoute($route)))
                return $route;
        return null;
    }

    // region People

    /**
     * True when $actor may change $target (a users row, or null for a new account) with $power (people.update,
     * people.delete, people.ban, people.create) and, with $role, give them that role. Nobody changes themselves this
     * way; people manage only people ranked below them and give only roles below theirs (the owner: anyone, any role
     * but owner). The owner's role changes only by handing the site over.
     */
    public static function CanManage(array $actor, ?array $target, ?string $role = null, ?string $power = null): bool
    {
        if (!self::Can($actor, $power ?? ($target === null ? 'people.create' : 'people.update')))
            return false;
        if ($target !== null && (int)$target['id'] === (int)$actor['id'])
            return false;
        if ($target !== null && ($target['role'] ?? '') === self::OWNER)
            return false;
        $owner = ($actor['role'] ?? '') === self::OWNER;
        $mine = self::Rank($actor['role'] ?? self::MEMBER);
        if ($target !== null && !$owner && self::Rank($target['role'] ?? self::MEMBER) >= $mine)
            return false;
        if ($role !== null && ($role === self::OWNER || !self::Valid($role) || (!$owner && self::Rank($role) >= $mine)))
            return false;
        return true;
    }

    /** True when $actor may ban (or lift the ban of) $target. */
    public static function CanBan(array $actor, array $target): bool
    {
        return self::CanManage($actor, $target, null, 'people.ban');
    }

    /** The roles $actor can give (making accounts: $power people.create): [{value, text, summary}], highest first. */
    public static function Choices(array $actor, string $power = 'people.update'): array
    {
        $out = [];
        foreach (self::All() as $slug => $role)
            if ($slug !== self::OWNER && self::CanManage($actor, null, $slug, $power))
                $out[] = ['value' => $slug, 'text' => $role['name'], 'summary' => $role['summary']];
        return $out;
    }
}
