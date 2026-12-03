<?php

namespace Xepress\Tests;

use Xepress\App;
use Xepress\Config;
use Xepress\Http\Request;
use Xepress\Repository\UserRepository;
use Xepress\Security\RateLimit;
use Xepress\Security\Roles;
use Xepress\Storage\Quota;

/**
 * The storage limit: uploads stop when a site (or all the sites together) would go past it, the bin still counts,
 * imports check before they start, and the owner sets it in Admin → Tools → Storage.
 */
final class StorageTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery';
    private string $sites;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimit::$enabled = false;
        $this->sites = $this->storage . '/sub';
        putenv("XEPRESS_SITES=$this->sites");
        putenv('XEPRESS_STORAGE_LIMIT');
        $this->Install(self::PASSWORD);
    }

    protected function tearDown(): void
    {
        putenv('XEPRESS_SITES');
        putenv('XEPRESS_STORAGE_LIMIT');
        RateLimit::$enabled = true;
        parent::tearDown();
    }

    private function Config(): Config
    {
        return new Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage, true);
    }

    private function Limit(?int $bytes): void
    {
        Quota::SetLimit($this->Config(), $bytes);
        $this->Boot();
    }

    /** Uploads a text file of $bytes; returns the JSON answer. */
    private function UploadText(string $name, int $bytes): array
    {
        return json_decode($this->Upload([$name => str_repeat('a', $bytes)], ['format' => 'json'])->body, true);
    }

    public function testSizes(): void
    {
        $this->assertSame(10 * 1024 ** 3, Quota::ParseBytes('10G'));
        $this->assertSame(10 * 1024 ** 3, Quota::ParseBytes('10 GB'));
        $this->assertSame(500 * 1024 ** 2, Quota::ParseBytes('500mb'));
        $this->assertSame((int)(2.5 * 1024 ** 3), Quota::ParseBytes('2.5 GiB'));
        $this->assertSame(1024 ** 4, Quota::ParseBytes('1TB'));
        $this->assertSame(1234, Quota::ParseBytes(1234));
        foreach (['', '0', 'off', 'lots', '-5G', '10 GBs'] as $nothing)
            $this->assertNull(Quota::ParseBytes($nothing), $nothing);
        $this->assertSame('1.5 TB', Quota::Size((int)(1.5 * 1024 ** 4)));
    }

    public function testUploadsStopAtTheLimitAndTheBinCounts(): void
    {
        $this->Limit(25_000);
        $this->assertTrue($this->UploadText('one.txt', 10_000)['ok']);
        $this->assertTrue($this->UploadText('two.txt', 10_000)['ok']);
        $refused = $this->UploadText('three.txt', 10_000);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('“three.txt” (9.8 KB) doesn\'t fit: the site\'s files take 19.5 KB of the 24.4 KB allowed.', $refused['error']);
        $this->assertSame(2, (int)$this->Database()->Value('SELECT COUNT(*) FROM media'));
        $this->assertSame([], glob("$this->storage/uploads/*/*/three-*") ?: [], 'nothing left behind');

        // Binned files still take room; emptying the bin gives it back.
        $ids = array_map('intval', array_column($this->Database()->All('SELECT id FROM media'), 'id'));
        $this->Post('/admin/media/delete', ['ids' => $ids]);
        $this->assertFalse($this->UploadText('three.txt', 10_000)['ok']);
        $this->Post('/admin/media/purge', ['all' => '1']);
        $this->assertTrue($this->UploadText('three.txt', 10_000)['ok']);

        // The media page says how full it is.
        $page = $this->Get('/admin/media')->body;
        $this->assertStringContainsString('9.8 KB of 24.4 KB', $page);

        // No limit: anything the disk takes.
        $this->Limit(null);
        $this->assertTrue($this->UploadText('four.txt', 20_000)['ok']);
        $this->assertNull((new Quota($this->Config()))->Meter());
    }

    public function testTheCountFollowsTheDisk(): void
    {
        $quota = new Quota($this->Config());
        $this->assertSame(0, $quota->Used(true));
        $this->UploadText('one.txt', 5_000);
        $this->assertSame(5_000, (new Quota($this->Config()))->Used(), 'kept up to date without walking the folder');
        // A file put there by hand shows up when it's counted again.
        file_put_contents("$this->storage/uploads/extra.bin", str_repeat('x', 1_000));
        $this->assertSame(5_000, (new Quota($this->Config()))->Used());
        $this->assertSame(6_000, (new Quota($this->Config()))->Used(true));
        $this->Post('/admin/tools/storage/count');
        $this->assertSame(6_000, (new Quota($this->Config()))->Used());
    }

    public function testTheStorageScreen(): void
    {
        $this->UploadText('one.txt', 5_000);
        $page = $this->Get('/admin/tools/storage');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('This site\'s files: 4.9 KB', self::Text($page));
        $this->assertStringContainsString('No limit is set', self::Text($page));
        $this->assertStringContainsString('/site/admin/tools/storage', $this->Get('/admin/tools')->body);

        $this->assertSame(303, $this->Post('/admin/tools/storage', ['global' => '20 GB'])->status);
        $this->assertSame(20 * 1024 ** 3, (require "$this->storage/config.php")['storage_limit']);
        $this->Boot();
        $page = self::Text($this->Get('/admin/tools/storage'));
        $this->assertStringContainsString('The site uses 4.9 KB of 20 GB', $page);
        $this->assertStringContainsString('Storage limit for all the sites together: 20 GB.', $page);
        $this->assertStringContainsString('4.9 KB of 20 GB', $this->Get('/admin/tools')->body);

        $this->Post('/admin/tools/storage', ['global' => 'lots']);
        $this->assertStringContainsString('isn\'t a size', $this->session->TakeFlash()['text']);
        $this->Post('/admin/tools/storage', ['global' => '']);
        $this->assertArrayNotHasKey('storage_limit', require "$this->storage/config.php");

        // From the server's environment: shown, not changeable here.
        putenv('XEPRESS_STORAGE_LIMIT=5GB');
        $this->Boot();
        $this->assertStringContainsString('XEPRESS_STORAGE_LIMIT', $this->Get('/admin/tools/storage')->body);
        $this->Post('/admin/tools/storage', ['global' => '1 GB']);
        $this->assertArrayNotHasKey('storage_limit', require "$this->storage/config.php");
        $this->assertSame(5 * 1024 ** 3, Quota::LimitOf($this->Config()));
    }

    public function testOnlyTheOwner(): void
    {
        (new UserRepository($this->Database()))->Create('Ed Itor', 'ed@example.com', 'a-long-enough-password', Roles::ADMIN);
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'ed@example.com', 'password' => 'a-long-enough-password']);
        $this->assertSame(403, $this->Get('/admin/tools/storage')->status);
        $this->assertSame(403, $this->Post('/admin/tools/storage', ['global' => '1 GB'])->status);
        $this->assertArrayNotHasKey('storage_limit', require "$this->storage/config.php");
        $this->assertStringNotContainsString('/admin/tools/storage', $this->Get('/admin/tools')->body);
    }

    public function testImportsCheckFirst(): void
    {
        $this->Limit(30_000);
        $json = json_encode(['format' => 'xepress-content', 'version' => 1, 'media' => [
            ['key' => 'a', 'name' => 'a.txt', 'data' => base64_encode(str_repeat('a', 20_000))],
            ['key' => 'b', 'name' => 'b.txt', 'data' => base64_encode(str_repeat('b', 20_000))],
        ]]);
        $text = self::Text($this->PostFile('/admin/tools/content/check', 'content.json', $json));
        $this->assertStringContainsString('The new files take 39.1 KB, but there\'s only room for 29.3 KB more', $text);
        $this->Post('/admin/tools/content/import', ['mode' => 'skip']);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM media'));
    }

    public function testSubSitesShareTheGlobalLimitAndCanHaveTheirOwn(): void
    {
        $config = require "$this->storage/config.php";
        file_put_contents("$this->storage/config.php", '<?php return ' . var_export(['url' => 'https://example.com'] + $config, true) . ';');
        $this->Boot();
        $this->assertSame(303, $this->Post('/admin/sites', ['name' => 'blog', 'title' => 'The Blog', 'password' => self::PASSWORD])->status);
        $this->Boot();
        $blog = $this->Config()->ForSite("$this->sites/blog");
        $sub = new App($blog, $this->session, false);
        $upload = function (string $name, int $bytes) use (&$sub): array {
            $sub->Handle(new Request('GET', '/', [], [], '', ''));
            $tmp = tempnam($this->storage, 'upload');
            file_put_contents($tmp, str_repeat('s', $bytes));
            $file = ['name' => $name, 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => $bytes];
            return json_decode($sub->Handle(new Request('POST', '/admin/media', ['format' => 'json'], ['_token' => $this->session->Get('_csrf.blog')], '', '', false, '', [$file]))->body, true);
        };

        $this->Post('/admin/tools/storage', ['global' => '1 MB']);
        $this->Boot();
        $this->assertTrue($upload('post.txt', 600_000)['ok']);
        $this->assertTrue(is_file(glob("$this->sites/blog/uploads/*/*/post-*.txt")[0] ?? ''), 'in the sub-site\'s own uploads');
        // The main site is now short of room: the blog's files count against the same limit.
        $refused = $this->UploadText('main.txt', 600_000);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('the sites\' files take 586.5 KB of the 1 MB allowed', $refused['error']);

        // A sub-site's own limit, set on the main site.
        $this->Post('/admin/tools/storage', ['global' => '', 'site' => ['blog' => '1 MB']]);
        $this->Boot();
        $this->assertSame(1024 ** 2, Quota::LimitOf($this->Config()->ForSite("$this->sites/blog")));
        $this->assertStringContainsString('the sub-site blog: 1 MB', self::Text($this->Get('/admin/tools/storage')));
        $sub = new App($this->Config()->ForSite("$this->sites/blog"), $this->session, false);
        $this->assertStringContainsString('this site\'s files take 586.5 KB of its 1 MB', $upload('more.txt', 500_000)['error']);
        $this->assertTrue($this->UploadText('main.txt', 600_000)['ok'], 'the main site has no limit now');

        // The sub-site shows its limits; it can't change them.
        $page = self::Text($sub->Handle(new Request('GET', '/admin/tools/storage', [], [], '', '')));
        $this->assertStringContainsString('This sub-site may use up to 1 MB', $page);
        $this->assertStringNotContainsString('Save the limits', $page);
    }
}
