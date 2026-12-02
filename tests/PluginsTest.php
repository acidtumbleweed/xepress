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

    public function testPluginsNeedSigningInAndAPassword(): void
    {
        $this->Post('/admin/logout');
        $this->assertSame('/site/admin/login', $this->Get('/admin/plugins')->headers['Location'] ?? null);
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
}
