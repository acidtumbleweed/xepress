<?php

namespace Xepress\Security;

/**
 * Who may do what. A person has one role; each role can do everything the roles below it can, and more:
 *
 *   owner > admin > editor > author > contributor > member (no role)
 *
 * What each role may do is fixed here (never a setting), so the rules can be read in one place. Every admin route is
 * checked against ROUTES before its controller runs (deny by default: an admin route not listed needs `site`), and the
 * controllers check what depends on the thing itself (whose article, whose file).
 */
final class Roles
{
    public const OWNER = 'owner';
    public const ADMIN = 'admin';
    public const EDITOR = 'editor';
    public const AUTHOR = 'author';
    public const CONTRIBUTOR = 'contributor';
    public const MEMBER = 'member';

    /** Highest first. */
    public const ALL = [self::OWNER, self::ADMIN, self::EDITOR, self::AUTHOR, self::CONTRIBUTOR, self::MEMBER];

    public const LABELS = [
        self::OWNER => 'Owner', self::ADMIN => 'Admin', self::EDITOR => 'Editor', self::AUTHOR => 'Author',
        self::CONTRIBUTOR => 'Contributor', self::MEMBER => 'Member',
    ];

    public const SUMMARIES = [
        self::OWNER => 'Everything, including making admins and handing the site over. One per site.',
        self::ADMIN => 'Everything but the owner\'s account and other admins: appearance, plugins, tools, settings and people.',
        self::EDITOR => 'Every article and page, categories, the menu, every file in the media library, and comments.',
        self::AUTHOR => 'Writes and publishes their own articles, uploads files and manages their own, has an author page.',
        self::CONTRIBUTOR => 'Writes drafts and sends them for review; can\'t publish or upload. Uses files already in the library.',
        self::MEMBER => 'No access to the admin: comments on articles and edits their own profile.',
    ];

    /** What can be done, and the lowest role that can do it. */
    public const CAN = [
        'admin' => self::CONTRIBUTOR,            // open the admin at all
        'articles.write' => self::CONTRIBUTOR,   // write their own drafts, send them for review
        'articles.publish' => self::AUTHOR,      // publish (and unpublish, delete) their own articles
        'media.upload' => self::AUTHOR,          // upload, and rename/move/delete their own files
        'author.page' => self::AUTHOR,           // a public page at /author/<slug>
        'articles.all' => self::EDITOR,          // edit, publish and delete anyone's articles; review submissions
        'pages' => self::EDITOR,                 // pages and the menu
        'categories' => self::EDITOR,
        'media.all' => self::EDITOR,             // every file and folder, the recycle bin
        'comments.all' => self::EDITOR,          // moderate every comment (authors moderate their own articles')
        'appearance' => self::ADMIN,             // themes, customizing, layouts (theme code also needs CodeGate)
        'plugins' => self::ADMIN,
        'tools' => self::ADMIN,                  // commands, import and export
        'site' => self::ADMIN,                   // site settings
        'users' => self::ADMIN,                  // people with roles below admin
        'users.admins' => self::OWNER,           // make and remove admins, hand the site over
        'messages' => self::ADMIN,               // contact-form messages, answering them
        'mail.templates' => self::ADMIN,         // how the site's emails look and what they say
        'mail.server' => self::OWNER,            // the mail server and sender addresses (storage/config.php)
        'updates' => self::OWNER,                // update xepress itself (signed releases)
        'storage' => self::OWNER,                // storage limits for uploads (storage/config.php)
        'sites' => self::OWNER,                  // make and remove sub-sites (on the main site)
    ];

    /**
     * Admin routes by prefix (the longest match wins) and what they need. A route under /admin that matches nothing
     * here needs `site`. /admin/login and /admin/logout are open.
     */
    public const ROUTES = [
        '/admin' => 'articles.write',                 // the articles list (exactly /admin)
        '/admin/articles' => 'articles.write',
        '/admin/articles/categories' => 'categories',
        '/admin/comments' => 'articles.publish',
        '/admin/media' => 'articles.write',           // browsing, for pickers; changes are checked in MediaController
        '/admin/components/preview' => 'articles.write',
        '/admin/pages' => 'pages',
        '/admin/appearance' => 'appearance',
        '/admin/confirm' => 'appearance',
        '/admin/plugins' => 'plugins',
        '/admin/tools' => 'tools',
        '/admin/tools/updates' => 'updates',
        '/admin/tools/storage' => 'storage',
        '/admin/settings' => 'site',
        '/admin/users' => 'users',
        '/admin/messages' => 'messages',
        '/admin/email' => 'mail.templates',
        '/admin/settings/email' => 'mail.server',
        '/admin/sites' => 'sites',
    ];

    public static function Rank(?string $role): int
    {
        $i = array_search($role, self::ALL, true);
        return $i === false ? 0 : count(self::ALL) - $i;   // member = 1, owner = 6, unknown = 0
    }

    public static function Valid(string $role): bool
    {
        return in_array($role, self::ALL, true);
    }

    /** True when $user (a users row, or null for a visitor) may do $what. Suspended people can do nothing. */
    public static function Can(?array $user, string $what): bool
    {
        if ($user === null || ($user['status'] ?? 'active') !== 'active' || !isset(self::CAN[$what]))
            return false;
        return self::Rank($user['role'] ?? self::MEMBER) >= self::Rank(self::CAN[$what]);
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
     * True when $actor may give $target (a users row, or null for a new account) the role $role, or change them at
     * all ($role = null). Nobody changes their own role; admins manage roles below admin; the owner manages everyone.
     * The owner's role changes only by handing the site over.
     */
    public static function CanManage(array $actor, ?array $target, ?string $role = null): bool
    {
        if (!self::Can($actor, 'users'))
            return false;
        if ($target !== null && (int)$target['id'] === (int)$actor['id'])
            return false;
        if ($target !== null && ($target['role'] ?? '') === self::OWNER)
            return false;
        $owner = self::Can($actor, 'users.admins');
        if ($target !== null && !$owner && self::Rank($target['role'] ?? self::MEMBER) >= self::Rank(self::ADMIN))
            return false;
        if ($role !== null && ($role === self::OWNER || !self::Valid($role) || (!$owner && self::Rank($role) >= self::Rank(self::ADMIN))))
            return false;
        return true;
    }

    /** The roles $actor can give: [{value, text, summary}], highest first. */
    public static function Choices(array $actor): array
    {
        $out = [];
        foreach (self::ALL as $role)
            if ($role !== self::OWNER && self::CanManage($actor, null, $role))
                $out[] = ['value' => $role, 'text' => self::LABELS[$role], 'summary' => self::SUMMARIES[$role]];
        return $out;
    }
}
