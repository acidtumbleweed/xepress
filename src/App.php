<?php

namespace Xepress;

use Xepress\Content\MediaStore;
use Xepress\Content\Menu;
use Xepress\Controller\AdminController;
use Xepress\Controller\AppearanceController;
use Xepress\Controller\ContentController;
use Xepress\Controller\InstallController;
use Xepress\Controller\MediaController;
use Xepress\Controller\CategoriesController;
use Xepress\Controller\PagesController;
use Xepress\Controller\PluginController;
use Xepress\Controller\PluginsController;
use Xepress\Controller\SiteController;
use Xepress\Controller\ToolsController;
use Xepress\Database\Database;
use Xepress\Database\Schema;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Http\Router;
use Xepress\Plugin\Api as PluginApi;
use Xepress\Plugin\PluginInfo;
use Xepress\Plugin\Plugins;
use Xepress\Plugin\Registry;
use Xepress\Theme\Blocks;
use Xepress\Repository\AdminLog;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\MediaFolderRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\PluginRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\CodeGate;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\Theme\SiteTheme;
use Xepress\Theme\Themes;
use Xepress\View\View;

/**
 * The application: turns a Request into a Response. public/index.php is just App::Load(...)->Handle(...)->Send().
 */
final class App
{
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
            if (!is_file($this->config->Build() . '/admin/dashboard.php') || !(new Themes($this->config))->IsBuilt(Themes::DEFAULT))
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
            'today' => gmdate('l, F j, Y'),
            'version' => Config::VERSION,
            'bulma' => $request->assetBase . '/plugins/bulma/bulma.min.css',
        ]);

        if (!$this->config->Installed())
        {
            $install = new InstallController($this->config, $this->session, $view, fn(Config $c) => $this->config = $c, $this->realUploads);
            return $request->IsPost() && $request->route === '/install'
                ? $install->Install($request, $csrf)
                : ($request->route === '/install' ? $install->Form($request) : Response::Redirect($request->Url('/install')));
        }

        // Theme assets need no database or session: answer them first.
        if ($request->method === 'GET' && preg_match('#^/theme/([a-z0-9-]+)/[a-z0-9]+/(.+)$#', $request->route, $m))
        {
            $themes = new Themes($this->config);
            $asset = $themes->Asset($m[1], $m[2]);
            return $asset === null ? Response::Text('Not found', 404) : new Response((string)file_get_contents($asset['file']), 200, [
                'Content-Type' => $asset['type'],
                'Cache-Control' => 'public, max-age=31536000, immutable',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:",
            ]);
        }

        // Plugin assets, like theme assets, need no database or session.
        if ($request->method === 'GET' && preg_match('#^/plugin/([a-z0-9-]+)/[a-z0-9]+/(.+)$#', $request->route, $m))
        {
            $asset = (new Plugins($this->config))->Asset($m[1], $m[2]);
            return $asset === null ? Response::Text('Not found', 404) : new Response((string)file_get_contents($asset['file']), 200, [
                'Content-Type' => $asset['type'],
                'Cache-Control' => 'public, max-age=31536000, immutable',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:",
            ]);
        }

        $db = $this->Database();
        $users = new UserRepository($db);
        $articles = new ArticleRepository($db);
        $settings = new SettingsRepository($db);
        $auth = new Auth($this->session, $users);

        $menu = [
            ['text' => 'Articles', 'url' => $request->Url('/admin')],
            ['text' => 'Pages', 'url' => $request->Url('/admin/pages')],
            ['text' => 'Media', 'url' => $request->Url('/admin/media')],
            ['text' => 'Appearance', 'url' => $request->Url('/admin/appearance')],
            ['text' => 'Plugins', 'url' => $request->Url('/admin/plugins')],
            ['text' => 'Tools', 'url' => $request->Url('/admin/tools')],
            ['text' => 'Settings', 'url' => $request->Url('/admin/settings')],
        ];
        $view->Share('site', $settings->All())->Share('user', $auth->User())->Share('adminMenu', $menu);
        // Where the site lives ("/blog", "/blog/index.php"), remembered from a signed-in request so the command line
        // (content import) can write links that work here. Visitors' requests don't count: their address is theirs.
        if ($auth->User() !== null && ($settings->Get('site_base') !== $request->base || $settings->Get('site_asset_base') !== $request->assetBase))
            $settings->Save(['site_base' => $request->base, 'site_asset_base' => $request->assetBase]);
        if (str_starts_with($request->route, '/admin'))
            $view->Share('path', self::MenuSection($menu, $request->Url($request->route)));

        $media = new MediaRepository($db);
        $themes = new Themes($this->config);
        // Plugins: every enabled one registers what it adds, on every request (docs/PLUGINS.md).
        $pluginManager = new Plugins($this->config);
        $registry = new Registry();
        $pluginManager->Boot($registry, fn(PluginInfo $plugin) => new PluginApi($plugin, $registry, $settings, $this->config, $request, $auth->User(),
            \Closure::fromCallable(fn() => $pluginManager->Rebuild($plugin))));
        Blocks::SetPluginComponents($registry->components);
        $view->Share('pluginEditor', View::Html(
            '<script type="application/json" id="xp-components" data-preview="' . htmlspecialchars($request->Url('/admin/components/preview'), ENT_QUOTES) . '">' . json_encode($registry->EditorComponents(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . "</script>\n"
            . $registry->AssetTags('editor')));

        $pages = new PageRepository($db);
        $categories = new CategoryRepository($db);
        $menu = new Menu($settings, $pages, $categories);
        $siteTheme = new SiteTheme($themes, $settings, $media, $articles, $menu, $registry, $categories);
        $site = new SiteController($articles, $settings, $view, $siteTheme, $auth->User() !== null, $pages, $registry, $categories);
        $admin = new AdminController($articles, $settings, $users, $auth, $csrf, $this->session, $view,
            $media, $categories);
        $categoriesAdmin = new CategoriesController($categories, $auth, $csrf, $this->session, $view);
        $mediaAdmin = new MediaController($media, new MediaFolderRepository($db), new MediaStore($this->config->Uploads(), 25 * 1024 * 1024, $this->realUploads),
            $auth, $csrf, $this->session, $view);

        $pagesAdmin = new PagesController($pages, $menu, $settings, $auth, $csrf, $this->session, $view, $siteTheme, $categories);
        $gate = new CodeGate($this->config, $auth, new AdminLog($db));
        $tools = new ToolsController($this->config, $auth, $csrf, $this->session, $view, $gate);
        $content = new ContentController($db, $this->config, $auth, $csrf, $this->session, $view, new AdminLog($db), $this->realUploads);
        $appearance = new AppearanceController($siteTheme, $media, $auth, $csrf, $this->session, $view, $gate);
        $pluginDirectory = new PluginRepository($db);
        $plugins = new PluginsController($pluginDirectory, $siteTheme, $auth, $csrf, $this->session, $view, $gate, $this->realUploads);
        $pluginAdmin = new PluginController($pluginManager, $registry, $pluginDirectory, $settings, $auth, $csrf, $this->session, $view, $gate, $this->realUploads);

        $router = (new Router())
            ->Get('/', fn() => $site->Home($request))
            ->Get('/article/{slug}', fn(array $p) => $site->Article($request, $p['slug']))
            ->Get('/category/{slug}', fn(array $p) => $site->Category($request, $p['slug']))
            ->Get('/install', fn() => Response::Redirect($request->Url('/')))
            ->Get('/admin/login', fn() => $admin->LoginForm($request))
            ->Post('/admin/login', fn() => $admin->Login($request))
            ->Post('/admin/logout', fn() => $admin->Logout($request))
            ->Get('/admin', fn() => $admin->Dashboard($request))
            ->Get('/admin/articles/new', fn() => $admin->NewArticle($request))
            ->Post('/admin/articles', fn() => $admin->Save($request, null))
            ->Get('/admin/articles/categories', fn() => $categoriesAdmin->Index($request))
            ->Post('/admin/articles/categories', fn() => $categoriesAdmin->Save($request, null))
            ->Post('/admin/articles/categories/{id}', fn(array $p) => $categoriesAdmin->Save($request, (int)$p['id']))
            ->Post('/admin/articles/categories/{id}/delete', fn(array $p) => $categoriesAdmin->Delete($request, (int)$p['id']))
            ->Get('/admin/articles/{id}/edit', fn(array $p) => $admin->EditArticle($request, (int)$p['id']))
            ->Post('/admin/articles/{id}', fn(array $p) => $admin->Save($request, (int)$p['id']))
            ->Post('/admin/articles/{id}/delete', fn(array $p) => $admin->Delete($request, (int)$p['id']))
            ->Get('/admin/pages', fn() => $pagesAdmin->Index($request))
            ->Get('/admin/pages/new', fn() => $pagesAdmin->New($request))
            ->Post('/admin/pages', fn() => $pagesAdmin->Save($request, null))
            ->Get('/admin/pages/menu', fn() => $pagesAdmin->Menu($request))
            ->Post('/admin/pages/menu', fn() => $pagesAdmin->SaveMenu($request))
            ->Post('/admin/pages/menu/place', fn() => $pagesAdmin->PlaceMenu($request))
            ->Get('/admin/pages/{id}/edit', fn(array $p) => $pagesAdmin->Edit($request, (int)$p['id']))
            ->Post('/admin/pages/{id}', fn(array $p) => $pagesAdmin->Save($request, (int)$p['id']))
            ->Post('/admin/pages/{id}/delete', fn(array $p) => $pagesAdmin->Delete($request, (int)$p['id']))
            ->Get('/admin/media', fn() => $mediaAdmin->Index($request))
            ->Post('/admin/media', fn() => $mediaAdmin->Upload($request))
            ->Post('/admin/media/folders', fn() => $mediaAdmin->CreateFolder($request))
            ->Post('/admin/media/folders/{id}', fn(array $p) => $mediaAdmin->UpdateFolder($request, (int)$p['id']))
            ->Post('/admin/media/folders/{id}/delete', fn(array $p) => $mediaAdmin->DeleteFolder($request, (int)$p['id']))
            ->Post('/admin/media/move', fn() => $mediaAdmin->Move($request))
            ->Post('/admin/media/delete', fn() => $mediaAdmin->DeleteMany($request))
            ->Post('/admin/media/restore', fn() => $mediaAdmin->Restore($request))
            ->Post('/admin/media/purge', fn() => $mediaAdmin->Purge($request))
            ->Post('/admin/media/{id}', fn(array $p) => $mediaAdmin->Update($request, (int)$p['id']))
            ->Post('/admin/media/{id}/delete', fn(array $p) => $mediaAdmin->Delete($request, (int)$p['id']))
            ->Get('/admin/appearance', fn() => $appearance->Index($request))
            ->Post('/admin/appearance/{slug}/activate', fn(array $p) => $appearance->Activate($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/copy', fn(array $p) => $appearance->Copy($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/delete', fn(array $p) => $appearance->Delete($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/build', fn(array $p) => $appearance->Rebuild($request, $p['slug']))
            ->Get('/admin/appearance/{slug}/customize', fn(array $p) => $appearance->Customize($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/customize', fn(array $p) => $appearance->SaveCustomize($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/customize/reset', fn(array $p) => $appearance->ResetCustomize($request, $p['slug']))
            ->Get('/admin/appearance/{slug}/layout', fn(array $p) => $appearance->Layout($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/layout', fn(array $p) => $appearance->SaveLayout($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/layout/reset', fn(array $p) => $appearance->ResetLayout($request, $p['slug']))
            ->Get('/admin/appearance/{slug}/editor', fn(array $p) => $appearance->Editor($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/editor', fn(array $p) => $appearance->SaveFile($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/editor/new', fn(array $p) => $appearance->NewFile($request, $p['slug']))
            ->Post('/admin/appearance/{slug}/editor/delete', fn(array $p) => $appearance->DeleteFile($request, $p['slug']))
            ->Post('/admin/confirm', fn() => $appearance->Confirm($request))
            ->Get('/admin/plugins', fn() => $pluginAdmin->Index($request))
            ->Post('/admin/plugins/upload', fn() => $pluginAdmin->Upload($request))
            ->Post('/admin/components/preview', fn() => $pluginAdmin->Preview($request, $siteTheme->Components($siteTheme->Active(), $request)))
            ->Get('/admin/plugins/themes', fn() => $plugins->Index($request))
            ->Post('/admin/plugins/themes', fn() => $plugins->SubmitTheme($request))
            ->Get('/admin/plugins/themes/{slug}/download', fn(array $p) => $plugins->DownloadTheme($request, $p['slug']))
            ->Post('/admin/plugins/{slug}/enable', fn(array $p) => $pluginAdmin->Enable($request, $p['slug']))
            ->Post('/admin/plugins/{slug}/disable', fn(array $p) => $pluginAdmin->Disable($request, $p['slug']))
            ->Post('/admin/plugins/{slug}/delete', fn(array $p) => $pluginAdmin->Delete($request, $p['slug']))
            ->Get('/admin/plugins/{slug}/settings', fn(array $p) => $pluginAdmin->Settings($request, $p['slug']))
            ->Post('/admin/plugins/{slug}/settings', fn(array $p) => $pluginAdmin->Settings($request, $p['slug']))
            ->Get('/admin/plugins/{slug}', fn(array $p) => $pluginAdmin->Page($request, $p['slug']))
            ->Post('/admin/plugins/{slug}', fn(array $p) => $pluginAdmin->Page($request, $p['slug']))
            ->Get('/admin/plugins/{slug}/{page}', fn(array $p) => $pluginAdmin->Page($request, $p['slug'], $p['page']))
            ->Post('/admin/plugins/{slug}/{page}', fn(array $p) => $pluginAdmin->Page($request, $p['slug'], $p['page']))
            ->Get('/admin/tools', fn() => $tools->Index($request))
            ->Post('/admin/tools', fn() => $tools->Run($request))
            ->Get('/admin/tools/content', fn() => $content->Index($request))
            ->Post('/admin/tools/content/check', fn() => $content->Check($request))
            ->Post('/admin/tools/content/import', fn() => $content->Import($request))
            ->Post('/admin/tools/content/cancel', fn() => $content->Cancel($request))
            ->Get('/admin/tools/content/export', fn() => $content->Export($request))
            ->Get('/admin/settings', fn() => $admin->Settings($request))
            ->Post('/admin/settings', fn() => $admin->SaveSettings($request))
            ->Add('GET', '/p/{plugin}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], '/'))
            ->Add('POST', '/p/{plugin}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], '/'))
            ->Add('GET', '/p/{plugin}/{path*}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], $p['path']))
            ->Add('POST', '/p/{plugin}/{path*}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], $p['path']))
            ->Get('/{slug}', fn(array $p) => $site->Page($request, $p['slug']));   // pages: keep this last

        $match = $router->Match($request->method, $request->route);
        if ($match !== null)
            return $match[0]($match[1]);

        return $router->Exists($request->route) ? Response::Text('Method not allowed', 405) : $site->NotFound($request);
    }

    /** The admin menu item a page belongs to: the longest menu URL the page's URL starts with. */
    private static function MenuSection(array $menu, string $url): string
    {
        $best = '';
        foreach ($menu as $item)
            if (($url === $item['url'] || str_starts_with($url, rtrim($item['url'], '/') . '/')) && strlen($item['url']) > strlen($best))
                $best = $item['url'];
        return $best === '' ? $url : $best;
    }

    /**
     * Brings the database up to date with database/ (see database/README.md), backing SQLite up to storage/backups/
     * first. A lock keeps two requests from upgrading at once. Returns what was done (empty when nothing was needed).
     *
     * @return string[]
     */
    public static function Upgrade(Database $db, Config $config, ?callable $log = null): array
    {
        $pdo = $db->Pdo();
        if (!Schema::NeedsUpgrade($pdo, $db->Driver()))
            return [];

        $lock = @fopen($config->storage . '/upgrade.lock', 'c');
        if ($lock !== false)
            flock($lock, LOCK_EX);
        try
        {
            $file = $config->DatabaseFile();
            return Schema::Upgrade($pdo, $db->Driver(), fn() => Schema::BackupSqlite($pdo, $file, $config->storage . '/backups'), $log)['steps'];
        }
        finally
        {
            if ($lock !== false)
            {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function Database(): Database
    {
        if ($this->db === null)
        {
            $this->db = Database::Sqlite($this->config->DatabaseFile());
            self::Upgrade($this->db, $this->config);   // cheap when up to date; updates apply themselves
        }
        return $this->db;
    }
}
