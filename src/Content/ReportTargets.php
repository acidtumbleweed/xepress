<?php

namespace Xepress\Content;

use Xepress\Plugin\Registry;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CommentRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Visibility;

/**
 * What can be reported, and what one report is about: a comment, a person, an article, a page, or a plugin's own
 * kind of thing ("<plugin>/<type>", registered with Api::Reportable). Find() answers only for things the person
 * reporting may see; null = nothing (any more) to report.
 */
final class ReportTargets
{
    public const KINDS = ['comment' => 'Comment', 'user' => 'Person', 'article' => 'Article', 'page' => 'Page'];

    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly CommentRepository $comments,
        private readonly PageRepository $pages,
        private readonly UserRepository $users,
        private readonly Visibility $viewer,
        private readonly ?Registry $registry = null,
    ) {}

    /** "Comment", "Person" … or a plugin's label for its kind; '' = not a kind that can be reported. */
    public function Label(string $kind): string
    {
        return self::KINDS[$kind] ?? (string)($this->registry?->reportables[$kind]['label'] ?? '');
    }

    /**
     * The thing: kind, id, title (what it is, in a line), url (a site path, or a plugin's full URL), owner (whose it is:
     * a user id or null), admin (where a moderator deals with it, a path; '' = nowhere).
     *
     * @return array{kind: string, id: string, title: string, url: string, owner: ?int, admin: string}|null
     */
    public function Find(string $kind, string $id): ?array
    {
        $id = trim($id);
        if ($id === '' || strlen($id) > 64)
            return null;
        if (isset(self::KINDS[$kind]) && !ctype_digit($id))
            return null;
        return match ($kind)
        {
            'comment' => $this->Comment((int)$id),
            'article' => $this->Article($this->articles->Find((int)$id)),
            'page' => $this->Page($this->pages->Find((int)$id)),
            'user' => $this->Person($this->users->Find((int)$id)),
            default => $this->Plugin($kind, $id),
        };
    }

    /** The thing a site address shows (/article/x, /author/x, /x for a page), for "Report this page". */
    public function ForRoute(string $route): ?array
    {
        if (preg_match('#^/article/([^/]+)$#', $route, $m))
            return $this->Article($this->articles->FindPublished(rawurldecode($m[1])));
        if (preg_match('#^/author/([^/]+)$#', $route, $m))
            return $this->Person($this->users->FindBySlug(rawurldecode($m[1])));
        if (preg_match('#^/([^/]+)$#', $route, $m))
            return $this->Page($this->pages->FindPublished(rawurldecode($m[1])));
        return null;
    }

    /** Whether a site address can be reported ("Report this page" in the account menu): it looks like one that may. */
    public static function Reportable(string $route): bool
    {
        if (preg_match('#^/(article|author)/[^/]+$#', $route))
            return true;
        return (bool)preg_match('#^/([^/]+)$#', $route, $m) && !in_array($m[1], PageRepository::RESERVED, true) && $route !== '/report';
    }

    private function Comment(int $id): ?array
    {
        $c = $this->comments->Find($id);
        if ($c === null || $c['status'] !== CommentRepository::VISIBLE)
            return null;
        $article = $this->articles->FindPublished((string)$c['article_slug']);
        if ($article === null || !$this->viewer->Sees($this->articles->Level($article)))
            return null;
        $words = mb_strimwidth(trim((string)preg_replace('/\s+/u', ' ', $c['body'])), 0, 80, '…');
        return ['kind' => 'comment', 'id' => (string)$id, 'title' => "{$c['user_name']}: “{$words}” on {$article['title']}",
            'url' => '/article/' . rawurlencode($article['slug']) . "#comment-$id", 'owner' => (int)$c['user_id'],
            'admin' => '/admin/comments?q=' . rawurlencode(mb_substr($c['body'], 0, 40))];
    }

    private function Article(?array $a): ?array
    {
        if ($a === null || $a['status'] !== ArticleRepository::PUBLISHED || ($a['published_at'] ?? '') > \Xepress\Database\Clock::Now()
            || !$this->viewer->Sees($this->articles->Level($a)))
            return null;
        return ['kind' => 'article', 'id' => (string)$a['id'], 'title' => (string)$a['title'], 'url' => '/article/' . rawurlencode($a['slug']),
            'owner' => $a['author_id'] === null ? null : (int)$a['author_id'], 'admin' => "/admin/articles/{$a['id']}/edit"];
    }

    private function Page(?array $p): ?array
    {
        if ($p === null || ($p['status'] ?? '') !== 'published' || !$this->viewer->Sees($this->viewer->PageLevel($p)))
            return null;
        return ['kind' => 'page', 'id' => (string)$p['id'], 'title' => (string)$p['title'], 'url' => '/' . rawurlencode($p['slug']),
            'owner' => null, 'admin' => "/admin/pages/{$p['id']}/edit"];
    }

    private function Person(?array $u): ?array
    {
        if ($u === null || ($u['status'] ?? 'active') !== 'active')
            return null;
        return ['kind' => 'user', 'id' => (string)$u['id'], 'title' => (string)$u['name'],
            'url' => ($u['slug'] ?? '') === '' ? '' : '/author/' . rawurlencode($u['slug']), 'owner' => (int)$u['id'], 'admin' => "/admin/users/{$u['id']}"];
    }

    /** A plugin's kind: its describe callable says what the thing is (null = gone). A failing plugin is logged, not fatal. */
    private function Plugin(string $kind, string $id): ?array
    {
        $type = $this->registry?->reportables[$kind] ?? null;
        if ($type === null)
            return null;
        try
        {
            $found = ($type['describe'])($id);
        }
        catch (\Throwable $e)
        {
            error_log("xepress: the plugin {$type['slug']} couldn't describe $kind $id: " . $e->getMessage());
            return null;
        }
        if (!is_array($found) || trim((string)($found['title'] ?? '')) === '')
            return null;
        $url = (string)($found['url'] ?? '');
        return ['kind' => $kind, 'id' => $id, 'title' => mb_substr(trim((string)$found['title']), 0, 255),
            'url' => preg_match('#^(https?://|/)#i', $url) ? $url : '',
            'owner' => isset($found['owner']) && is_numeric($found['owner']) ? (int)$found['owner'] : null, 'admin' => ''];
    }
}
