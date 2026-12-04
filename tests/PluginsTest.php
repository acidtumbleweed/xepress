<?php

namespace Xepress\Tests;

use Xepress\Plugin\Http;

/**
 * Plugins: installing and switching them on (guarded), what they can add (components in articles and regions,
 * settings, admin pages, public routes, filters, HTTP), and staying up when one fails.
 */
final class PluginsTest extends TestCase
{
    /** A fresh PHP namespace per test: tests share one process, and a class can only be loaded once. */
    private static string $ns = 'Tester';

    protected function setUp(): void
    {
        parent::setUp();
        self::$ns = 'Tester' . bin2hex(random_bytes(4));
        $this->Install();
    }

    protected function tearDown(): void
    {
        Http::$transport = null;
        putenv('XEPRESS_SAFE_MODE');
        putenv('XEPRESS_PLUGIN_CODE');
        foreach (glob("$this->storage/plugins/*", GLOB_ONLYDIR) ?: [] as $plugin)
            \Xepress\Theme\Themes::Remove(dirname(__DIR__) . '/build/plugins/' . basename($plugin));
        parent::tearDown();
        // Themes were rebuilt with test plugins' components: rebuild them as they were.
        (new \Xepress\Theme\Themes(new \Xepress\Config(dirname(__DIR__), [], sys_get_temp_dir())))->BuildAll();
    }

    /** A small plugin that uses every part of the API. */
    private static function Files(string $register = ''): array
    {
        $register = $register ?: <<<'PHP'
            $api->Settings([['key' => 'greeting', 'type' => 'text', 'default' => 'Hello']]);
            $api->Component('badge', 'Badge', [['key' => 'word', 'type' => 'text', 'default' => 'hi'], ['key' => 'loud', 'type' => 'toggle']],
                fn(array $v, \Xepress\Plugin\Api $api) => ['shout' => $v['loud'] ? strtoupper($v['word']) : $v['word'], 'greeting' => $api->Setting('greeting')]);
            $api->AdminPage('Test plugin', 'index', fn($request, $api) => ['count' => (int)$api->Get('visits', 0)]);
            $api->Route('GET', '/hello/{name}', fn($request, array $p, $api) => ['hello' => $p['name'], 'signedIn' => $api->User() !== null]);
            $api->Route('POST', '/hook', function ($request, array $p, $api) { $api->Set('visits', (int)$api->Get('visits', 0) + 1); return ['ok' => true]; });
            $api->Filter('content', fn(string $html) => str_replace('[stamp]', '<em>stamped</em>', $html));
            $api->SiteAsset('site.css');
            $api->Route('GET', '/card', function ($request, array $p, $api) {
                $r = $api->Http()->Get('https://api.example.com/cards/1', ['cache' => 60]);
                return ['name' => $r['json']['name'] ?? null, 'cached' => $r['cached']];
            });
            PHP;
        return [
            'tester/plugin.json' => json_encode(['name' => 'Tester', 'version' => '1.2.0', 'main' => self::$ns . '\\Plugin', 'autoload' => [self::$ns . '\\' => 'src/']]),
            'tester/src/Plugin.php' => "<?php\nnamespace " . self::$ns . ";\nuse Xepress\\Plugin\\Api;\nfinal class Plugin implements \\Xepress\\Plugin\\Plugin\n{\n    public function Register(Api \$api): void\n    {\n$register\n    }\n}\n",
            'tester/components/badge.html' => '<span class="badge-test">{greeting}: {shout}</span>',
            'tester/admin/index.html' => '<admin-layout title="Tester"><p class="tester-admin">Visits: {count}, {plugin[name]}</p></admin-layout>',
            'tester/assets/site.css' => '.badge-test { color: red; }',
        ];
    }

