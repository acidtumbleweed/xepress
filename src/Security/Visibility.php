<?php

namespace Xepress\Security;

/**
 * Who can see what on the site. Every article, page and category has a level: the lowest kind of person who may see
 * it, from `public` (everyone, signed in or not: visitors count as this "role") through `member` (anyone signed in)
 * up to `admin`. NULL means "inherit": an article follows its category, a sub-category its parent category, and
 * everything ends at the site's setting `visibility` (public when unset). The owner sees everything.
 *
 * One instance per request, for the person looking (Viewer()); repositories and the site ask it.
 */
final class Visibility
{
    public const PUBLIC = 'public';
    /** Lowest first. The labels say who sees it. */
    public const LEVELS = [
        self::PUBLIC => 'Everyone',
        Roles::MEMBER => 'People signed in',
        Roles::CONTRIBUTOR => 'Contributors and up',
        Roles::AUTHOR => 'Authors and up',
        Roles::EDITOR => 'Editors and up',
        Roles::ADMIN => 'Admins',
    ];
    /** Setting holding the site's level. */
    public const SETTING = 'visibility';

    /**
     * @param string|null $role the viewer's role (null = not signed in)
     * @param string $site the site's level (setting `visibility`)
     */
    public function __construct(
        public readonly ?string $role,
        private readonly string $site = self::PUBLIC,
    ) {}

    /** Someone who sees everything (the command line, exports, tests). */
    public static function Everything(): self
    {
        return new self(Roles::OWNER, self::PUBLIC);
    }

    /** A level from a form or a file: a known one, or null (= inherit). */
    public static function Clean(mixed $level): ?string
    {
        return is_string($level) && isset(self::LEVELS[$level]) ? $level : null;
    }

    /** The site's own level. */
    public function Site(): string
    {
        return self::Clean($this->site) ?? self::PUBLIC;
    }

    /** Where each level sits, on the same scale as role ranks (Roles::DEFAULTS): a role sees levels up to its rank. */
    private const LEVEL_RANKS = [
        Roles::MEMBER => 10, Roles::CONTRIBUTOR => 20, Roles::AUTHOR => 30, Roles::EDITOR => 40, Roles::ADMIN => 50,
    ];

    /** How far up a level is: public 0, member 10 … admin 50; an unknown level: nobody but the owner. */
    public static function Rank(?string $level): int
    {
        if ($level === null || $level === self::PUBLIC)
            return 0;
        return self::LEVEL_RANKS[$level] ?? 99;
    }

    /** How far up a viewer's role is (Roles::Rank: member 10 … owner 100); visitors 0. */
    private function RoleRank(): int
    {
        return $this->role === null ? 0 : Roles::Rank($this->role);
    }

    /** True when the viewer may see something with $level (null = the site's level). */
    public function Sees(?string $level): bool
    {
        return $this->RoleRank() >= self::Rank($level ?? $this->Site());
    }

    /** The levels the viewer may see (for SQL). @return string[] */
    public function Levels(): array
    {
        return array_values(array_filter(array_keys(self::LEVELS), fn(string $level) => $this->Sees($level)));
    }

    /** True when the viewer is someone not signed in. */
    public function IsVisitor(): bool
    {
        return $this->role === null;
    }

    /** True when the viewer sees everything (the owner), so lists need no filter. */
    public function SeesAll(): bool
    {
        return $this->role === Roles::OWNER;
    }

    /** A category's level: its own, else its parent's, else the site's. */
    public function CategoryLevel(?array $category, ?array $parent = null): string
    {
        return self::Clean($category['visibility'] ?? null) ?? self::Clean($parent['visibility'] ?? null) ?? $this->Site();
    }

    /** An article's level: its own, else its category's (see CategoryLevel). */
    public function ArticleLevel(array $article, ?array $category = null, ?array $parent = null): string
    {
        return self::Clean($article['visibility'] ?? null) ?? $this->CategoryLevel($category, $parent);
    }

    /** A page's level: its own, else the site's. */
    public function PageLevel(array $page): string
    {
        return self::Clean($page['visibility'] ?? null) ?? $this->Site();
    }

    /**
     * Choices for a "Who can see it" select (value, text, selected). With $inherit (what an empty choice follows,
     * e.g. "its category (Everyone)") the first choice is to follow it; without, only the levels.
     */
    public static function Choices(?string $current, ?string $inherit = null): array
    {
        $choices = [];
        if ($inherit !== null)
            $choices[] = ['value' => '', 'text' => "Like $inherit", 'selected' => self::Clean($current) === null];
        foreach (self::LEVELS as $value => $label)
            $choices[] = ['value' => $value, 'text' => $label, 'selected' => $current === $value || ($inherit === null && $current === null && $value === self::PUBLIC)];
        return $choices;
    }

    /** The label of a level ("Everyone", "People signed in" …). */
    public static function Label(?string $level): string
    {
        return self::LEVELS[self::Clean($level) ?? self::PUBLIC];
    }
}
