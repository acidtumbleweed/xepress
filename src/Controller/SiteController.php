<?php

namespace Xepress\Controller;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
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
    ) {}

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
            return $this->ShowPage($request, $page, true);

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

        $neighbours = $this->articles->Neighbours($row);
        $link = fn(?array $n) => $n === null ? null : ['title' => $n['title'], 'url' => $request->Url('/article/' . rawurlencode($n['slug']))];

        return $this->Render($request, 'article', [
            'article' => Present::Article($row, $request),
            'newer' => $link($neighbours['newer']),
            'older' => $link($neighbours['older']),
            'hasNeighbours' => $neighbours['newer'] !== null || $neighbours['older'] !== null,
        ]);
    }

    /** A page at /<slug>. The front page lives at / only. */
    public function Page(Request $request, string $slug): Response
    {
        $page = $this->pages?->FindPublished($slug);
        if ($page === null)
            return $this->NotFound($request);
        if ((int)$page['id'] === (int)$this->settings->Get('front_page'))
            return Response::Redirect($request->Url('/'));
        return $this->ShowPage($request, $page, false);
    }

    private function ShowPage(Request $request, array $page, bool $front): Response
    {
        $content = Present::Page($page, $request, $front);
        $variables = ['content' => $content, 'hasNeighbours' => false];
        if ($content['feed'])
        {
            $perPage = (int)($page['options']['per_page'] ?? 0) ?: max(1, (int)$this->settings->Get('per_page'));
            $total = $this->articles->CountPublished();
            $number = max(1, (int)$request->Query('page', '1'));
            if ($number > 1 && ($number - 1) * $perPage >= $total)
                return $this->NotFound($request);
            $variables['articles'] = Present::Articles($this->articles->Published($number, $perPage), $request);
            $variables['pagination'] = Present::Pagination($number, $total, $perPage, $content['url']);
        }
        return $this->Render($request, 'page', $variables, 200, $front ? 'home' : 'page');
    }

    public function NotFound(Request $request): Response
    {
        return $this->Render($request, 'not-found', [], 404);
    }
}
