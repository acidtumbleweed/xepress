<?php

namespace Xepress;

use Xepress\Content\MediaStore;
use Xepress\Content\Menu;
use Xepress\Controller\AccountController;
use Xepress\Controller\ContactController;
use Xepress\Controller\EmailController;
use Xepress\Mail\MailConfig;
use Xepress\Mail\Mailer;
use Xepress\Mail\Templates;
use Xepress\Mail\Tokens;
use Xepress\Repository\ContactRepository;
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
use Xepress\Controller\UpdatesController;
use Xepress\Update\Updater;
use Xepress\Controller\UsersController;
use Xepress\Controller\SitesController;
use Xepress\Sites\SharedAccounts;
use Xepress\Sites\Sites;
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
use Xepress\Security\RateLimit;
use Xepress\Security\Roles;
use Xepress\Security\Visibility;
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
            if ($this->config->IsSub())
            {
                // The admin's styles and scripts are the main site's (sub/<name>/assets and plugins are links to them;
                // where the server can't follow links, they're served from here).
                if ($request->method === 'GET' && ($file = $this->SharedAsset($request->route)) !== null)
                    return $file;
                $this->BuildSubSite();
            }
            elseif (PHP_SAPI !== 'cli')
                $this->BuildAfterPull();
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
        catch (\Xepress\View\NotBuilt $e)
        {
            error_log('xepress: ' . $e->getMessage());
            return Response::Text($e->getMessage() . ' The code is newer than the last build: run `php bin/xepress build`'
                . ($this->config->IsSub() ? ' --site=' . $this->config->SiteName() : '') . ' in ' . $this->config->root
                . ' (on a server, as the web server\'s user: sudo -u www-data php bin/xepress build).', 503);
        }
        catch (\Throwable $e)
        {
            error_log('xepress: ' . $e);
            return Response::Text($this->config->debug ? (string)$e : 'Something went wrong. The error has been logged.', 500);
        }
    }

    private function Route(Request $request): Response
    {
        $csrf = new Csrf($this->session, $this->config->SiteName());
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
            'bulma' => $request->assetBase . '/plugins/acidtumbleweed/phpxe-bulma/bulma.min.css',
        ]);

        // Desktop mode (a phpxe-desktop app for the person at this computer): installs itself, no form.
        $desktop = \Xepress\Desktop\Desktop::On($request);
        if (!$this->config->Installed() && $desktop)
            $this->config = \Xepress\Desktop\Desktop::Install($this->config, $request);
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
        // This site's roles (the defaults with the owner's changes): Roles answers who may do what from them.
        (new \Xepress\Repository\RoleRepository($db))->Load();
        $users = new UserRepository($db);
        $articles = new ArticleRepository($db);
        $settings = new SettingsRepository($db);
        // A sub-site's accounts are the main site's (signing in and joining happen there); its roles are its own.
        $shared = $this->config->IsSub() ? new SharedAccounts($this->config, $users) : null;
        $auth = new Auth($this->session, $users, $shared);
        // Desktop mode signs the owner in (or asks for the app lock's passphrase) before anything else.
        $desktopController = $desktop && $shared === null ? new \Xepress\Controller\DesktopController($this->config, $db, $users, $auth, $csrf,
            $this->session, $view, \Closure::fromCallable(function (Config $c) { $this->config = $c; })) : null;
        if ($desktopController !== null && ($answer = $desktopController->Gate($request)) !== null)
            return $answer;
        $sites = $this->config->IsSub() ? null : new Sites($this->config);


        $media = new MediaRepository($db);
        $themes = new Themes($this->config);
        // Plugins: every enabled one registers what it adds, on every request (docs/PLUGINS.md).
        $pluginManager = new Plugins($this->config);
        $registry = new Registry();
        // Plugins file reports through the same controller as the site's form (made further down).
        $reportsController = null;
        $fileReport = function (string $kind, string $id, string $reason, string $note) use (&$reportsController): ?int {
            return $reportsController?->File($kind, $id, $reason, $note);
        };
        $gate = new CodeGate($this->config, $auth, new AdminLog($db));
        // Plugins' pages are drawn by the site controller (made further down).
        $siteController = null;
        $pluginSite = new \Xepress\Plugin\SiteServices(
            \Closure::fromCallable(function (PluginInfo $plugin, string $title, string $view, array $variables, array $options) use (&$siteController, $request): Response {
                return $siteController->PluginPage($request, $plugin, $title, $view, $variables, $options);
            }),
            \Closure::fromCallable(function () use (&$siteController, $request): Response {
                return $siteController->NotFound($request);
            }),
            $csrf, $this->config->Uploads(), $this->realUploads, new \Xepress\Storage\Quota($this->config),
            \Closure::fromCallable(fn(string $slug) => (bool)$db->Value('SELECT 1 FROM pages WHERE slug = ?', [$slug])));
        $makePluginApi = fn(PluginInfo $plugin) => new PluginApi($plugin, $registry, $settings, $this->config, $request, $auth->User(),
            \Closure::fromCallable(fn() => $pluginManager->Rebuild($plugin)), $users, \Closure::fromCallable($fileReport), $media, $gate, $pluginSite);
        $pluginManager->Boot($registry, $makePluginApi);
        PageRepository::$taken = array_values($registry->addresses);
        // The admin menu: only what the signed-in person's role can open, in groups (MenuGroups).
        $menuItem = fn(string $group, string $text, string $route, string $key = '') => ['group' => $group, 'text' => $text,
            'url' => $request->Url($route), 'can' => Roles::ForRoute($route), 'key' => $key, 'count' => 0, 'note' => ''];
        $menu = array_values(array_filter(array_filter([
            $menuItem('Content', 'Articles', '/admin'),
            $menuItem('Content', 'Pages', '/admin/pages'),
            $menuItem('Content', 'Media', '/admin/media'),
            $menuItem('Community', 'Comments', '/admin/comments', 'comments'),
            $menuItem('Community', 'Reports', '/admin/reports', 'reports'),
            $menuItem('Community', 'Messages', '/admin/messages', 'messages'),
            $menuItem('Community', 'People', '/admin/users'),
            $menuItem('Analytics', 'Analytics', '/admin/analytics'),
            $menuItem('Site', 'Appearance', '/admin/appearance'),
            $menuItem('Site', 'Plugins', '/admin/plugins'),
            $menuItem('Site', 'Settings', '/admin/settings'),
            $menuItem('Site', 'Tools', '/admin/tools', 'tools'),
            $sites === null ? null : $menuItem('Site', 'Sites', '/admin/sites'),
            $desktopController === null ? null : $menuItem('Site', 'App lock', '/admin/desktop'),
        ]), fn(array $item) => $auth->Can($item['can'])));
        // Plugins' links (Api::AdminMenu): for people who may open that page.
        foreach ($registry->adminMenu as $link)
        {
            $definition = $registry->adminPages[$link['slug']][$link['page']] ?? null;
            if ($definition !== null && ($auth->Can('plugins') || ($auth->User() !== null && $definition['allow'] !== null && ($definition['allow'])())))
                $menu[] = ['group' => $link['group'], 'text' => $link['label'], 'url' => $request->Url("/admin/plugins/{$link['slug']}" . ($link['page'] === '' ? '' : "/{$link['page']}")),
                    'can' => '', 'key' => 'plugin:' . $link['slug'], 'count' => 0, 'note' => ''];
        }
        usort($menu, fn(array $a, array $b) => array_search($a['group'], ['Content', 'Community', 'Analytics', 'Site']) <=> array_search($b['group'], ['Content', 'Community', 'Analytics', 'Site']));
        $counts = [];
        // Comments: shown while comments are on or some exist; with how many wait for this person's approval.
        if ($auth->Can(Roles::ForRoute('/admin/comments')))
        {
            $commentCounts = (new \Xepress\Repository\CommentRepository($db))->Counts(Roles::Scope($auth->User()['role'], 'comments.read') === Roles::EVERY ? null : (int)$auth->User()['id']);
            if ($settings->Get('comments') !== 'on' && array_sum($commentCounts) === 0)
                $menu = array_values(array_filter($menu, fn(array $item) => $item['key'] !== 'comments'));
            $counts['comments'] = $commentCounts['pending'];
        }
        // Reports: shown with how many things wait (and hidden while nothing was ever reported).
        if ($auth->Can(Roles::ForRoute('/admin/reports')))
        {
            $counts['reports'] = (new \Xepress\Repository\ReportRepository($db))->OpenCount();
            if ($counts['reports'] === 0 && $db->Value('SELECT 1 FROM reports LIMIT 1') === null)
                $menu = array_values(array_filter($menu, fn(array $item) => $item['key'] !== 'reports'));
        }
        if ($auth->Can('messages'))
            $counts['messages'] = (new ContactRepository($db))->Counts()['new'];
        foreach ($menu as &$entry)
            $entry['count'] = (int)($counts[$entry['key']] ?? 0);
        unset($entry);
        // The owner sees when a newer release is out (from the last check: this never calls out).
        if ($sites !== null && $auth->Can('updates') && Updater::For($this->config)->Available())
            foreach ($menu as &$entry)
                if ($entry['key'] === 'tools')
                    $entry['note'] = 'update';
        unset($entry);
        $menu = array_map(fn(array $m) => ['text' => $m['text'] . ($m['count'] > 0 ? " ({$m['count']})" : '') . ($m['note'] !== '' ? " ({$m['note']})" : '')] + $m, $menu);
        $menuSection = self::MenuSection($menu, $request->Url($request->route));
        $view->Share('site', $settings->All())->Share('user', $auth->User())->Share('adminMenu', self::MenuGroups($menu, $menuSection))
            ->Share('accountUrl', $request->Url('/account'))->Share('subSite', $shared !== null)
            ->Share('mainUrl', $shared?->MainUrl() ?? '')
            // Desktop mode: '' = a web site, open = no lock (nothing to sign out of), locked = "Lock" instead of "Sign out".
            ->Share('desktop', $desktopController === null ? '' : (\Xepress\Desktop\Desktop::Locked($this->config) ? 'locked' : 'open'))
            ->Share('account', \Xepress\Theme\AccountLinks::For($auth, $request,
                $shared?->JoinOpen() ?? AccountController::RegistrationOpen($settings), $auth->User() === null ? '' : $csrf->Token()));
        // Where the site lives ("/blog", "/blog/index.php"), remembered from a staff member's request so the command
        // line (content import) can write links that work here. Visitors' requests don't count: their address is theirs.
        if ($auth->Can('admin') && ($settings->Get('site_base') !== $request->base || $settings->Get('site_asset_base') !== $request->assetBase))
            $settings->Save(['site_base' => $request->base, 'site_asset_base' => $request->assetBase]);
        if (str_starts_with($request->route, '/admin'))
            $view->Share('path', $menuSection);
        Blocks::SetPluginComponents($registry->components);
        $view->Share('pluginEditor', View::Html(
            '<script type="application/json" id="xp-components" data-preview="' . htmlspecialchars($request->Url('/admin/components/preview'), ENT_QUOTES) . '">' . json_encode($registry->EditorComponents(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . "</script>\n"
            . $registry->AssetTags('editor')));

        $pages = new PageRepository($db);
        $categories = new CategoryRepository($db);
        $menu = new Menu($settings, $pages, $categories);
        // Who's looking: the public site only lists and shows what they may see (Security\Visibility). The admin
        // has its own rules (Roles), so it sees everything it manages.
        $viewer = new Visibility($auth->User()['role'] ?? null, (string)($settings->Get(Visibility::SETTING) ?: Visibility::PUBLIC));
        $articles->CountComments($settings->Get('comments') === 'on');
        if (!str_starts_with($request->route, '/admin'))
        {
            $articles->For($viewer);
            $categories->For($viewer);
            $pages->For($viewer);
            $menu->For($viewer);
        }
        $siteTheme = new SiteTheme($themes, $settings, $media, $articles, $menu, $registry, $categories);
        $site = new SiteController($articles, $settings, $view, $siteTheme, $auth->Can('appearance'), $pages, $registry, $categories, $viewer, $media);
        $siteController = $site;
        $admin = new AdminController($articles, $settings, $users, $auth, $csrf, $this->session, $view,
            $media, $categories, $pages);
        $categoriesAdmin = new CategoriesController($categories, $auth, $csrf, $this->session, $view, $settings);
        $quota = new \Xepress\Storage\Quota($this->config);
        $mediaAdmin = new MediaController($media, new MediaFolderRepository($db), new MediaStore($this->config->Uploads(), 25 * 1024 * 1024, $this->realUploads, $quota),
            $auth, $csrf, $this->session, $view, is_array($optimise = json_decode((string)$settings->Get('media.optimise'), true)) ? \Xepress\Content\Images::Options($optimise) : null);

        $pagesAdmin = new PagesController($pages, $menu, $settings, $auth, $csrf, $this->session, $view, $siteTheme, $categories);
        $pagesAdmin->site = $site;
        $admin->site = $site;
        $tools = new ToolsController($this->config, $auth, $csrf, $this->session, $view, $gate);
        $updater = Updater::For($this->config);
        $storageAdmin = new \Xepress\Controller\StorageController($this->config, $media, $auth, $csrf, $this->session, $view, new AdminLog($db));
        $updates = new UpdatesController($this->config, $updater, $auth, $csrf, $this->session, $view, new AdminLog($db));
        // Desktop mode: a copy of everything kept in xe-agent's drive vault (Admin → Tools → Import & export).
        $vault = $desktopController === null ? null
            : fn() => \Xepress\Desktop\DriveVault::Connect((string)getenv('PHPXE_APP_ID'), (string)((new SettingsRepository($db))->All()['title'] ?? 'xepress'), $this->config->storage . '/xe-agent.key');
        $content = new ContentController($db, $this->config, $auth, $csrf, $this->session, $view, new AdminLog($db), $this->realUploads, $vault);
        $appearance = new AppearanceController($siteTheme, $media, $auth, $csrf, $this->session, $view, $gate);
        $pluginDirectory = new PluginRepository($db);
        $plugins = new PluginsController($pluginDirectory, $siteTheme, $auth, $csrf, $this->session, $view, $gate, $this->realUploads);
        $mediaStore = new MediaStore($this->config->Uploads(), 25 * 1024 * 1024, $this->realUploads, $quota);
        // Email (storage/config.php 'mail'; links start with config 'url', never the request's Host header).
        $mailTemplates = new Templates($settings);
        $mailer = new Mailer(MailConfig::From($this->config), $mailTemplates, $settings, $db, $this->config->storage, MailConfig::Origin($this->config), $request->base);
        $account = new AccountController($users, $settings, $auth, $csrf, $this->session, $view, new RateLimit($db), $mediaStore, new AdminLog($db), $registry, $mailer, new Tokens($db),
            $sites === null ? [] : $sites->Urls());
        $contact = new ContactController(new ContactRepository($db), $settings, $pages, $auth, $csrf, $this->session, $view, new RateLimit($db), $mailer);
        $site->contactForm = fn(Request $r) => $contact->FormHtml($r);
        $commentsController = new \Xepress\Controller\CommentsController(new \Xepress\Repository\CommentRepository($db), $articles, $users, $settings,
            $auth, $csrf, $this->session, $view, new RateLimit($db), $viewer, $mailer, $shared?->MainUrl() ?? '',
            $shared?->JoinOpen() ?? AccountController::RegistrationOpen($settings));
        $site->comments = $commentsController;
        $reportsController = new \Xepress\Controller\ReportsController(new \Xepress\Repository\ReportRepository($db),
            new \Xepress\Content\ReportTargets($articles, new \Xepress\Repository\CommentRepository($db), $pages, $users, $viewer, $registry),
            new \Xepress\Repository\CommentRepository($db), $articles, $auth, $csrf, $this->session, $view, new RateLimit($db), new AdminLog($db), $registry);
        $site->users = $users;
        $analytics = new \Xepress\Analytics\Analytics($db, $this->config->storage);
        $admin->analytics = $analytics;
        $analyticsAdmin = new \Xepress\Controller\AnalyticsController($analytics, $db, $settings, $auth, $csrf, $this->session, $view, new AdminLog($db));
        $email = new EmailController($this->config, $mailer, $mailTemplates, $settings, $auth, $csrf, $this->session, $view, new AdminLog($db));
        $rolesAdmin = new \Xepress\Controller\RolesController(new \Xepress\Repository\RoleRepository($db), $auth, $csrf, $this->session, $view, new AdminLog($db));
        $people = new UsersController($users, $settings, $auth, $csrf, $this->session, $view, new AdminLog($db), $registry, $shared);
        $sitesAdmin = $sites === null ? null : new SitesController($sites, $this->config, $users, $auth, $csrf, $this->session, $view, new AdminLog($db));
        $pluginAdmin = new PluginController($pluginManager, $registry, $pluginDirectory, $settings, $auth, $csrf, $this->session, $view, $gate, $this->realUploads);
        $pluginAdmin->makeApi = \Closure::fromCallable($makePluginApi);
        $pluginAdmin->market = new \Xepress\Plugin\Marketplace($settings,
            new \Xepress\Plugin\Http($this->config->storage . '/cache/http', 'xepress/' . Config::VERSION . ' (plugins)'), $this->config->storage);

        $router = (new Router())
            ->Get('/', fn() => $site->Home($request))
            ->Get('/article/{slug}', fn(array $p) => $site->Article($request, $p['slug']))
            ->Get('/category/{slug}', fn(array $p) => $site->Category($request, $p['slug']))
            ->Get('/author/{slug}', fn(array $p) => $site->Author($request, $p['slug']))
            ->Post('/article/{slug}/comments', fn(array $p) => $commentsController->Post($request, $p['slug']))
            ->Post('/comments/{id}/delete', fn(array $p) => ctype_digit($p['id']) ? $commentsController->Delete($request, (int)$p['id']) : $site->NotFound($request))
            ->Get('/admin/comments', fn() => $commentsController->Index($request))
            ->Post('/admin/comments/{id}/status', fn(array $p) => $commentsController->Status($request, (int)$p['id']))
            ->Get('/report', fn() => $reportsController->Form($request))
            ->Post('/report', fn() => $reportsController->Send($request))
            ->Get('/admin/reports', fn() => $reportsController->Index($request))
            ->Post('/admin/reports/close', fn() => $reportsController->Close($request))
            // The beacon from public/assets/analytics.js: always "no content", counted or not.
            ->Post('/analytics/click', function () use ($settings, $analytics, $request) {
                if ($settings->Get(\Xepress\Analytics\Analytics::SETTING) !== 'off')
                    $analytics->Click($request, $request->Input('url'));
                return new Response('', 204, ['Cache-Control' => 'no-store']);
            })
            ->Get('/admin/analytics', fn() => $analyticsAdmin->Index($request))
            ->Post('/admin/analytics', fn() => $analyticsAdmin->Save($request))
            ->Get('/install', fn() => Response::Redirect($request->Url('/')));
        if ($desktopController !== null)
            $router
            ->Get('/admin/desktop', fn() => $desktopController->Settings($request))
            ->Post('/admin/desktop', fn() => $desktopController->Save($request));
        if ($shared === null)
            $router
            ->Get('/signin', fn() => $account->SignInForm($request))
            ->Post('/signin', fn() => $account->SignIn($request))
            ->Post('/signout', fn() => $account->SignOut($request))
            ->Get('/join', fn() => $account->JoinForm($request))
            ->Post('/join', fn() => $account->Join($request))
            ->Get('/account', fn() => $account->Account($request))
            ->Post('/account', fn() => $account->SaveAccount($request))
            ->Post('/account/password', fn() => $account->ChangePassword($request))
            ->Post('/account/delete', fn() => $account->Delete($request))
            ->Get('/verify/{token}', fn(array $p) => $account->Verify($request, $p['token']))
            ->Post('/account/verify', fn() => $account->ResendVerify($request))
            ->Get('/forgot', fn() => $account->ForgotForm($request))
            ->Post('/forgot', fn() => $account->Forgot($request))
            ->Get('/reset/{token}', fn(array $p) => $account->ResetForm($request, $p['token']))
            ->Post('/reset/{token}', fn(array $p) => $account->Reset($request, $p['token']));
        else
            // A sub-site: signing in, joining and everything about an account happen on the main site, which sends
            // people back here afterwards. Signing out is the shared session's, so it works here too.
            $this->AccountsOnMain($router, $request, $shared->MainUrl(), $account);
        $router
            ->Post('/contact', fn() => $contact->Send($request))
            ->Get('/admin/messages', fn() => $contact->Index($request))
            ->Get('/admin/messages/{id}', fn(array $p) => $contact->Show($request, (int)$p['id']))
            ->Post('/admin/messages/{id}/reply', fn(array $p) => $contact->Reply($request, (int)$p['id']))
            ->Post('/admin/messages/{id}/status', fn(array $p) => $contact->Status($request, (int)$p['id']))
            ->Post('/admin/messages/{id}/delete', fn(array $p) => $contact->Delete($request, (int)$p['id']))
            ->Get('/admin/email', fn() => $email->Designs($request))
            ->Post('/admin/email/design', fn() => $email->SaveDesign($request))
            ->Post('/admin/email/preview', fn() => $email->Preview($request))
            ->Get('/admin/email/{key}', fn(array $p) => $email->Edit($request, $p['key']))
            ->Post('/admin/email/{key}', fn(array $p) => $email->Save($request, $p['key']))
            ->Post('/admin/email/{key}/reset', fn(array $p) => $email->Reset($request, $p['key']))
            ->Post('/admin/email/{key}/test', fn(array $p) => $email->TestTemplate($request, $p['key']))
            ->Get('/admin/settings/email', fn() => $email->Server($request))
            ->Post('/admin/settings/email', fn() => $email->SaveServer($request))
            ->Post('/admin/settings/email/test', fn() => $email->Test($request))
            ->Get('/admin/login', fn() => Response::Redirect($request->Url('/signin') . '?next=' . rawurlencode('/admin')))
            ->Post('/admin/login', fn() => $account->SignIn($request))
            ->Post('/admin/logout', fn() => $account->SignOut($request))
            ->Get('/admin/users/roles', fn() => $rolesAdmin->Index($request))
            ->Get('/admin/users/roles/new', fn() => $rolesAdmin->Edit($request, null))
            ->Post('/admin/users/roles', fn() => $rolesAdmin->Save($request, null))
            ->Get('/admin/users/roles/{slug}', fn(array $p) => $rolesAdmin->Edit($request, $p['slug']))
            ->Post('/admin/users/roles/{slug}', fn(array $p) => $rolesAdmin->Save($request, $p['slug']))
            ->Post('/admin/users/roles/{slug}/delete', fn(array $p) => $rolesAdmin->Delete($request, $p['slug']))
            ->Post('/admin/users/roles/{slug}/restore', fn(array $p) => $rolesAdmin->Restore($request, $p['slug']))
            ->Get('/admin/users', fn() => $people->Index($request))
            ->Get('/admin/users/new', fn() => $people->New($request))
            ->Post('/admin/users', fn() => $people->Create($request))
            ->Get('/admin/users/{id}', fn(array $p) => $people->Edit($request, (int)$p['id']))
            ->Post('/admin/users/{id}', fn(array $p) => $people->Save($request, (int)$p['id']))
            ->Get('/admin', fn() => $admin->Dashboard($request))
            ->Get('/admin/articles/new', fn() => $admin->NewArticle($request))
            ->Post('/admin/articles', fn() => $admin->Save($request, null))
            ->Get('/admin/articles/categories', fn() => $categoriesAdmin->Index($request))
            ->Post('/admin/articles/categories', fn() => $categoriesAdmin->Save($request, null))
            ->Post('/admin/articles/categories/{id}', fn(array $p) => $categoriesAdmin->Save($request, (int)$p['id']))
            ->Post('/admin/articles/categories/{id}/delete', fn(array $p) => $categoriesAdmin->Delete($request, (int)$p['id']))
            ->Post('/admin/articles/preview', fn() => $admin->Preview($request, null))
            ->Get('/admin/articles/{id}/preview', fn(array $p) => $admin->Preview($request, (int)$p['id']))
            ->Post('/admin/articles/{id}/preview', fn(array $p) => $admin->Preview($request, (int)$p['id']))
            ->Get('/admin/articles/{id}/edit', fn(array $p) => $admin->EditArticle($request, (int)$p['id']))
            ->Post('/admin/articles/{id}', fn(array $p) => $admin->Save($request, (int)$p['id']))
            ->Post('/admin/articles/{id}/delete', fn(array $p) => $admin->Delete($request, (int)$p['id']))
            ->Get('/admin/pages', fn() => $pagesAdmin->Index($request))
            ->Get('/admin/pages/new', fn() => $pagesAdmin->New($request))
            ->Post('/admin/pages', fn() => $pagesAdmin->Save($request, null))
            ->Get('/admin/pages/menu', fn() => $pagesAdmin->Menu($request))
            ->Post('/admin/pages/menu', fn() => $pagesAdmin->SaveMenu($request))
            ->Post('/admin/pages/menu/place', fn() => $pagesAdmin->PlaceMenu($request))
            ->Post('/admin/pages/preview', fn() => $pagesAdmin->Preview($request, null))
            ->Get('/admin/pages/{id}/preview', fn(array $p) => $pagesAdmin->Preview($request, (int)$p['id']))
            ->Post('/admin/pages/{id}/preview', fn(array $p) => $pagesAdmin->Preview($request, (int)$p['id']))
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
            ->Post('/admin/media/optimise', fn() => $mediaAdmin->Optimise($request))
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
            ->Get('/admin/plugins/browse', fn() => $pluginAdmin->Browse($request))
            ->Post('/admin/plugins/browse/install', fn() => $pluginAdmin->MarketInstall($request))
            ->Post('/admin/plugins/sources', fn() => $pluginAdmin->Sources($request))
            // The editors ask every few minutes while open: keeps the sign-in alive, and tells them if it's gone.
            ->Get('/admin/ping', fn() => Response::Json(['ok' => $auth->User() !== null]))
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
            ->Get('/admin/tools/storage', fn() => $storageAdmin->Index($request))
            ->Post('/admin/tools/storage', fn() => $storageAdmin->Save($request))
            ->Post('/admin/tools/storage/count', fn() => $storageAdmin->Count($request))
            ->Get('/admin/tools/content', fn() => $content->Index($request))
            ->Post('/admin/tools/content/check', fn() => $content->Check($request))
            ->Post('/admin/tools/content/import', fn() => $content->Import($request))
            ->Post('/admin/tools/content/cancel', fn() => $content->Cancel($request))
            ->Get('/admin/tools/content/export', fn() => $content->Export($request))
            ->Post('/admin/tools/content/vault/save', fn() => $content->VaultSave($request))
            ->Post('/admin/tools/content/vault/load', fn() => $content->VaultLoad($request))
            ->Get('/admin/settings', fn() => $admin->Settings($request))
            ->Post('/admin/settings', fn() => $admin->SaveSettings($request));
        if ($sites !== null)
            // Only on the main site: accounts themselves (sub-sites only give roles), updating the code every site
            // runs, and the sub-sites.
            $router
                ->Post('/admin/users/{id}/delete', fn(array $p) => $people->Delete($request, (int)$p['id']))
                ->Post('/admin/users/{id}/owner', fn(array $p) => $people->Transfer($request, (int)$p['id']))
                ->Post('/admin/users/{id}/ban', fn(array $p) => $people->Ban($request, (int)$p['id']))
                ->Post('/admin/users/{id}/unban', fn(array $p) => $people->Unban($request, (int)$p['id']))
                ->Get('/admin/tools/updates', fn() => $updates->Index($request))
                ->Post('/admin/tools/updates/check', fn() => $updates->Check($request))
                ->Post('/admin/tools/updates/token', fn() => $updates->Token($request))
                ->Post('/admin/tools/updates/apply', fn() => $updates->Apply($request))
                ->Get('/admin/sites', fn() => $sitesAdmin->Index($request))
                ->Post('/admin/sites', fn() => $sitesAdmin->Create($request))
                ->Post('/admin/sites/{name}/build', fn(array $p) => $sitesAdmin->Build($request, $p['name']))
                ->Post('/admin/sites/{name}/remove', fn(array $p) => $sitesAdmin->Remove($request, $p['name']));
        $router
            ->Add('GET', '/p/{plugin}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], '/'))
            ->Add('POST', '/p/{plugin}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], '/'))
            ->Add('GET', '/p/{plugin}/{path*}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], $p['path']))
            ->Add('POST', '/p/{plugin}/{path*}', fn(array $p) => $site->PluginRoute($request, $p['plugin'], $p['path']));
        // Plugins at the addresses they claimed (Api::Address: never one a page or xepress has): /forum, /forum/...
        foreach ($registry->addresses as $plugin => $address)
            foreach (['GET', 'POST'] as $method)
                $router->Add($method, "/$address", fn() => $site->PluginRoute($request, $plugin, '/'))
                    ->Add($method, "/$address/{path*}", fn(array $p) => $site->PluginRoute($request, $plugin, $p['path']));
        $router->Get('/{slug}', fn(array $p) => $site->Page($request, $p['slug']));   // pages: keep this last

        $match = $router->Match($request->method, $request->route);
        if ($match !== null && ($refused = $this->AdminGate($request, $auth, $view, $registry)) !== null)
            return $refused;
        if ($match !== null)
        {
            $response = $match[0]($match[1]);
            // A site page someone looked at: counted for Admin → Analytics (no cookies, no addresses kept).
            if ($request->method === 'GET' && $response->status === 200 && !str_starts_with($request->route, '/admin')
                && str_starts_with($response->headers['Content-Type'] ?? 'text/html', 'text/html') && $settings->Get(\Xepress\Analytics\Analytics::SETTING) !== 'off')
                $analytics->Record($request, $auth->User());
            return $response;
        }

        return $router->Exists($request->route) ? Response::Text('Method not allowed', 405) : $site->NotFound($request);
    }

    /**
     * Every admin route is checked here before its controller runs: signed in, with a role that can open the admin,
     * and allowed the route's part of it (Roles::ROUTES; anything not listed needs `site`). Null = go ahead.
     */
    private function AdminGate(Request $request, Auth $auth, View $view, Registry $registry): ?Response
    {
        if (!str_starts_with($request->route . '/', '/admin/') || in_array($request->route, ['/admin/login', '/admin/logout'], true))
            return null;
        $user = $auth->User();
        if ($user === null)
            return $request->WantsJson()
                ? Response::Json(['ok' => false, 'error' => 'Please sign in again.'], 403)
                : Response::Redirect($request->Url('/signin') . '?next=' . rawurlencode($request->method === 'GET' ? $request->route : '/admin'));
        // A plugin's own admin page may let more people in than Plugins (Api::AdminPage's $allow).
        if (!$auth->Can('plugins') && preg_match('#^/admin/plugins/([a-z0-9-]+)(?:/([a-z0-9-]+))?/?$#', $request->route, $m)
            && ($allow = $registry->adminPages[$m[1]][$m[2] ?? '']['allow'] ?? null) !== null && $allow())
            return null;
        if (!$auth->Can('admin'))
            return Response::Redirect($request->Url('/account'));
        $need = Roles::ForRoute($request->route);
        if ($auth->Can($need))
            return null;
        // The admin's front door for someone who can't see the articles (a moderator): their first section.
        if ((rtrim($request->route, '/') ?: '/') === '/admin' && $request->method === 'GET' && ($home = Roles::Home($user)) !== null)
            return Response::Redirect($request->Url($home));
        if ($request->WantsJson())
            return Response::Json(['ok' => false, 'error' => 'Your role can\'t do that.'], 403);
        return $view->Render('admin/forbidden', ['role' => Roles::Label($user['role'])], 403);
    }

    /** A sub-site's account pages: each sends people to the same page on the main site, and back here afterwards. */
    private function AccountsOnMain(Router $router, Request $request, string $main, AccountController $account): void
    {
        $here = rtrim($this->config->Url(), '/');
        $away = function (string $path, bool $back = true) use ($request, $main, $here): Response {
            if ($main === '')
                return Response::Text('This sub-site\'s main site has no address set (its Settings → Email → Site address), so there\'s nowhere to sign in.', 503);
            $next = (string)$request->Query('next');
            $next = preg_match('#^/(?![/\\\\])[^\s]*$#', $next) ? $next : '/';
            return Response::Redirect($main . $path . ($back && $here !== '' ? '?next=' . rawurlencode($here . $next) : ''));
        };
        foreach (['/signin', '/join', '/forgot', '/account'] as $path)
        {
            $router->Get($path, fn() => $away($path, $path !== '/account' && $path !== '/forgot'));
            $router->Post($path, fn() => $away($path, false));
        }
        $router->Post('/signout', fn() => $account->SignOut($request))
            ->Get('/verify/{token}', fn(array $p) => $away('/verify/' . rawurlencode($p['token']), false))
            ->Get('/reset/{token}', fn(array $p) => $away('/reset/' . rawurlencode($p['token']), false));
    }

    /** A sub-site's copy of the main site's public/assets or public/plugins file at $route, or null. */
    private function SharedAsset(string $route): ?Response
    {
        if (!preg_match('#^/(assets|plugins)/([A-Za-z0-9._/@-]+)$#', $route, $m) || str_contains($m[2], '..'))
            return null;
        $base = \Xepress\Support\Files::Real($this->config->root . '/public/' . $m[1]);
        $file = $base === false ? false : \Xepress\Support\Files::Real("$base/$m[2]");
        if ($file === false || !is_file($file) || !str_starts_with($file, $base . '/'))
            return null;
        $types = ['css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript', 'json' => 'application/json', 'svg' => 'image/svg+xml',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
            'ttf' => 'font/ttf', 'map' => 'application/json', 'ico' => 'image/x-icon'];
        $type = $types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($type === null)
            return null;
        return new Response((string)file_get_contents($file), 200, ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=86400']);
    }

    /**
     * A sub-site rebuilds itself when the main site's build is a different one (after an update or a deploy: they
     * run the same code), or when it has none. One request builds; the others wait for it.
     */
    private function BuildSubSite(): void
    {
        $stamp = \Xepress\Console\Commands::BuildStamp($this->config->Main());
        $mine = \Xepress\Console\Commands::BuildStamp($this->config);
        if ($mine !== '' && ($stamp === '' || $mine === $stamp) && is_file($this->config->Build() . '/admin/dashboard.php'))
            return;
        $lock = @fopen($this->config->storage . '/build.lock', 'c');
        if ($lock !== false)
            flock($lock, LOCK_EX);
        try
        {
            $mine = \Xepress\Console\Commands::BuildStamp($this->config);
            if ($mine === '' || ($stamp !== '' && $mine !== $stamp) || !is_file($this->config->Build() . '/admin/dashboard.php'))
                (new \Xepress\Console\Commands($this->config))->Run('build', [], fn(string $line) => null);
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

    /**
     * A git checkout rebuilds itself on the first visit after `git pull` (or switching branches): the build records
     * the commit it was made from, and a different one checked out means the themes and admin screens are stale.
     * Likewise a packaged copy whose XEPRESS_SOURCE changed, and an empty XEPRESS_BUILD folder.
     * Two small file reads per request; the rebuild runs once, under the same lock as a sub-site's.
     */
    private function BuildAfterPull(): void
    {
        $source = \Xepress\Console\Commands::SourceStamp($this->config->root);
        $build = $this->config->Build();
        // A build folder of its own (XEPRESS_BUILD) starts empty: built on the first visit.
        $missing = getenv('XEPRESS_BUILD') && !is_file("$build/admin/dashboard.php");
        if (!$missing && ($source === '' || $source === \Xepress\Console\Commands::BuiltFrom($this->config)))
            return;
        if (!is_dir($build))
            @mkdir($build, 0775, true);
        if (!is_writable($build))
            return;
        $lock = @fopen($this->config->storage . '/build.lock', 'c');
        if ($lock !== false)
            flock($lock, LOCK_EX);
        try
        {
            if ($missing ? !is_file("$build/admin/dashboard.php") : \Xepress\Console\Commands::BuiltFrom($this->config) !== $source)
                (new \Xepress\Console\Commands($this->config))->Run('build', [], fn(string $line) => null);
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

    /**
     * The admin bar: the menu's items in their groups (Content, Community, Analytics, Site), each a dropdown named
     * after the group with the sum of what waits inside ("Community (3)"), or a plain link when the person's role
     * leaves the group with one item. The group holding the current page and that page's item are marked active.
     */
    private static function MenuGroups(array $menu, string $active): array
    {
        $groups = [];
        foreach ($menu as $item)
            $groups[$item['group']][] = $item;
        $bar = [];
        foreach ($groups as $name => $items)
        {
            $here = in_array($active, array_column($items, 'url'), true);
            if (count($items) === 1)
            {
                $bar[] = ['single' => true, 'text' => $items[0]['text'], 'url' => $items[0]['url'], 'items' => [],
                    'class' => 'navbar-item' . ($here ? ' is-active' : '')];
                continue;
            }
            $waiting = array_sum(array_column($items, 'count'));
            $note = array_filter(array_column($items, 'note'));
            $bar[] = ['single' => false, 'text' => $name . ($waiting > 0 ? " ($waiting)" : '') . ($note !== [] ? ' (' . reset($note) . ')' : ''),
                'url' => $items[0]['url'], 'class' => 'navbar-item has-dropdown is-hoverable admin-group' . ($here ? ' admin-here' : ''),
                'items' => array_map(fn(array $i) => ['text' => $i['text'], 'url' => $i['url'],
                    'class' => 'navbar-item' . ($i['url'] === $active ? ' is-active' : '')], $items)];
        }
        return $bar;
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
