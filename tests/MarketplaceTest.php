<?php

namespace Xepress\Tests;

use Xepress\Config;
use Xepress\Plugin\Http;
use Xepress\Plugin\Marketplace;
use Xepress\Plugin\Plugins;
use Xepress\Plugin\Requires;

/**
 * What plugins need (plugin.json "requires", checked when installing, switching on and loading) and marketplaces
 * (lists of plugins anyone can host: add one, find, install and update from it, sha256-checked).
 */
final class MarketplaceTest extends TestCase
{
    private const SOURCE = 'https://plugins.example.org/xepress/plugins.json';

    /** @var array<string, string> url => body the fake web serves */
    private array $web = [];
    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
        Http::$transport = function (string $method, string $url) {
            $this->asked[] = $url;
            return isset($this->web[$url]) ? ['status' => 200, 'body' => $this->web[$url], 'headers' => []] : ['status' => 404, 'body' => 'Not found', 'headers' => []];
        };
    }

    protected function tearDown(): void
    {
        Http::$transport = null;
        foreach (glob("$this->storage/plugins/*", GLOB_ONLYDIR) ?: [] as $plugin)
            \Xepress\Theme\Themes::Remove(dirname(__DIR__) . '/build/plugins/' . basename($plugin));
        parent::tearDown();
        (new \Xepress\Theme\Themes(new Config(dirname(__DIR__), [], sys_get_temp_dir())))->BuildAll();
    }

    /** A plugin without PHP (a component only), at a version, needing $requires. */
    private function Shiny(string $version, array $requires = [], string $word = 'shiny'): string
    {
        return $this->Zip([
            'shiny/plugin.json' => json_encode(['name' => 'Shiny', 'version' => $version, 'description' => 'Makes things shine.'] + ($requires ? ['requires' => $requires] : [])),
            'shiny/components/star.html' => "<span class=\"star\">$word</span>",
        ]);
    }

    private function Plugins(): Plugins
    {
        return new Plugins(new Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage));
    }

    private function Flash(): array
    {
        return $this->session->TakeFlash() ?? [];
    }

    public function testVersionRanges(): void
    {
        $this->assertTrue(Requires::Satisfies('0.3.0', '>=0.3'));
        $this->assertTrue(Requires::Satisfies('0.3', '>=0.3.0'), '0.3 = 0.3.0');
        $this->assertFalse(Requires::Satisfies('0.2.9', '>=0.3'));
        $this->assertTrue(Requires::Satisfies('0.2.1', '>0.2.0'));
        $this->assertFalse(Requires::Satisfies('0.2.0', '>0.2.0'));
        $this->assertTrue(Requires::Satisfies('0.3.7', '^0.3'));
        $this->assertFalse(Requires::Satisfies('0.4.0', '^0.3'), '^ on 0.x = that minor version');
        $this->assertTrue(Requires::Satisfies('1.9.0', '^1.2'));
        $this->assertFalse(Requires::Satisfies('2.0.0', '^1.2'));
        $this->assertTrue(Requires::Satisfies('0.5.0', '>=0.3 <1.0'));
        $this->assertFalse(Requires::Satisfies('1.0.0', '>=0.3, <1.0'));
        $this->assertTrue(Requires::Satisfies('2.1.0', '^1.0 || ^2.0'));
        $this->assertTrue(Requires::Satisfies('0.3.0', '0.3'), 'a bare version = this or newer');
        $this->assertTrue(Requires::Satisfies('8.3.6', '>= 8.2'));
        $this->assertFalse(Requires::Satisfies('0.3.0-beta', '>=0.3.0'), 'a test version comes before the version');
        $this->assertFalse(Requires::Valid('newest'));
        $this->assertFalse(Requires::Valid('>=0.3 ; rm'));
        $this->assertSame(['It needs xepress >=9.0; this site has ' . Config::VERSION . '.'], Requires::Problems(['xepress' => '>=9.0', 'php' => '>=7.0']));
    }

    public function testPluginsSayWhatTheyNeed(): void
    {
        // A range that can't be read, or a key xepress doesn't know, is refused (a typo never lets a plugin in).
        foreach ([['xepress' => 'latest'], ['wordpress' => '>=6']] as $requires)
        {
            $this->PostFile('/admin/plugins/upload', 'shiny.zip', $this->Shiny('1.0.0', $requires));
            $this->assertStringContainsString('"requires"', $this->Flash()['text'] ?? '');
        }

        // Needing a newer xepress: refused, saying why.
        $this->PostFile('/admin/plugins/upload', 'shiny.zip', $this->Shiny('2.0.0', ['xepress' => '>=99.0']));
        $flash = $this->Flash();
        $this->assertSame('danger', $flash['type'] ?? null);
        $this->assertStringContainsString('Shiny 2.0.0 can\'t run on this site. It needs xepress >=99.0; this site has ' . Config::VERSION, $flash['text']);
        $this->assertDirectoryDoesNotExist("$this->storage/plugins/shiny");

        // One that fits goes in, and the list says what it needs.
        $this->PostFile('/admin/plugins/upload', 'shiny.zip', $this->Shiny('1.0.0', ['xepress' => '>=0.1', 'php' => '>=8.1']));
        $this->assertSame('success', $this->Flash()['type'] ?? null);
        $this->Post('/admin/plugins/shiny/enable');
        $this->assertSame('success', $this->Flash()['type'] ?? null);
        $this->assertStringContainsString('xepress &gt;=0.1 · PHP &gt;=8.1', $this->Get('/admin/plugins')->body);

        // If the site no longer fits (here: its plugin.json changed), it's switched off with the reason, not loaded.
        file_put_contents("$this->storage/plugins/shiny/plugin.json", json_encode(['name' => 'Shiny', 'version' => '1.0.0', 'requires' => ['php' => '<7.0']]));
        $this->Boot();
        $this->Get('/');
        $plugins = $this->Plugins();
        $this->assertFalse($plugins->IsEnabled('shiny'));
        $this->assertStringContainsString('It needs PHP <7.0', (string)$plugins->Error('shiny'));
        $page = $this->Get('/admin/plugins')->body;
        $this->assertStringContainsString('Can\'t run on this site:', $page);
        $this->Post('/admin/plugins/shiny/enable');
        $this->assertStringContainsString('It needs PHP <7.0', $this->Flash()['text'] ?? '');
    }

    /** The source: Shiny 1.0.0 and 1.1.0 (stable), 1.2.0-beta (a test version) and 2.0.0 (needs xepress 99). */
    private function Publish(array $override = []): array
    {
        $zips = ['1.0.0' => $this->Shiny('1.0.0', [], 'one'), '1.1.0' => $this->Shiny('1.1.0', ['xepress' => '>=0.1'], 'one-one'),
            '1.2.0-beta' => $this->Shiny('1.2.0-beta'), '2.0.0' => $this->Shiny('2.0.0', ['xepress' => '>=99.0'])];
        $versions = [];
        foreach ($zips as $version => $zip)
        {
            $file = "shiny-$version.zip";
            $this->web["https://plugins.example.org/xepress/$file"] = $zip;
            $versions[] = ['version' => $version, 'download' => $file, 'sha256' => hash('sha256', $zip),
                'requires' => $version === '2.0.0' ? ['xepress' => '>=99.0'] : ($version === '1.1.0' ? ['xepress' => '>=0.1'] : []),
                'released' => '2026-12-01', 'notes' => "Version $version."];
        }
        $source = ['xepress-plugins' => 1, 'name' => 'Example plugins', 'homepage' => 'https://plugins.example.org/',
            'plugins' => [
                ['slug' => 'shiny', 'name' => 'Shiny', 'description' => 'Makes things shine.', 'author' => 'Example', 'versions' => $versions],
                ['slug' => 'Bad Slug', 'name' => 'Broken', 'versions' => $versions],                       // left out
                ['slug' => 'nosha', 'name' => 'No checksum', 'versions' => [['version' => '1.0.0', 'download' => 'x.zip']]],   // left out
                ['slug' => 'world-clock', 'name' => 'Another clock', 'versions' => [$versions[0]]],      // a bundled plugin's name
            ]] + $override;
        $this->web[self::SOURCE] = json_encode($source);
        return $zips;
    }

    public function testMarketplaces(): void
    {
        // Every site starts with the official marketplace (marketplace/ in the repository): its list reads, and its
        // zips are the files it lists.
        $official = Marketplace::DEFAULT_SOURCES[0];
        $folder = dirname(__DIR__) . '/marketplace';
        $this->web[$official] = (string)file_get_contents("$folder/plugins.json");
        foreach (glob("$folder/*.zip") as $zip)
            $this->web[dirname($official) . '/' . basename($zip)] = (string)file_get_contents($zip);
        $page = $this->Get('/admin/plugins/browse')->body;
        $this->assertStringContainsString('xepress plugins</a> <span class="tag is-info is-rounded">official</span>', $page);
        $this->assertStringContainsString('Install 1.0.0', $page);
        foreach (Marketplace::Parse(json_decode($this->web[$official], true), $official)['plugins'] as $plugin)
            foreach ($plugin['versions'] as $version)
                $this->assertSame($version['sha256'], hash('sha256', $this->web[$version['download']] ?? ''), "{$plugin['slug']} {$version['version']}");
        $this->assertSame(0, Marketplace::Parse(json_decode($this->web[$official], true), $official)['skipped']);
        // Each one installs from it, as an owner would.
        $officialInstalls = 0;
        foreach (Marketplace::Parse(json_decode($this->web[$official], true), $official)['plugins'] as $plugin)
        {
            $this->Post('/admin/plugins/browse/install', ['source' => $official, 'slug' => $plugin['slug'], 'version' => $plugin['versions'][0]['version']]);
            $this->assertSame('success', $this->Flash()['type'] ?? null, $plugin['slug']);
            $this->assertFileExists($this->storage . "/plugins/{$plugin['slug']}/plugin.json");
            $officialInstalls++;
        }

        // Removed, it stays removed (and can be added back in one click).
        $this->Post('/admin/plugins/sources', ['remove' => $official]);
        $this->Flash();
        $page = $this->Get('/admin/plugins/browse')->body;
        $this->assertStringContainsString('Find plugins in marketplaces', $page);
        $this->assertStringContainsString('Add the official marketplace', $page);

        // Only https, and only addresses that give a plugin list.
        $this->Post('/admin/plugins/sources', ['url' => 'http://plugins.example.org/plugins.json']);
        $this->assertStringContainsString('https://', $this->Flash()['text'] ?? '');
        $this->web['https://elsewhere.example.org/page'] = '<html>hello</html>';
        $this->Post('/admin/plugins/sources', ['url' => 'https://elsewhere.example.org/page']);
        $this->assertStringContainsString('isn\'t a plugin list', $this->Flash()['text'] ?? '');

        $this->Publish();
        $this->Post('/admin/plugins/sources', ['url' => self::SOURCE]);
        $this->assertSame('Added Example plugins.', $this->Flash()['text'] ?? null);
        $this->assertSame([self::SOURCE], json_decode($this->Database()->Value("SELECT value FROM settings WHERE name = ?", [Marketplace::SETTING]), true));
        $this->assertSame(2, (int)$this->Database()->Value("SELECT COUNT(*) FROM admin_log WHERE action = 'plugin.source'"));

        // The newest stable version that runs here is offered: not the test version, not the one needing xepress 99.
        $page = $this->Get('/admin/plugins/browse')->body;
        $this->assertStringContainsString('Install 1.1.0', $page);
        $this->assertStringContainsString("Its newest version, 2.0.0, can't run here:", $page);
        $this->assertStringContainsString('2 listings left out', $page);
        $this->assertStringContainsString('Ships with xepress', $page);
        $this->assertStringNotContainsString('Install 1.2.0-beta', $page);
        $this->assertStringContainsString('Nothing matches', $this->Get('/admin/plugins/browse', ['q' => 'zebra'])->body);

        // A version that isn't listed, or one that can't run here, isn't installed.
        $this->Post('/admin/plugins/browse/install', ['source' => self::SOURCE, 'slug' => 'shiny', 'version' => '9.9.9']);
        $this->assertStringContainsString('isn\'t on offer', $this->Flash()['text'] ?? '');
        $this->Post('/admin/plugins/browse/install', ['source' => self::SOURCE, 'slug' => 'shiny', 'version' => '2.0.0']);
        $this->assertStringContainsString('It needs xepress >=99.0', $this->Flash()['text'] ?? '');
        // A source that isn't on the site's list is never asked.
        $this->Post('/admin/plugins/browse/install', ['source' => 'https://evil.example.com/plugins.json', 'slug' => 'shiny', 'version' => '1.1.0']);
        $this->assertStringContainsString('isn\'t on offer', $this->Flash()['text'] ?? '');
        $this->assertNotContains('https://evil.example.com/plugins.json', $this->asked);

        // The password, as for any plugin.
        $this->session->Set('_confirmed_until', time() - 1);
        $this->Post('/admin/plugins/browse/install', ['source' => self::SOURCE, 'slug' => 'shiny', 'version' => '1.0.0']);
        $this->assertStringContainsString('Confirm your password', $this->Flash()['text'] ?? '');
        $this->assertDirectoryDoesNotExist("$this->storage/plugins/shiny");

        // A download that isn't the listed file is refused.
        $good = $this->web['https://plugins.example.org/xepress/shiny-1.0.0.zip'];
        $this->web['https://plugins.example.org/xepress/shiny-1.0.0.zip'] = $this->Shiny('1.0.0', [], 'tampered');
        $this->Post('/admin/plugins/browse/install', ['source' => self::SOURCE, 'slug' => 'shiny', 'version' => '1.0.0', 'password' => 'correct-horse-battery']);
        $this->assertStringContainsString('sha256 differs', $this->Flash()['text'] ?? '');
        $this->assertDirectoryDoesNotExist("$this->storage/plugins/shiny");
        $this->web['https://plugins.example.org/xepress/shiny-1.0.0.zip'] = $good;

        $this->Post('/admin/plugins/browse/install', ['source' => self::SOURCE, 'slug' => 'shiny', 'version' => '1.0.0']);
        $this->assertSame('Installed Shiny 1.0.0. It\'s off until you switch it on (Plugins).', $this->Flash()['text'] ?? null);
        $this->assertStringContainsString('one', (string)file_get_contents("$this->storage/plugins/shiny/components/star.html"));
        $row = $this->Database()->One("SELECT source, version, notes FROM plugins WHERE kind = 'plugin' AND slug = 'shiny'");
        $this->assertSame(['marketplace', '1.0.0', 'From ' . self::SOURCE], [$row['source'], $row['version'], $row['notes']]);

        // The Plugins page says an update is out (from what the source said last time: it isn't asked again).
        $this->Post('/admin/plugins/shiny/enable');
        $this->Flash();
        $asked = count($this->asked);
        $list = $this->Get('/admin/plugins')->body;
        $this->assertSame($asked, count($this->asked));
        $this->assertStringContainsString('1.1.0 is out', $list);
        $this->assertStringContainsString("2.0.0 is out too, but can't run here", $list);
        $this->assertStringContainsString('Update to 1.1.0', $this->Get('/admin/plugins/browse')->body);

        $this->Post('/admin/plugins/browse/install', ['source' => self::SOURCE, 'slug' => 'shiny', 'version' => '1.1.0', 'back' => 'list']);
        $this->assertSame('Updated Shiny to 1.1.0.', $this->Flash()['text'] ?? null);
        $this->assertTrue($this->Plugins()->IsEnabled('shiny'), 'an update keeps it on');
        $this->assertStringContainsString('one-one', (string)file_get_contents("$this->storage/plugins/shiny/components/star.html"));
        $this->assertStringNotContainsString('is out</strong>', $this->Get('/admin/plugins')->body);
        $this->assertStringContainsString('Installed 1.1.0', $this->Get('/admin/plugins/browse')->body);
        $this->assertSame(2 + $officialInstalls, (int)$this->Database()->Value("SELECT COUNT(*) FROM admin_log WHERE action = 'plugin.install'"));

        // A listing whose download is another plugin is refused.
        $this->web['https://plugins.example.org/xepress/other.zip'] = $other = $this->Zip(['x/plugin.json' => json_encode(['name' => 'Other', 'slug' => 'other', 'version' => '1.0.0'])]);
        $source = json_decode($this->web[self::SOURCE], true);
        $source['plugins'][] = ['slug' => 'sneaky', 'name' => 'Sneaky', 'versions' => [['version' => '1.0.0', 'download' => 'other.zip', 'sha256' => hash('sha256', $other)]]];
        $this->web[self::SOURCE] = json_encode($source);
        $this->Get('/admin/plugins/browse', ['refresh' => '1']);
        $this->Post('/admin/plugins/browse/install', ['source' => self::SOURCE, 'slug' => 'sneaky', 'version' => '1.0.0']);
        $this->assertStringContainsString('is the plugin "other", not "sneaky"', $this->Flash()['text'] ?? '');

        // A source that can't be reached keeps what it said, with the error; removing it keeps its plugins.
        unset($this->web[self::SOURCE]);
        $page = $this->Get('/admin/plugins/browse', ['refresh' => '1'])->body;
        $this->assertStringContainsString("Couldn't read it: the server answered 404.", $page);
        $this->assertStringContainsString('Shiny', $page);
        $this->Post('/admin/plugins/sources', ['remove' => self::SOURCE]);
        $this->assertStringContainsString('Removed', $this->Flash()['text'] ?? '');
        $this->assertSame([], (new Marketplace(new \Xepress\Repository\SettingsRepository($this->Database()), new Http($this->storage, 'test'), $this->storage))->Sources());
        $this->assertDirectoryExists("$this->storage/plugins/shiny");
    }

    public function testSourceFormat(): void
    {
        $sha = str_repeat('a', 64);
        $parsed = Marketplace::Parse(['plugins' => [['slug' => 'a', 'name' => 'A', 'homepage' => 'javascript:alert(1)', 'versions' => [
            ['version' => 'v1.0', 'download' => '/files/a.zip', 'sha256' => $sha],
            ['version' => '1.1.0', 'download' => 'https://cdn.example.net/a.zip', 'sha256' => strtoupper($sha), 'stable' => false],
            ['version' => '1.2.0', 'download' => '../a.zip', 'sha256' => $sha],
            ['version' => '1.3.0', 'download' => 'http://insecure.example.net/a.zip', 'sha256' => $sha],
            ['version' => '1.4.0', 'download' => 'a.zip', 'sha256' => $sha, 'requires' => ['xepress' => 'soon']],
        ]]]], 'https://example.org/market/list.json');
        $versions = $parsed['plugins'][0]['versions'];
        $this->assertSame('', $parsed['plugins'][0]['homepage']);
        $this->assertSame(['1.0', '1.1.0'], array_column($versions, 'version'));
        $this->assertSame('https://example.org/files/a.zip', $versions[0]['download']);
        $this->assertFalse($versions[1]['stable']);
        $this->assertSame('1.0', Marketplace::Latest($versions)['version']);
        $this->assertSame('example.org', $parsed['name']);
        $this->assertSame('it\'s written for a newer xepress: update this site to read it.', Marketplace::Parse(['xepress-plugins' => 2, 'plugins' => []], 'https://x.org/'));
    }

    public function testMakingAMarketplaceList(): void
    {
        $folder = "$this->storage/market";
        mkdir($folder);
        file_put_contents("$folder/shiny-1.0.0.zip", $this->Shiny('1.0.0'));
        file_put_contents("$folder/shiny-1.1.0-beta.zip", $this->Shiny('1.1.0-beta', ['xepress' => '>=0.2']));
        $lines = [];
        $run = function (array $args) use (&$lines) {
            return (new \Xepress\Console\Commands(new Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage)))
                ->Run('plugin market', $args, function (string $line) use (&$lines) { $lines[] = $line; });
        };
        $this->assertSame(0, $run([$folder, '--name=Example plugins']));
        $list = json_decode((string)file_get_contents("$folder/plugins.json"), true);
        $this->assertSame('Example plugins', $list['name']);
        $this->assertSame(['1.1.0-beta', '1.0.0'], array_column($list['plugins'][0]['versions'], 'version'));
        $this->assertSame([false, true], array_column($list['plugins'][0]['versions'], 'stable'));
        $this->assertSame(hash_file('sha256', "$folder/shiny-1.0.0.zip"), $list['plugins'][0]['versions'][1]['sha256']);

        // Notes written by hand stay when it's run again; a new version is added.
        $list['plugins'][0]['versions'][1]['notes'] = 'The first one.';
        file_put_contents("$folder/plugins.json", json_encode($list));
        file_put_contents("$folder/shiny-1.2.0.zip", $this->Shiny('1.2.0'));
        $this->assertSame(0, $run([$folder]));
        $this->assertStringContainsString('New: shiny 1.2.0.', implode("\n", $lines));
        $list = json_decode((string)file_get_contents("$folder/plugins.json"), true);
        $this->assertSame('Example plugins', $list['name']);
        $this->assertSame('The first one.', $list['plugins'][0]['versions'][2]['notes']);

        // And a site reads it.
        $parsed = Marketplace::Parse($list, 'https://example.org/plugins/plugins.json');
        $this->assertSame('1.2.0', Marketplace::Pick($parsed['plugins'][0]['versions'])['version']);
        $this->assertSame('https://example.org/plugins/shiny-1.2.0.zip', Marketplace::Pick($parsed['plugins'][0]['versions'])['download']);
    }
}