    private function InstallPlugin(array $files, bool $enable = true): void
    {
        $this->PostFile('/admin/plugins/upload', 'tester.zip', $this->Zip($files));
        $flash = $this->session->TakeFlash();
        $this->assertSame('success', $flash['type'] ?? null, json_encode($flash));
        if ($enable)
        {
            $this->Post('/admin/plugins/tester/enable');
            $flash = $this->session->TakeFlash();
            $this->assertSame('success', $flash['type'] ?? null, json_encode($flash));
            $this->Boot();
        }
    }

    /** A forum-like plugin: its own database, posts by the site's users, cleaning up when an account goes. */
    public function testPluginsBuildOnTheSitesUsers(): void
    {
        $this->InstallPlugin(self::Files(<<<'PHP'
            $api->Database()->Migrate([1 => 'CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, body TEXT NOT NULL)']);
            $api->On('user.deleted', fn(int $id) => $api->Database()->Run('DELETE FROM posts WHERE user_id = ?', [$id]));
            $api->Route('POST', '/post', function ($request, array $p, $api) {
                $me = $api->User();
                if ($me === null)
                    return ['ok' => false];
                $api->Database()->Insert('INSERT INTO posts (user_id, body) VALUES (?, ?)', [$me['id'], $request->Input('body')]);
                return ['ok' => true, 'me' => $me];
            });
            $api->Route('GET', '/posts', function ($request, array $p, $api) {
                $posts = $api->Database()->All('SELECT * FROM posts ORDER BY id');
                $people = $api->Users(array_column($posts, 'user_id'));
                return array_map(fn($post) => ['body' => $post['body'], 'by' => $people[(int)$post['user_id']]['name'] ?? 'a former member'], $posts);
            });
            $api->Route('GET', '/attach', function ($request, array $p, $api) {
                try { $api->Database()->Run("ATTACH DATABASE 'x.sqlite' AS x"); return ['attached' => true]; }
                catch (\Xepress\Plugin\PluginException $e) { return ['attached' => false]; }
            });
            PHP));
        $member = (new \Xepress\Repository\UserRepository($this->Database()))->Create('Mo Member', 'mo@example.com', 'a-long-enough-password');

        $posted = json_decode($this->Post('/p/tester/post', ['body' => 'Hello from the owner'])->body, true);
        $this->assertTrue($posted['ok']);
        $this->assertSame('owner', $posted['me']['role']);
        $this->assertArrayNotHasKey('email', $posted['me'], 'plugins never get emails');

        $this->Post('/signout');
        $this->assertFalse(json_decode($this->Post('/p/tester/post', ['body' => 'Visitor'])->body, true)['ok']);
        $this->Post('/signin', ['email' => 'mo@example.com', 'password' => 'a-long-enough-password']);
        $this->Post('/p/tester/post', ['body' => 'Hi, I\'m Mo']);
        $this->assertSame([['body' => 'Hello from the owner', 'by' => 'Owner'], ['body' => 'Hi, I\'m Mo', 'by' => 'Mo Member']], json_decode($this->Get('/p/tester/posts')->body, true));
        $this->assertFileExists("$this->storage/plugin-data/tester.sqlite");
        $this->assertFalse(json_decode($this->Get('/p/tester/attach')->body, true)['attached']);

        // Mo deletes their account: the plugin hears it and removes their posts.
        $this->Post('/account/delete', ['password' => 'a-long-enough-password']);
        $this->assertNull((new \Xepress\Repository\UserRepository($this->Database()))->Find($member));
        $this->assertCount(1, json_decode($this->Get('/p/tester/posts')->body, true));

        // Deleting the plugin deletes its database.
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $this->Post('/admin/plugins/tester/disable');
        $this->Post('/admin/plugins/tester/delete');
        $this->assertFileDoesNotExist("$this->storage/plugin-data/tester.sqlite");
    }

