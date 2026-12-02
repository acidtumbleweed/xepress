<?php

namespace Xepress;

use Xepress\Content\MediaStore;
use Xepress\Controller\AdminController;
use Xepress\Controller\InstallController;
use Xepress\Controller\SiteController;
use Xepress\Database\Database;
use Xepress\Database\Migrations;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Http\Router;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\View;

/**
 * The application: turns a Request into a Response. public/index.php is just App::Load(...)->Handle(...)->Send().
 */
final class App
{
    public const THEME = 'xepress-default';

    private ?Database $db = null;

    /**
     * @param bool $realUploads False only in tests, where "uploaded" files are ordinary files.
     */
    public function __construct(
        private Config $config,
        private readonly Session $session,
        private readonly bool $realUploads = true
    ) {}

    public function Handle(Request $request): Response
    {
        try
        {
            if (!is_file($this->config->Build() . '/site/home.php'))
                return Response::Text("xepress hasn't been built yet. Run `composer install` (or `php bin/xepress build`) in " . $this->config->root . '.', 503);

            $response = $this->Route($request);
            $response->headers += [
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'strict-origin-when-cross-origin',
            ];
            if (str_starts_with($request->route, '/admin') || str_starts_with($request->route, '/install'))
                $response->headers += ['X-Frame-Options' => 'DENY', 'Cache-Control' => 'no-store'];
            return $response;
        }
        catch (\Throwable $e)
        {
            error_log('xepress: ' . $e);
            return Response::Text($this->config->debug ? (string)$e : 'Something went wrong. The error has been logged.', 500);
        }
    }

    private function Route(Request $request): Response
    {
        $csrf = new Csrf($this->session);
        $view = new View($this->config->Build(), [
            'base' => $request->base,
            'home' => $request->Url('/'),
            'assets' => $request->assetBase,
            'path' => $request->Url($request->route),
            'csrf' => $csrf->Token(),
            'flash' => $this->session->TakeFlash(),
            'year' => (int)gmdate('Y'),
            'version' => Config::VERSION,
            'theme' => ['assets' => $request->assetBase . '/plugins/' . self::THEME],
            'bulma' => $request->assetBase . '/plugins/bulma/bulma.min.css',
        ]);

        if (!$this->config->Installed())
        {
            $install = new InstallController($this->config, $this->session, $view, fn(Config $c) => $this->config = $c);
            return $request->IsPost() && $request->route === '/install'
                ? $install->Install($request, $csrf)
                : ($request->route === '/install' ? $install->Form($request) : Response::Redirect($request->Url('/install')));
        }

        $db = $this->Database();
        $users = new UserRepository($db);
        $articles = new ArticleRepository($db);
        $settings = new SettingsRepository($db);
        $auth = new Auth($this->session, $users);

        $view->Share('site', $settings->All())->Share('user', $auth->User())->Share('adminMenu', [
            ['text' => 'Articles', 'url' => $request->Url('/admin')],
            ['text' => 'New article', 'url' => $request->Url('/admin/articles/new')],
            ['text' => 'Media', 'url' => $request->Url('/admin/media')],
            ['text' => 'Settings', 'url' => $request->Url('/admin/settings')],
        ]);

        $site = new SiteController($articles, $settings, $view);
        $admin = new AdminController($articles, $settings, $users, $auth, $csrf, $this->session, $view,
            new MediaRepository($db), new MediaStore($this->config->Uploads(), 25 * 1024 * 1024, $this->realUploads));

        $router = (new Router())
            ->Get('/', fn() => $site->Home($request))
            ->Get('/article/{slug}', fn(array $p) => $site->Article($request, $p['slug']))
            ->Get('/install', fn() => Response::Redirect($request->Url('/')))
            ->Get('/admin/login', fn() => $admin->LoginForm($request))
            ->Post('/admin/login', fn() => $admin->Login($request))
            ->Post('/admin/logout', fn() => $admin->Logout($request))
            ->Get('/admin', fn() => $admin->Dashboard($request))
            ->Get('/admin/articles/new', fn() => $admin->NewArticle($request))
            ->Post('/admin/articles', fn() => $admin->Save($request, null))
            ->Get('/admin/articles/{id}/edit', fn(array $p) => $admin->EditArticle($request, (int)$p['id']))
            ->Post('/admin/articles/{id}', fn(array $p) => $admin->Save($request, (int)$p['id']))
            ->Post('/admin/articles/{id}/delete', fn(array $p) => $admin->Delete($request, (int)$p['id']))
            ->Get('/admin/media', fn() => $admin->Media($request))
            ->Post('/admin/media', fn() => $admin->Upload($request))
            ->Post('/admin/media/{id}', fn(array $p) => $admin->UpdateMedia($request, (int)$p['id']))
            ->Post('/admin/media/{id}/delete', fn(array $p) => $admin->DeleteMedia($request, (int)$p['id']))
            ->Get('/admin/settings', fn() => $admin->Settings($request))
            ->Post('/admin/settings', fn() => $admin->SaveSettings($request));

        $match = $router->Match($request->method, $request->route);
        if ($match !== null)
            return $match[0]($match[1]);

        return $router->Exists($request->route) ? Response::Text('Method not allowed', 405) : $site->NotFound($request);
    }

    private function Database(): Database
    {
        if ($this->db === null)
        {
            $this->db = Database::Sqlite($this->config->DatabaseFile());
            Migrations::Run($this->db);   // cheap when up to date; upgrades apply themselves
        }
        return $this->db;
    }
}
