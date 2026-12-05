<?php

namespace Xepress\Controller;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Content\Embeds;
use Xepress\Plugin\Registry;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Security\Roles;
use Xepress\Security\Visibility;
use Xepress\Theme\SiteTheme;
use Xepress\Theme\Theme;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * The public site. Its pages (views/site/*) are one line each: the active theme draws everything, from its own build
 * (build/themes/<slug>). A signed-in owner can look at another theme with ?preview=<slug>.
 */
final class SiteController
{
    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly SettingsRepository $settings,
        private readonly View $view,
        private readonly SiteTheme $theme,
        private readonly bool $signedIn = false,
        private readonly ?PageRepository $pages = null,
        private readonly ?Registry $plugins = null,
        private readonly ?CategoryRepository $categories = null,
        private readonly Visibility $viewer = new Visibility(Roles::OWNER),
        private readonly ?\Xepress\Repository\MediaRepository $media = null,
    ) {}

    /** Draws the contact form (ContactController::FormHtml), put after the text of the page in setting `contact_page`. */
    public ?\Closure $contactForm = null;

    /** Draws an article's comments (CommentsController::Html): where the theme puts {comments}, else after the text. */
    public ?CommentsController $comments = null;

    /** Finds people for author pages (null = no author pages). */
    public ?\Xepress\Repository\UserRepository $users = null;

    /**
     * An article's or page's HTML ready to show: plugin components drawn in place of their placeholders, then the
     * plugins' "content" filters.
     */
    private function Body(Request $request, string $html, string $type, int $id, string $url): string
    {
        if ($this->media !== null)
            $html = \Xepress\Content\Responsive::Images($html, $request, $this->media);
        if ($this->plugins === null)
            return $html;
        $components = $this->theme->Components($this->Theme($request), $request);
        if ($components !== null)
            $html = Embeds::Render($html, fn(string $key, array $values) => $components->Render($key, $values));
        return (string)$this->plugins->Filter('content', $html, ['type' => $type, 'id' => $id, 'url' => $url]);
    }

    /** A plugin's public address: /p/<slug>/<path>. */
    public function PluginRoute(Request $request, string $slug, string $path): Response
    {
        $router = new \Xepress\Http\Router();
        foreach ($this->plugins?->routes ?? [] as $route)
            if ($route['slug'] === $slug)
                $router->Add($route['method'], $route['path'], $route['handler']);
        $match = $router->Match($request->method, '/' . trim($path, '/'));
        if ($match === null)
            return $router->Exists('/' . trim($path, '/')) ? Response::Text('Method not allowed', 405) : $this->NotFound($request);
        try
        {
            $result = $match[0]($request, $match[1]);
        }
        catch (\Throwable $e)
        {
            error_log("xepress plugin $slug: " . $e);
            return Response::Text('The plugin couldn\'t answer this request. The error has been logged.', 500);
        }
        return match (true)
        {
            $result instanceof Response => $result,
            is_array($result) => Response::Json($result),
            is_string($result) => Response::Html($result),
            default => $this->NotFound($request),
        };
    }

    /**
     * A plugin's page (Api::Page) inside the theme: its component drawn with the theme's build (where the plugins'
     * components are compiled), then put in the theme's page template like one of the site's own pages.
     */
    public function PluginPage(Request $request, \Xepress\Plugin\PluginInfo $plugin, string $title, string $template, array $variables, array $options): Response
    {
        $theme = $this->Theme($request);
        $loader = new \Acidtumbleweed\Phpxe\Assembly\AssemblyLoader($this->theme->Themes()->BuildDirectory($theme->slug));
        $context = $loader->Context('com/' . $template);
        $variables += ['id' => $template . '-page', 'plugin' => [
            'slug' => $plugin->slug, 'assets' => $request->Url("/plugin/$plugin->slug/" . \Xepress\Plugin\Plugins::AssetVersion($plugin)),
        ]];
        foreach ($variables as $name => $value)
            $context->Set($name, $value);
        $html = $context->Render();
        $url = $request->Url($request->route);
        $description = mb_substr((string)($options['description'] ?? ''), 0, 300);
        [$parentName, $parentUrl] = array_values((array)($options['parent'] ?? ['', ''])) + ['', ''];
        $date = \Xepress\Database\Clock::Human(\Xepress\Database\Clock::Now());
        $body = View::Html($html);
        $content = [
            'id' => 0, 'slug' => trim($request->route, '/'), 'title' => $title, 'description' => $description, 'kind' => 'plugin', 'feed' => false,
            'body' => $body, 'hasBody' => true, 'url' => $url, 'front' => false, 'editUrl' => (string)($options['manage'] ?? ''), 'updated' => $date,
            'isCategory' => false, 'isAuthor' => false, 'author' => null, 'category' => null, 'isPlugin' => true, 'plugin' => $plugin->slug,
            'parentName' => (string)$parentName, 'parentUrl' => (string)$parentUrl,
            'article' => ['id' => 0, 'slug' => '', 'title' => $title, 'excerpt' => $description, 'body' => $body, 'author' => '', 'authorUrl' => '',
                'comments' => 0, 'commentsUrl' => '', 'date' => $date, 'datetime' => '', 'updated' => $date, 'minutes' => 1, 'words' => 0,
                'state' => 'published', 'url' => $url, 'editUrl' => (string)($options['manage'] ?? ''), 'cover' => null, 'category' => null],
        ];
        return $this->Render($request, 'page', ['content' => $content, 'hasNeighbours' => false], (int)($options['status'] ?? 200), 'page');
    }

    /**
     * Renders a site page with the theme's build and variables. $kind is what blocks' "show on" rules see (a page
     * that is the front page counts as home).
     */
    private function Render(Request $request, string $page, array $variables, int $status = 200, ?string $kind = null): Response
    {
        $theme = $this->Theme($request);
        $view = $this->view->ForBuild($this->theme->Themes()->BuildDirectory($theme->slug));
        foreach ($this->theme->Globals($theme, $kind ?? $page, $request) as $name => $value)
            $view->Share($name, $value);
        $view->Share('preview', $theme->slug !== $this->theme->Active()->slug ? $theme->name : null);
        return $view->Render($page, $variables, $status);
    }

    private function Theme(Request $request): Theme
    {
        $preview = $request->Query('preview');
        if ($this->signedIn && $preview !== '')
        {
            $theme = $this->theme->Themes()->Get($preview);
            if ($theme !== null && $this->theme->Themes()->IsBuilt($theme->slug))
                return $theme;
        }
        return $this->theme->Active();
    }

    public function Home(Request $request): Response
    {
        $front = (int)$this->settings->Get('front_page');
        if ($front > 0 && $this->pages !== null && ($page = $this->pages->Find($front)) !== null && $page['status'] === PageRepository::PUBLISHED)
            return $this->viewer->Sees($this->viewer->PageLevel($page)) ? $this->ShowPage($request, $page, true) : $this->Restricted($request);
        // The latest articles: on a site only some may see, the others get the sign-in page.
        if (!$this->viewer->Sees(null))
            return $this->Restricted($request);

        $perPage = max(1, (int)$this->settings->Get('per_page'));
        $total = $this->articles->CountPublished();
        $page = max(1, (int)$request->Query('page', '1'));
        if ($page > 1 && ($page - 1) * $perPage >= $total)
            return $this->NotFound($request);

        return $this->Render($request, 'home', [
            'articles' => Present::Articles($this->articles->Published($page, $perPage), $request),
            'pagination' => Present::Pagination($page, $total, $perPage, $request->Url('/')),
        ]);
    }

    public function Article(Request $request, string $slug): Response
    {
        $row = $this->articles->FindPublished($slug);
        if ($row === null)
            return $this->NotFound($request);
        if (!$this->viewer->Sees($this->articles->Level($row)))
            return $this->Restricted($request);

        $row['body_html'] = $this->Body($request, $row['body_html'], 'article', (int)$row['id'], $request->Url('/article/' . rawurlencode($row['slug'])));
        $comments = $this->comments?->Html($request, $row) ?? '';
        if ($comments !== '' && !$this->theme->DrawsComments($this->Theme($request)))
        {
            // A theme that doesn't place {comments} gets them after the article's text.
            $row['body_html'] .= $comments;
            $comments = '';
        }
        $neighbours = $this->articles->Neighbours($row);
        $link = fn(?array $n) => $n === null ? null : ['title' => $n['title'], 'url' => $request->Url('/article/' . rawurlencode($n['slug']))];

        return $this->Render($request, 'article', [
            'article' => Present::Article($row, $request),
            'newer' => $link($neighbours['newer']),
            'older' => $link($neighbours['older']),
            'hasNeighbours' => $neighbours['newer'] !== null || $neighbours['older'] !== null,
            'comments' => View::Html($comments),
        ]);
    }

    /**
     * An article as the site would show it, for the people writing it: their unsaved edits (Admin → the editor's
     * Preview) or a draft. No comments, no neighbours, never counted or indexed, and a bar saying what it is.
     */
    public function PreviewArticle(Request $request, array $row, string $note, string $backUrl): Response
    {
        $row['body_html'] = $this->Body($request, $row['body_html'], 'article', (int)$row['id'], $request->Url('/article/' . rawurlencode($row['slug'])));
        $article = Present::Article($row, $request);
        if ((int)$row['id'] === 0)
            $article['editUrl'] = '#';   // never saved: the editor is the tab this came from
        return self::PreviewBar($this->Render($request, 'article', [
            'article' => $article,
            'newer' => null,
            'older' => null,
            'hasNeighbours' => false,
            'comments' => View::Html(''),
        ]), $note, $backUrl);
    }

    /** A page as the site would show it (unsaved edits or a draft), like PreviewArticle. */
    public function PreviewPage(Request $request, array $page, string $note, string $backUrl): Response
    {
        return self::PreviewBar($this->ShowPage($request, $page, false), $note, $backUrl);
    }

    /** The bar at the top of a preview (public/assets/components.css), and no indexing. */
    private static function PreviewBar(Response $response, string $note, string $backUrl): Response
    {
        $bar = '<div class="xp-preview-bar" role="status"><strong>Preview</strong> <span>' . htmlspecialchars($note, ENT_QUOTES) . '</span>'
            . ($backUrl === '' ? '' : ' <a href="' . htmlspecialchars($backUrl, ENT_QUOTES) . '">Back to editing</a>') . '</div>';
        $body = preg_replace('#<body\b[^>]*>#i', '$0' . str_replace(['\\', '$'], ['\\\\', '\\$'], $bar), $response->body, 1, $count);
        $preview = new Response($count === 1 ? (string)$body : $bar . $response->body, $response->status, $response->headers);
        $preview->headers['X-Robots-Tag'] = 'noindex, nofollow';
        $preview->headers['Cache-Control'] = 'no-store';
        return $preview;
    }

    /**
     * A person's page at /author/<slug>: their picture, bio and website, then their articles (what the viewer may
     * see), drawn with the theme's page template like a category. Everyone whose role has `author.page`, and anyone
     * else with a published article, has one; members without articles, and banned people, don't.
     */
    public function Author(Request $request, string $slug): Response
    {
        $user = $this->users?->FindBySlug($slug);
        if ($user === null || ($user['status'] ?? 'active') !== 'active')
            return $this->NotFound($request);
        if (!$this->viewer->Sees(null))
            return $this->Restricted($request);
        $count = $this->articles->CountPublished(null, (int)$user['id']);
        if ($count === 0 && !Roles::Can($user, 'author.page'))
            return $this->NotFound($request);
        $content = Present::Author($user, $count, $request);
        $feed = $this->Feed($request, 0, $content['url'], null, 'newest', (int)$user['id']);
        if ($feed === null)
            return $this->NotFound($request);
        return $this->Render($request, 'page', ['content' => $content, 'hasNeighbours' => false] + $feed, 200, 'page');
    }

    /** A page at /<slug>. The front page lives at / only. */
    public function Page(Request $request, string $slug): Response
    {
        $page = $this->pages?->FindPublished($slug);
        if ($page === null)
            return $this->NotFound($request);
        if ((int)$page['id'] === (int)$this->settings->Get('front_page'))
            return Response::Redirect($request->Url('/'));
        if (!$this->viewer->Sees($this->viewer->PageLevel($page)))
            return $this->Restricted($request);
        return $this->ShowPage($request, $page, false);
    }

    private function ShowPage(Request $request, array $page, bool $front): Response
    {
        $page['body_html'] = $this->Body($request, $page['body_html'], 'page', (int)$page['id'], $front ? $request->Url('/') : $request->Url('/' . rawurlencode($page['slug'])));
        if ($this->contactForm !== null && (int)$page['id'] > 0 && (int)$page['id'] === (int)$this->settings->Get('contact_page'))
            $page['body_html'] .= ($this->contactForm)($request);
        $content = Present::Page($page, $request, $front);
        if ((int)$page['id'] === 0)
            $content['editUrl'] = '#';   // a preview of a page never saved
        $variables = ['content' => $content, 'hasNeighbours' => false];
        if ($content['feed'])
        {
            // A feed of some categories (and their sub-categories): one keeps its own order, several are newest first.
            // None chosen, or only deleted ones = every article.
            $chosen = array_values(array_filter(array_map(fn(int $id) => $this->categories?->Find($id), PageRepository::FeedCategories($page['options']))));
            $ids = $chosen === [] ? null : array_values(array_unique(array_merge(...array_map(fn(array $c) => $this->categories->Family($c['id']), $chosen))));
            $feed = $this->Feed($request, (int)($page['options']['per_page'] ?? 0), $content['url'], $ids, count($chosen) === 1 ? $chosen[0]['sort'] : 'newest');
            if ($feed === null)
                return $this->NotFound($request);
            $variables += $feed;
        }
        return $this->Render($request, 'page', $variables, 200, $front ? 'home' : 'page');
    }

    /** A category's page at /category/<slug>: drawn with the theme's page template, like a feed page. */
    public function Category(Request $request, string $slug): Response
    {
        $category = $this->categories?->FindBySlug($slug);
        if ($category === null)
        {
            // One the viewer may not see (the list leaves it out) or none at all.
            foreach ($this->categories?->Everything() ?? [] as $hidden)
                if ($hidden['slug'] === $slug)
                    return $this->Restricted($request);
            return $this->NotFound($request);
        }
        $children = $this->categories->Children($category['id']);
        $parent = $category['parent_id'] === null ? null : $this->categories->Find($category['parent_id']);
        $content = Present::Category($category, $children, $parent, $request);
        $feed = $this->Feed($request, 0, $content['url'], $this->categories->Family($category['id']), $category['sort']);
        if ($feed === null)
            return $this->NotFound($request);
        return $this->Render($request, 'page', ['content' => $content, 'hasNeighbours' => false] + $feed, 200, 'page');
    }

    /**
     * A feed's articles and pagination, or null for a page number past the end.
     *
     * @param int[]|null $categories
     */
    private function Feed(Request $request, int $perPage, string $url, ?array $categories, string $sort, ?int $author = null): ?array
    {
        $perPage = $perPage ?: max(1, (int)$this->settings->Get('per_page'));
        $total = $this->articles->CountPublished($categories, $author);
        $number = max(1, (int)$request->Query('page', '1'));
        if ($number > 1 && ($number - 1) * $perPage >= $total)
            return null;
        return [
            'articles' => Present::Articles($this->articles->Published($number, $perPage, $categories, $sort, $author), $request),
            'pagination' => Present::Pagination($number, $total, $perPage, $url),
        ];
    }

    /**
     * Something the viewer may not see. A visitor is asked to sign in (or join) and comes back here; someone signed
     * in without the role gets "not found", so what exists stays private.
     */
    public function Restricted(Request $request): Response
    {
        if (!$this->viewer->IsVisitor())
            return $this->NotFound($request);
        $e = fn(string $text) => htmlspecialchars($text, ENT_QUOTES);
        $next = $request->route === '/' ? '' : '?next=' . rawurlencode($request->route);
        $join = AccountController::RegistrationOpen($this->settings)
            ? ' or <a class="xp-restricted-join" href="' . $e($request->Url('/join') . $next) . '">join</a>' : '';
        $body = '<p class="xp-restricted">This is for people signed in to ' . $e((string)$this->settings->Get('title')) . '.</p>'
            . '<p class="xp-restricted-links"><a class="xp-restricted-signin" href="' . $e($request->Url('/signin') . $next) . '">Sign in</a>' . $join . ' to see it.</p>';
        $content = Present::Page([
            'id' => 0, 'slug' => ltrim($request->route, '/'), 'title' => 'Sign in to see this', 'description' => '',
            'kind' => PageRepository::CONTENT, 'body_html' => $body, 'updated_at' => \Xepress\Database\Clock::Now(),
        ], $request);
        $content['url'] = $request->Url($request->route);
        $content['editUrl'] = '';
        return $this->Render($request, 'page', ['content' => $content, 'hasNeighbours' => false, 'title' => 'Sign in to see this'], 403, 'page');
    }

    public function NotFound(Request $request): Response
    {
        return $this->Render($request, 'not-found', [], 404);
    }
}
