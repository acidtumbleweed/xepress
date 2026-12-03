<?php

namespace Xepress\Tests;

use Xepress\Deploy\Deployer;
use Xepress\Deploy\FolderRemote;
use Xepress\Deploy\Package;

/** bin/deploy's core: what goes up, what's deleted, and that the server's own files are never touched. */
final class DeployTest extends \PHPUnit\Framework\TestCase
{
    private string $dir;
    private string $package;
    private string $server;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/xepress-deploy-test-' . bin2hex(random_bytes(4));
        $this->package = "$this->dir/package";
        $this->server = "$this->dir/server";
        mkdir($this->server, 0775, true);
        $this->Write([
            '.htaccess' => 'rewrite',
            'public/index.php' => '<?php // v1',
            'src/A.php' => 'a1',
            'src/Old/B.php' => 'b1',
            'storage/.htaccess' => 'Require all denied',
            'storage/config.php' => 'secret',          // never in a package, but if it were: never uploaded
            'public/uploads/.htaccess' => 'deny',
        ]);
    }

    protected function tearDown(): void
    {
        Package::RemoveTree($this->dir);
    }

    private function Write(array $files): void
    {
        foreach ($files as $path => $content)
        {
            @mkdir(dirname("$this->package/$path"), 0775, true);
            file_put_contents("$this->package/$path", $content);
        }
    }

    private function Deploy(bool $force = false, ?FolderRemote $remote = null): array
    {
        $deployer = new Deployer($remote ?? new FolderRemote($this->server));
        $files = Deployer::Hashes($this->package);
        $plan = $deployer->Plan($files, false, $force);
        if (!$plan['blockers'])
            $deployer->Apply($plan, $this->package, $files, ['commit' => 'abc']);
        return $plan;
    }

    public function testServerOwnedFiles(): void
    {
        $this->assertTrue(Deployer::ServerOwned('storage/config.php'));
        $this->assertTrue(Deployer::ServerOwned('storage/deploy-manifest.json'));
        $this->assertTrue(Deployer::ServerOwned('public/uploads/2026/photo.jpg'));
        $this->assertFalse(Deployer::ServerOwned('storage/.htaccess'));
        $this->assertFalse(Deployer::ServerOwned('public/uploads/.htaccess'));
        $this->assertFalse(Deployer::ServerOwned('build/themes/default/page.php'));
    }

    public function testFirstDeployUploadsEverythingAndRemovesThePlaceholder(): void
    {
        file_put_contents("$this->server/default.php", 'hosting placeholder');
        $plan = $this->Deploy();
        $this->assertTrue($plan['first']);
        $this->assertSame(['default.php'], $plan['placeholders']);
        $this->assertFileDoesNotExist("$this->server/default.php");
        $this->assertSame('a1', file_get_contents("$this->server/src/A.php"));
        $this->assertFileExists("$this->server/storage/.htaccess");
        $this->assertFileDoesNotExist("$this->server/storage/config.php");
        // Entry points go last.
        $this->assertSame(['public/index.php', '.htaccess'], array_slice($plan['upload'], -2));
        $manifest = json_decode(file_get_contents("$this->server/" . Deployer::MANIFEST), true);
        $this->assertSame('abc', $manifest['commit']);
        $this->assertArrayHasKey('src/A.php', $manifest['files']);
        $this->assertArrayNotHasKey('storage/config.php', $manifest['files']);
    }

    public function testRefusesAFolderWithOtherFilesUnlessForced(): void
    {
        file_put_contents("$this->server/wordpress.php", 'someone else');
        $plan = $this->Deploy();
        $this->assertNotEmpty($plan['blockers']);
        $this->assertFileDoesNotExist("$this->server/src/A.php");

        $this->Deploy(true);
        $this->assertFileExists("$this->server/src/A.php");
        $this->assertSame('someone else', file_get_contents("$this->server/wordpress.php"));
    }

    public function testUpdateUploadsChangesDeletesOnlyItsOwnFilesAndKeepsServerData(): void
    {
        $this->Deploy();
        // What the site made meanwhile.
        @mkdir("$this->server/public/uploads/2026", 0775, true);
        file_put_contents("$this->server/public/uploads/2026/photo.jpg", 'photo');
        file_put_contents("$this->server/storage/config.php", 'the real config');
        @mkdir("$this->server/build/themes/mine", 0775, true);
        file_put_contents("$this->server/build/themes/mine/page.php", 'a theme built on the site');

        file_put_contents("$this->package/src/A.php", 'a2');
        unlink("$this->package/src/Old/B.php");
        rmdir("$this->package/src/Old");
        $this->Write(['src/C.php' => 'c1']);

        $plan = $this->Deploy();
        $this->assertFalse($plan['first']);
        $this->assertSame(['src/A.php', 'src/C.php'], $plan['upload']);
        $this->assertSame(['src/Old/B.php'], $plan['delete']);
        $this->assertSame('a2', file_get_contents("$this->server/src/A.php"));
        $this->assertDirectoryDoesNotExist("$this->server/src/Old");
        $this->assertSame([], glob("$this->server/src/.*.xpdeploy"));
        $this->assertSame('photo', file_get_contents("$this->server/public/uploads/2026/photo.jpg"));
        $this->assertSame('the real config', file_get_contents("$this->server/storage/config.php"));
        $this->assertSame('a theme built on the site', file_get_contents("$this->server/build/themes/mine/page.php"));

        $plan = $this->Deploy();
        $this->assertSame([], $plan['upload']);
        $this->assertSame([], $plan['delete']);
    }

    public function testAManifestListingServerFilesNeverDeletesThem(): void
    {
        $this->Deploy();
        file_put_contents("$this->server/storage/config.php", 'the real config');
        $path = "$this->server/" . Deployer::MANIFEST;
        $manifest = json_decode(file_get_contents($path), true);
        $manifest['files']['storage/config.php'] = 'x';
        file_put_contents($path, json_encode($manifest));

        $plan = $this->Deploy();
        $this->assertSame([], $plan['delete']);
        $this->assertFileExists("$this->server/storage/config.php");
    }

    public function testADeployCutShortContinuesWhereItStopped(): void
    {
        $this->Deploy();
        for ($i = 0; $i < 150; $i++)
            $this->Write([sprintf('vendor/f%03d.php', $i) => "v$i"]);

        $flaky = new class("$this->server") extends \Xepress\Deploy\FolderRemote {
            public int $puts = 0;
            public function Put(string $path, string $local): void
            {
                if (str_starts_with($path, 'vendor/') && ++$this->puts > 120)
                    throw new \RuntimeException('connection lost');
                parent::Put($path, $local);
            }
        };
        try
        {
            $this->Deploy(false, $flaky);
            $this->fail('expected the upload to fail');
        }
        catch (\RuntimeException $e)
        {
            $this->assertSame('connection lost', $e->getMessage());
        }
        // The manifest was saved every 100 files: only the rest goes up again.
        $plan = $this->Deploy();
        $this->assertCount(50, $plan['upload']);
        $this->assertFileExists("$this->server/vendor/f149.php");
    }
}
