<?php

namespace Xepress\Controller;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * The public site. Its pages (views/pages/site/*) are one line each: the theme draws everything.
 */
final class SiteController
{
    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly SettingsRepository $settings,
        private readonly View $view
    ) {}

    public function Home(Request $request): Response
    {
        $perPage = max(1, (int)$this->settings->Get('per_page'));
        $total = $this->articles->CountPublished();
        $page = max(1, (int)$request->Query('page', '1'));
        if ($page > 1 && ($page - 1) * $perPage >= $total)
            return $this->NotFound($request);

        return $this->view->Render('site/home', [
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

        return $this->view->Render('site/article', [
            'article' => Present::Article($row, $request),
            'newer' => $link($neighbours['newer']),
            'older' => $link($neighbours['older']),
            'hasNeighbours' => $neighbours['newer'] !== null || $neighbours['older'] !== null,
        ]);
    }

    public function NotFound(Request $request): Response
    {
        return $this->view->Render('site/not-found', [], 404);
    }
}
