<?php

namespace Xepress\Tests;

use Xepress\Deploy\Deployer;
use Xepress\Deploy\Package;
use Xepress\Plugin\Http;
use Xepress\Update\Release;
use Xepress\Update\Updater;

/** A site updating itself: only signed releases, only xepress's own files, a backup first. */
final class UpdateTest extends \PHPUnit\Framework\TestCase
{
    private string $dir;
    private string $root;
    private string $secret;
    private string $public;
    /** @var array<string, string> url => body */
    private array $web = [];
    private int $calls = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/xepress-update-test-' . bin2hex(random_bytes(4));
        $this->root = "$this->dir/site";
        foreach ([
            'src/Config.php' => "<?php class Config { const VERSION = '0.1.0'; }",
            'src/Old.php' => 'old',
            'public/index.php' => '<?php // 0.1.0',
            'storage/.htaccess' => 'Require all denied',
            'storage/xepress.sqlite' => 'the database',
            'public/uploads/2026/photo.jpg' => 'photo',
        ] as $path => $content)
        {
            @mkdir(dirname("$this->root/$path"), 0775, true);
            file_put_contents("$this->root/$path", $content);
        }
        [$this->secret, $this->public] = Release::KeyPair();
        Updater::$keys = [$this->public];
        Http::$transport = function (string $method, string $url) {
            $this->calls++;
            return isset($this->web[$url]) ? ['status' => 200, 'body' => $this->web[$url]] : ['status' => 404, 'body' => '{}'];
        };
    }

    protected function tearDown(): void
    {
        Updater::$keys = null;
        Http::$transport = null;
        Package::RemoveTree($this->dir);
    }

    private function Updater(string $current = '0.1.0'): Updater
    {
        return new Updater($this->root, "$this->root/storage", new Http("$this->dir/cache", 'test'), $current, 'https://releases.test/latest');
    }

    /** Publish a release on the fake web: its files, signed (or not quite). */
    private function Publish(string $version, array $files, ?callable $tamper = null, ?string $secret = null, ?string $signedVersion = null): void
    {
        $files += ['src/Config.php' => "<?php class Config { const VERSION = '$version'; }", 'public/index.php' => "<?php // $version"];
        $zipFile = "$this->dir/xepress-$version.zip";
        @mkdir($this->dir, 0775, true);
        $zip = new \ZipArchive();
        $zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $path => $content)
            $zip->addFromString($path, $content);
        $zip->close();
        $sig = Release::Sign($zipFile, $signedVersion ?? $version, $secret ?? $this->secret);
        $body = (string)file_get_contents($zipFile);
        if ($tamper)
            $body = $tamper($body);
        $this->web["https://releases.test/xepress-$version.zip"] = $body;
        $this->web["https://releases.test/xepress-$version.zip.sig"] = $sig;
        $this->web['https://releases.test/latest'] = json_encode([
            'tag_name' => "v$version", 'name' => "xepress $version", 'body' => "What's new\n- things", 'html_url' => "https://github.test/v$version",
            'published_at' => '2026-12-01T10:00:00Z',
            'assets' => [
                ['name' => "xepress-$version.zip", 'browser_download_url' => "https://releases.test/xepress-$version.zip"],
                ['name' => "xepress-$version.zip.sig", 'browser_download_url' => "https://releases.test/xepress-$version.zip.sig"],
            ],
        ]);
    }

    public function testChecksTheFeedAndRemembersTheAnswer(): void
    {
        $updater = $this->Updater();
        $this->assertStringStartsWith('No release found', $updater->Check()['error']);
        $this->assertFalse($updater->Available());

        $this->Publish('0.2.0', []);
        $check = $updater->Check(true);
        $this->assertSame('0.2.0', $check['release']['version']);
        $this->assertTrue($updater->Newer($check['release']));
        $this->assertTrue($updater->Available());
        $calls = $this->calls;
        $updater->Check();
        $this->assertSame($calls, $this->calls, 'a recent answer is reused');
        $this->assertFalse($this->Updater('0.2.0')->Available());
    }

    public function testAGitCheckoutKnowsWhichCommitItsBuildCameFrom(): void
    {
        $git = "$this->dir/checkout";
        @mkdir("$git/.git/refs/heads", 0775, true);
        $stamp = fn() => \Xepress\Console\Commands::SourceStamp($git);
        $this->assertSame('', $stamp(), 'not a git checkout');
        $a = str_repeat('a', 40);
        $b = str_repeat('b', 40);
        file_put_contents("$git/.git/HEAD", "ref: refs/heads/main\n");
        file_put_contents("$git/.git/refs/heads/main", "$a\n");
        $this->assertSame(\Xepress\Config::VERSION . " $a", $stamp());
        unlink("$git/.git/refs/heads/main");
        file_put_contents("$git/.git/packed-refs", "# pack-refs\n$b refs/heads/main\n");
        $this->assertSame(\Xepress\Config::VERSION . " $b", $stamp(), 'from packed refs');
        file_put_contents("$git/.git/HEAD", "$a\n");
        $this->assertSame(\Xepress\Config::VERSION . " $a", $stamp(), 'a detached checkout');
        file_put_contents("$git/.git/HEAD", "ref: ../../etc/passwd\n");
        $this->assertSame('', $stamp());
    }

    public function testAPackagedCopyNamesItsOwnSourceAndBuildFolder(): void
    {
        // A desktop app: no .git, the code's folder replaced with each version, the build in the app's data folder.
        putenv('XEPRESS_SOURCE=abc123');
        putenv("XEPRESS_BUILD=$this->dir/elsewhere/build/");
        try
        {
            $this->assertSame(\Xepress\Config::VERSION . ' abc123', \Xepress\Console\Commands::SourceStamp("$this->dir/none"));
            $config = \Xepress\Config::Load("$this->dir/none");
            $this->assertSame("$this->dir/elsewhere/build", $config->Build());
            $this->assertSame("$this->dir/sub/one/build", $config->ForSite("$this->dir/sub/one")->Build(), 'a sub-site keeps its own');
        }
        finally
        {
            putenv('XEPRESS_SOURCE');
            putenv('XEPRESS_BUILD');
        }
    }

    public function testReadsAPrivateRepositoryWithATokenAndNeverSendsItElsewhere(): void
    {
        $this->Publish('0.2.0', ['src/New.php' => 'new']);
        $public = $this->web;
        $seen = [];
        // GitHub with a private repository: the feed and the API's file addresses need the token; files come from a
        // storage server through a redirect, which refuses a request carrying the token.
        Http::$transport = function (string $method, string $url, array $headers, ?string $body, bool $follow) use ($public, &$seen) {
            $auth = $headers['Authorization'] ?? '';
            $seen[] = [parse_url($url, PHP_URL_HOST), $auth];
            if (str_starts_with($url, 'https://storage.test/'))
                return $auth !== '' ? ['status' => 400, 'body' => 'only one auth mechanism'] : ['status' => 200, 'body' => $public['https://releases.test/' . basename((string)parse_url($url, PHP_URL_PATH))]];
            if ($auth !== 'Bearer github_pat_test0123456789abcdef')
                return ['status' => 404, 'body' => '{}'];
            if ($url === 'https://releases.test/latest')
            {
                $json = json_decode($public[$url], true);
                foreach ($json['assets'] as &$asset)
                    $asset['url'] = 'https://releases.test/assets/' . $asset['name'];
                return ['status' => 200, 'body' => json_encode($json)];
            }
            if (str_starts_with($url, 'https://releases.test/assets/') && !$follow && ($headers['Accept'] ?? '') === 'application/octet-stream')
                return ['status' => 302, 'body' => '', 'headers' => ['location' => 'https://storage.test/' . basename($url) . '?signed=1']];
            return ['status' => 404, 'body' => '{}'];
        };

        $this->assertStringContainsString('repository is private', $this->Updater()->Check(true)['error']);

        $updater = new Updater($this->root, "$this->root/storage", new Http("$this->dir/cache", 'test'), '0.1.0', 'https://releases.test/latest', true, 'github_pat_test0123456789abcdef');
        $this->assertTrue($updater->HasToken());
        $release = $updater->Check(true)['release'];
        $this->assertSame('0.2.0', $release['version']);
        $updater->Apply($release);
        $this->assertSame('new', file_get_contents("$this->root/src/New.php"));
        foreach ($seen as [$host, $auth])
            if ($host !== 'releases.test')
                $this->assertSame('', $auth, "the token never goes to $host");
        $this->assertContains(['storage.test', ''], $seen);
    }

    public function testInstallsASignedReleaseOverTheSiteAndKeepsItsData(): void
    {
        $this->Publish('0.2.0', ['src/New.php' => 'new']);
        $updater = $this->Updater();
        $this->assertNull($updater->Blocker());
        $done = $updater->Apply($updater->Check(true)['release']);

        $this->assertSame(['from' => '0.1.0', 'to' => '0.2.0'], array_intersect_key($done, ['from' => 1, 'to' => 1]));
        $this->assertStringContainsString("'0.2.0'", file_get_contents("$this->root/src/Config.php"));
        $this->assertSame('new', file_get_contents("$this->root/src/New.php"));
        $this->assertSame('old', file_get_contents("$this->root/src/Old.php"), 'a site without a manifest: nothing is deleted');
        $this->assertSame('the database', file_get_contents("$this->root/storage/xepress.sqlite"));
        $this->assertSame('photo', file_get_contents("$this->root/public/uploads/2026/photo.jpg"));
        $this->assertDirectoryDoesNotExist("$this->root/storage/updates");
        $this->assertSame('0.2.0', $updater->Pending()['to']);

        $backup = new \ZipArchive();
        $this->assertTrue($backup->open($done['backup']));
        $this->assertStringContainsString("'0.1.0'", $backup->getFromName('src/Config.php'));
        $backup->close();

        // The next release drops a file: it goes, since the first update listed it.
        $this->Publish('0.3.0', []);
        $next = $this->Updater('0.2.0');
        $next->Apply($next->Check(true)['release']);
        $this->assertFileDoesNotExist("$this->root/src/New.php");
        $this->assertFileExists("$this->root/src/Old.php");
        $manifest = json_decode(file_get_contents("$this->root/" . Deployer::MANIFEST), true);
        $this->assertSame('0.3.0', $manifest['version']);
    }

    /** @return array<string, array{callable, string}> */
    public static function BadReleases(): array
    {
        return [
            'changed after signing' => [fn(self $t) => $t->Publish('0.2.0', ['src/New.php' => 'new'], fn(string $zip) => $zip . 'x'), 'doesn\'t match its signature'],
            'someone else\'s key' => [fn(self $t) => $t->Publish('0.2.0', [], null, Release::KeyPair()[0]), 'key this site doesn\'t trust'],
            'an older release relabelled' => [fn(self $t) => $t->Publish('0.2.0', [], null, null, '0.1.5'), 'for another version'],
            'a path out of the site' => [fn(self $t) => $t->Publish('0.2.0', ['../evil.php' => '<?php evil();']), 'isn\'t allowed'],
            'not the version it says' => [fn(self $t) => $t->Publish('0.2.0', ['src/Config.php' => "<?php const VERSION = '0.0.9';"]), 'isn\'t xepress 0.2.0'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('BadReleases')]
    public function testRefusesBadReleasesAndChangesNothing(callable $publish, string $why): void
    {
        $publish($this);
        $updater = $this->Updater();
        try
        {
            $updater->Apply($updater->Check(true)['release']);
            $this->fail('expected the update to be refused');
        }
        catch (\RuntimeException $e)
        {
            $this->assertStringContainsString($why, $e->getMessage());
        }
        $this->assertStringContainsString("'0.1.0'", file_get_contents("$this->root/src/Config.php"));
        $this->assertFileDoesNotExist("$this->root/src/New.php");
        $this->assertFileDoesNotExist("$this->dir/evil.php");
        $this->assertNull($updater->Pending());
    }

    public function testWhenASiteCantUpdateItself(): void
    {
        mkdir("$this->root/.git");
        $this->assertStringContainsString('git checkout', $this->Updater()->Blocker());
        rmdir("$this->root/.git");

        Updater::$keys = [];
        $this->assertStringContainsString('no release key', $this->Updater()->Blocker());
        Updater::$keys = [$this->public];

        $off = new Updater($this->root, "$this->root/storage", new Http("$this->dir/cache", 'test'), '0.1.0', 'https://releases.test/latest', false);
        $this->assertStringContainsString('switched off', $off->Blocker());

        $this->Publish('0.1.0', []);
        $this->assertFalse($this->Updater()->Newer($this->Updater()->Check(true)['release']));
    }
}