    /**
     * What a forum needs: pages drawn in the theme, at an address the owner picks, the roles to choose from, members'
     * text made safe, their pictures stored, CSRF on its forms, and its admin page opened to the roles it chooses.
     */
    public function testPluginPagesAddressesAndMembersContent(): void
    {
        $this->InstallPlugin(self::Files(<<<'PHP'
            $api->Settings([['key' => 'address', 'type' => 'text', 'default' => 'club']]);
            $problem = $api->Address((string)$api->Setting('address'));
            $api->Route('GET', '/', fn($request, array $p, $api) => $api->Page('The club', 'board', [
                'roles' => implode(',', array_keys($api->Roles())), 'link' => $api->Link('/topic/7'), 'problem' => (string)$problem,
                'token' => $api->CsrfToken(), 'text' => $api->Markdown("**Hi**\nthere <script>x()</script> [a](https://e.example) ![p](https://img.example/a.png)", 'local'),
            ], ['description' => 'Talk here', 'parent' => ['Community', $api->Url('/')]]));
            $api->Route('GET', '/topic/{id}', fn($request, array $p, $api) => ctype_digit($p['id']) ? $api->Page('Topic ' . $p['id'], 'board', ['roles' => '', 'link' => '', 'problem' => '', 'token' => '', 'text' => '']) : $api->NotFound());
            $api->Route('POST', '/picture', function ($request, array $p, $api) {
                if (!$api->CsrfValid($request)) return ['ok' => false, 'error' => 'csrf'];
                try { return ['ok' => true] + $api->StoreImage($request->files[0] ?? []); }
                catch (\Xepress\Plugin\PluginException $e) { return ['ok' => false, 'error' => $e->getMessage()]; }
            });
            $api->Route('POST', '/unpicture', fn($request, array $p, $api) => ['removed' => $api->RemoveImage((string)$request->Input('name'))]);
            $api->AdminPage('Club admin', 'index', fn() => ['count' => 0], '', fn($api) => ($api->User()['role'] ?? '') === 'moderator');
            $api->AdminMenu('Club', 'Community');
            PHP) + ['tester/components/board.html' => '<div class="club">Roles: {roles}. Link: {link}. Problem: {problem}. <form><input type="hidden" name="_token" value="{token}"></form><div class="said">{text}</div></div>']);

        $page = $this->Get('/club');
        $this->assertSame(200, $page->status, self::Text($page));
        $this->assertStringContainsString('<h1 class="article-title">The club</h1>', $page->body, 'drawn in the theme\'s page');
        $this->assertStringContainsString('Talk here', $page->body);
        $this->assertStringContainsString('Roles: owner,admin,editor,moderator,author,contributor,member', $page->body);
        $this->assertStringContainsString('Link: /site/club/topic/7', $page->body);
        $this->assertStringContainsString('<strong>Hi</strong><br', $page->body, 'line breaks kept');
        $this->assertStringNotContainsString('<script>x()', $page->body);
        $this->assertStringContainsString('rel="nofollow ugc noopener noreferrer"', $page->body);
        $this->assertStringNotContainsString('<img src="https://img.example', $page->body, 'local only: other servers\' pictures become links');
        $this->assertSame(200, $this->Get('/p/tester')->status, 'the plugin\'s own address still works');
        $this->assertSame(200, $this->Get('/club/topic/7')->status);
        $this->assertSame(404, $this->Get('/club/topic/nope')->status);
        $this->assertSame(404, $this->Get('/club/nothing-here')->status);

        // A page can't take the address any more; a page that had it first keeps it from the plugin.
        $pages = new \Xepress\Repository\PageRepository($this->Database());
        $this->Boot();
        $this->Get('/');
        $id = $pages->Save(null, ['title' => 'Club', 'slug' => 'club', 'kind' => 'content', 'body' => '<p>x</p>', 'status' => 'published']);
        $this->assertSame('club-page', $pages->Find($id)['slug']);
        $pages->Save(null, ['title' => 'Lounge', 'slug' => 'lounge', 'kind' => 'content', 'body' => '<p>The lounge page</p>', 'status' => 'published']);
        $this->Post('/admin/plugins/tester/settings', ['settings' => ['address' => 'lounge']]);
        $this->assertStringContainsString('The lounge page', self::Text($this->Get('/lounge')));
        $this->assertStringContainsString('A page already has the address /lounge', self::Text($this->Get('/p/tester')));
        $this->Post('/admin/plugins/tester/settings', ['settings' => ['address' => 'admin']]);
        $this->assertStringContainsString('xepress uses /admin itself', self::Text($this->Get('/p/tester')));
        $this->Post('/admin/plugins/tester/settings', ['settings' => ['address' => 'club']]);

        // Pictures: stored under uploads/plugins/<slug>, made smaller, only real images, CSRF checked.
        $stored = json_decode($this->PostFile('/club/picture', 'photo.png', self::Png(2400, 1200))->body, true);
        $this->assertTrue($stored['ok'], json_encode($stored));
        $this->assertStringStartsWith('/site/uploads/plugins/tester/', $stored['url']);
        $this->assertSame(1600, $stored['width'], 'resized to the width asked for');
        $this->assertFileExists($this->storage . '/uploads/plugins/tester/' . $stored['name']);
        $this->assertSame('That isn\'t a picture: JPEG, PNG, GIF, WebP or AVIF, please.', json_decode($this->PostFile('/club/picture', 'x.png', 'not an image')->body, true)['error']);
        $this->assertSame('csrf', json_decode($this->PostFile('/club/picture', 'photo.png', self::Png(), ['_token' => 'wrong'])->body, true)['error']);
        $this->assertTrue(json_decode($this->Post('/club/unpicture', ['name' => $stored['name']])->body, true)['removed']);
        $this->assertFileDoesNotExist($this->storage . '/uploads/plugins/tester/' . $stored['name']);
        $this->assertFalse(json_decode($this->Post('/club/unpicture', ['name' => '../../storage/config.php'])->body, true)['removed']);

        // Its admin page and menu link: owners and the role the plugin lets in; nobody else.
        $this->assertStringContainsString('>Club<', $this->Get('/admin')->body);
        $users = new \Xepress\Repository\UserRepository($this->Database());
        $users->Create('Mia Mod', 'mia@example.com', 'a-long-enough-password', 'moderator');
        $users->Create('Ed Editor', 'ed@example.com', 'a-long-enough-password', 'editor');
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'mia@example.com', 'password' => 'a-long-enough-password']);
        $this->assertSame(200, $this->Get('/admin/plugins/tester')->status);
        $this->assertStringContainsString('>Club<', $this->Get('/admin/reports')->body);
        $this->assertSame(403, $this->Get('/admin/plugins/tester/settings')->status, 'settings stay with Plugins');
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'ed@example.com', 'password' => 'a-long-enough-password']);
        $this->assertSame(403, $this->Get('/admin/plugins/tester')->status);

        // Deleting the plugin takes its members' pictures too.
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $this->PostFile('/club/picture', 'photo.png', self::Png());
        $this->assertDirectoryExists($this->storage . '/uploads/plugins/tester');
        $this->Post('/admin/plugins/tester/disable');
        $this->Post('/admin/plugins/tester/delete');
        $this->assertDirectoryDoesNotExist($this->storage . '/uploads/plugins/tester');
    }

    /** A forum's posts are reported like comments: the plugin describes them, moderators act on them in Admin → Reports. */
    public function testPluginsLetPeopleReportTheirThings(): void
    {
        $this->InstallPlugin(self::Files(<<<'PHP'
            $api->Database()->Migrate([1 => 'CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, body TEXT NOT NULL, hidden INTEGER NOT NULL DEFAULT 0)']);
            $api->Reportable('post', 'Forum post',
                function (string $id, $api) {
                    $post = $api->Database()->One('SELECT * FROM posts WHERE id = ? AND hidden = 0', [(int)$id]);
                    return $post === null ? null : ['title' => 'Post: ' . $post['body'], 'url' => '/p/tester/posts', 'owner' => (int)$post['user_id']];
                },
                ['hide' => ['Hide the post', fn(string $id, $api) => $api->Database()->Run('UPDATE posts SET hidden = 1 WHERE id = ?', [(int)$id])]]);
            $api->On('report.created', fn(int $report, string $kind, string $target) => $api->Set('heard', "$kind $target"));
            $api->Route('POST', '/post', function ($request, array $p, $api) {
                $id = $api->Database()->Insert('INSERT INTO posts (user_id, body) VALUES (?, ?)', [$api->User()['id'], $request->Input('body')]);
                return ['id' => $id, 'report' => $api->ReportUrl('post', (string)$id)];
            });
            $api->Route('POST', '/flag', fn($request, array $p, $api) => ['sent' => $api->Report('post', $request->Input('id'), $request->Input('reason'))]);
            PHP));
        $users = new \Xepress\Repository\UserRepository($this->Database());
        $users->Create('Mo Member', 'mo@example.com', 'a-long-enough-password');
        $users->Create('Kim Kind', 'kim@example.com', 'a-long-enough-password');
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'mo@example.com', 'password' => 'a-long-enough-password']);
        $posted = json_decode($this->Post('/p/tester/post', ['body' => 'Buy cheap watches'])->body, true);
        $this->assertStringEndsWith('/report?kind=tester%2Fpost&id=' . $posted['id'], $posted['report']);
        $this->assertFalse(json_decode($this->Post('/p/tester/flag', ['id' => (string)$posted['id'], 'reason' => 'spam'])->body, true)['sent'], 'not your own');

        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'kim@example.com', 'password' => 'a-long-enough-password']);
        $form = $this->Get('/report', ['kind' => 'tester/post', 'id' => (string)$posted['id']]);
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('Buy cheap watches', self::Text($form));
        $this->assertFalse(json_decode($this->Post('/p/tester/flag', ['id' => '999', 'reason' => 'spam'])->body, true)['sent'], 'nothing there');
        $this->assertTrue(json_decode($this->Post('/p/tester/flag', ['id' => (string)$posted['id'], 'reason' => 'spam'])->body, true)['sent']);

        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $list = self::Text($this->Get('/admin/reports'));
        $this->assertStringContainsString('Forum post', $list);
        $this->assertStringContainsString('Hide the post', $list);
        $this->assertStringContainsString('Mo Member', $list, 'whose it is');
        $this->Post('/admin/reports/close', ['kind' => 'tester/post', 'id' => (string)$posted['id'], 'action' => 'hide']);
        $this->assertSame(0, (int)$this->Database()->Value("SELECT COUNT(*) FROM reports WHERE status = 'open'"));
        $this->assertSame('Hide the post', $this->Database()->Value('SELECT outcome FROM reports'));
        $store = new \PDO('sqlite:' . "$this->storage/plugin-data/tester.sqlite");
        $this->assertSame(1, (int)$store->query('SELECT hidden FROM posts')->fetchColumn(), 'the plugin\'s action ran');
    }

    public function testPluginsNeedSigningInAndAPassword(): void
    {
        $this->Post('/admin/logout');
        $this->assertStringStartsWith('/site/signin', (string)($this->Get('/admin/plugins')->headers['Location'] ?? null));
        $this->Post('/admin/login', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $this->session->Set('_confirmed_until', time() - 1);

        $this->PostFile('/admin/plugins/upload', 'tester.zip', $this->Zip(self::Files()));
        $this->assertStringContainsString('Confirm your password', $this->session->TakeFlash()['text'] ?? '');
        $this->PostFile('/admin/plugins/upload', 'tester.zip', $this->Zip(self::Files()), ['password' => 'correct-horse-battery']);
        $this->assertSame('success', $this->session->TakeFlash()['type'] ?? null);

        $this->session->Set('_confirmed_until', time() - 1);
        $this->Post('/admin/plugins/tester/enable');
        $this->assertStringContainsString('Confirm your password', $this->session->TakeFlash()['text'] ?? '');
        $this->assertFalse((new \Xepress\Plugin\Plugins(new \Xepress\Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage)))->IsEnabled('tester'));
    }

    public function testWhatAPluginCanAdd(): void
    {
        $this->InstallPlugin(self::Files());
        $this->assertStringContainsString('Tester', $this->Get('/admin/plugins')->body);

        // A component in an article (placed by the editor), drawn with its data and the plugin's settings.
        $placeholder = '<p>Before [stamp]</p><figure class="xp-embed" data-embed="tester/badge" data-config="' . htmlspecialchars(json_encode(['word' => 'yes', 'loud' => true])) . '">Badge</figure>';
        $this->Write('With a badge', $placeholder);
        $article = $this->Get('/article/with-a-badge')->body;
        $this->assertStringContainsString('<span class="badge-test">Hello: YES</span>', $article);
        $this->assertStringContainsString('<em>stamped</em>', $article, 'content filters run');
        $this->assertMatchesRegularExpression('#/site/plugin/tester/[a-z0-9]+/site.css#', $article, 'site assets are in the head');
        $this->assertStringNotContainsString('data-embed', $article, 'the placeholder is gone');

        // Settings change what components show.
        $this->Post('/admin/plugins/tester/settings', ['settings' => ['greeting' => 'Howdy']]);
        $this->assertStringContainsString('Howdy: YES', $this->Get('/article/with-a-badge')->body);

        // The same component as a block in a theme region.
        $this->Post('/admin/appearance/default/layout', ['layout' => json_encode(['sidebar' => [['type' => 'p-tester-badge', 'word' => 'side']]])]);
        $this->assertStringContainsString('Howdy: side', $this->Get('/')->body);

        // Public routes, storage, and its admin page.
        $hello = json_decode($this->Get('/p/tester/hello/world')->body, true);
        $this->assertSame(['hello' => 'world', 'signedIn' => true], $hello);
        $this->Post('/p/tester/hook', [], false);
        $this->Post('/p/tester/hook', [], false);
        $admin = $this->Get('/admin/plugins/tester');
        $this->assertSame(200, $admin->status, $admin->body);
        $this->assertStringContainsString('Visits: 2, Tester', $admin->body);
        $this->assertSame(404, $this->Get('/p/tester/nothing')->status);

        // HTTP to other services, cached.
        $calls = 0;
        Http::$transport = function (string $method, string $url) use (&$calls) {
            $calls++;
            return ['status' => 200, 'body' => json_encode(['name' => 'Black Lotus']), 'headers' => []];
        };
        $this->assertSame(['name' => 'Black Lotus', 'cached' => false], json_decode($this->Get('/p/tester/card')->body, true));
        $this->assertSame(['name' => 'Black Lotus', 'cached' => true], json_decode($this->Get('/p/tester/card')->body, true));
        $this->assertSame(1, $calls);

        // Switched off: its components vanish, everything else carries on.
        $this->Post('/admin/plugins/tester/disable');
        $this->Boot();
        $off = $this->Get('/article/with-a-badge');
        $this->assertSame(200, $off->status);
        $this->assertStringNotContainsString('badge-test', $off->body);
        $this->assertSame(404, $this->Get('/p/tester/hello/world')->status);
        $this->assertStringContainsString('data-embed="tester/badge"', (string)$this->Database()->Value("SELECT body_html FROM articles WHERE slug = 'with-a-badge'"), 'the article keeps its place for it');
    }

    public function testAFailingPluginIsSwitchedOffNotTheSite(): void
    {
        $this->InstallPlugin(self::Files('throw new \\RuntimeException("Out of coffee");'), false);
        $this->Post('/admin/plugins/tester/enable');
        $this->session->TakeFlash();
        // Enabling instantiates but doesn't call Register; the first request does, and it throws.
        $this->Boot();
        $this->assertSame(200, $this->Get('/')->status);
        $list = $this->Get('/admin/plugins')->body;
        $this->assertStringContainsString('Out of coffee', $list);
        $this->assertStringContainsString('Switched off because it failed', $list);

        // A syntax error in its PHP doesn't even get switched on.
        $files = self::Files();
        // (Its own file: one test process can't load the same path twice, unlike separate web requests.)
        $files['tester/src/Broken.php'] = "<?php\nnamespace " . self::$ns . "x;\nfinal class Broken implements \\Xepress\\Plugin\\Plugin { public function Register(\\Xepress\\Plugin\\Api \$api): void { this is not php } }";
        $files['tester/plugin.json'] = json_encode(['name' => 'Tester', 'main' => self::$ns . 'x\\Broken', 'autoload' => [self::$ns . 'x\\' => 'src/']]);
        $this->Post('/admin/plugins/tester/disable');
        $this->PostFile('/admin/plugins/upload', 'tester.zip', $this->Zip($files), ['replace' => '1']);
        $this->session->TakeFlash();
        $this->Post('/admin/plugins/tester/enable');
        $this->assertStringContainsString('doesn\'t load', $this->session->TakeFlash()['text'] ?? '');
    }

    public function testSafeModeAndTheServerSwitch(): void
    {
        $this->InstallPlugin(self::Files());
        $this->Write('Badge', '<figure class="xp-embed" data-embed="tester/badge" data-config="{}">x</figure>');
        $this->assertStringContainsString('badge-test', $this->Get('/article/badge')->body);

        putenv('XEPRESS_SAFE_MODE=1');
        $this->Boot();
        $this->assertStringNotContainsString('badge-test', $this->Get('/article/badge')->body, 'safe mode loads no plugin');
        $this->assertStringContainsString('Safe mode is on', $this->Get('/admin/plugins')->body);
        putenv('XEPRESS_SAFE_MODE');

        putenv('XEPRESS_PLUGIN_CODE=0');
        $this->Boot();
        $this->Post('/admin/plugins/tester/disable');
        $this->Post('/admin/plugins/tester/enable', ['password' => 'correct-horse-battery']);
        $this->assertStringContainsString('switched off on this server', $this->session->TakeFlash()['text'] ?? '');
    }

    public function testPluginZipsAndChangedFiles(): void
    {
        foreach ([
            'a .htaccess' => self::Files() + ['tester/assets/.htaccess' => 'x'],
            'a .phar' => self::Files() + ['tester/src/tools.phar' => 'x'],
            'climbing out' => self::Files() + ['tester/../escape.php' => 'x'],
            'no plugin.json' => array_diff_key(self::Files(), ['tester/plugin.json' => 1]),
        ] as $label => $files)
        {
            $this->PostFile('/admin/plugins/upload', 'tester.zip', $this->Zip($files));
            $this->assertSame('danger', $this->session->TakeFlash()['type'] ?? null, $label);
            $this->assertDirectoryDoesNotExist("$this->storage/plugins/tester", $label);
        }

        $this->InstallPlugin(self::Files(), false);
        $this->assertStringNotContainsString('files changed since', $this->Get('/admin/plugins')->body);
        file_put_contents("$this->storage/plugins/tester/src/Plugin.php", "<?php // something else\n", FILE_APPEND);
        $page = $this->Get('/admin/plugins')->body;
        $this->assertStringContainsString('Its files changed since it was installed', $page);
        $this->assertStringContainsString('changed: src/Plugin.php', $page);

        $this->Post('/admin/plugins/tester/delete');
        $this->assertDirectoryDoesNotExist("$this->storage/plugins/tester");
        $log = array_column($this->Database()->All('SELECT action FROM admin_log'), 'action');
        $this->assertContains('plugin.install', $log);
        $this->assertContains('plugin.delete', $log);
    }

    public function testTheBuiltInWorldClock(): void
    {
        $this->Post('/admin/plugins/world-clock/enable');
        $this->assertSame('success', $this->session->TakeFlash()['type'] ?? null);
        $this->Boot();
        $this->Write('Tokyo', '<figure class="xp-embed" data-embed="world-clock/clock" data-config="' . htmlspecialchars('{"zone":"Asia/Tokyo","style":"analog","seconds":true}') . '">clock</figure>');
        $html = $this->Get('/article/tokyo')->body;
        $this->assertStringContainsString('data-zone="Asia/Tokyo"', $html);
        $this->assertStringContainsString('UTC+9', $html);
        $this->assertStringContainsString('wc-second', $html);
        $this->assertSame(200, $this->Get('/admin/plugins/world-clock')->status);
        $this->assertStringContainsString('World Clock settings', $this->Get('/admin/plugins/world-clock/settings')->body);
        $this->Post('/admin/plugins/world-clock/disable');
    }

    public function testComponentPlacementAndEditorPreviews(): void
    {
        $this->Post('/admin/plugins/world-clock/enable');
        $this->Boot();
        $config = htmlspecialchars('{"zone":"Asia/Tokyo"}');
        // What the editor sends: the placeholder with its drawing inside (figures in it too) and editor-only bits.
        $this->Write('Placed', '<figure class="xp-embed xp-place-left xp-width-33 xp-embed-selected" contenteditable="false" title="World clock" data-embed="world-clock/clock" data-config="' . $config . '">'
            . '<div class="xp-embed-preview"><figure class="inner"><p>drawn</p></figure><div>stuff</div></div></figure>'
            . '<p>Beside it.</p><figure class="xp-embed xp-place-evil" data-embed="world-clock/clock" data-config="' . $config . '"></figure>');
        $stored = (string)$this->Database()->Value("SELECT body_html FROM articles WHERE slug = 'placed'");
        $this->assertStringContainsString('<figure class="xp-embed xp-place-left xp-width-33" data-embed="world-clock/clock" data-config="{&#34;zone&#34;:&#34;Asia/Tokyo&#34;}"></figure><p>Beside it.</p>', $stored, 'only the placeholder is kept');
        $this->assertStringNotContainsString('stuff', $stored);
        $this->assertStringContainsString('xp-place-block xp-width-auto', $stored, 'unknown placements fall back');

        $site = $this->Get('/article/placed')->body;
        $this->assertStringContainsString('<div class="xp-component xp-place-left xp-width-33" data-component="world-clock/clock">', $site);
        $this->assertStringContainsString('/assets/components.css', $site);
        $this->assertSame(2, substr_count($site, 'data-zone="Asia/Tokyo"'));
        $this->assertSame(['world-clock/clock'], \Xepress\Content\Embeds::Keys('<figure data-embed="world-clock/clock"><figure></figure></figure><figure data-embed="world-clock/clock"></figure>'));

        // The editor's live view: drawn as on the site, for the signed-in owner only.
        $items = json_encode([['key' => 'world-clock/clock', 'config' => ['zone' => 'Asia/Tokyo']], ['key' => 'nobody/nothing', 'config' => []]]);
        $preview = json_decode($this->Post('/admin/components/preview', ['items' => $items])->body, true);
        $this->assertTrue($preview['ok']);
        $this->assertStringContainsString('data-zone="Asia/Tokyo"', $preview['html'][0]);
        $this->assertSame('', $preview['html'][1]);
        $this->assertSame(403, $this->Post('/admin/components/preview', ['items' => $items], false)->status);
        $this->Post('/admin/plugins/world-clock/disable');
    }
}
