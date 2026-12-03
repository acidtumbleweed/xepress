<?php

namespace Xepress\Tests;

use Xepress\App;
use Xepress\Config;
use Xepress\Deploy\Deployer;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\UserRepository;
use Xepress\Security\RateLimit;
use Xepress\Sites\Sites;

/** Sub-sites: their own content and roles, the main site's accounts and sign-in. */
final class SitesTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery';
    private string $sites;
    private ?App $sub = null;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimit::$enabled = false;
        $this->sites = $this->storage . '/sub';
        putenv("XEPRESS_SITES=$this->sites");
        $this->Install(self::PASSWORD);
        // The main site's address: sub-sites are its subdomains.
        $config = require "$this->storage/config.php";
        file_put_contents("$this->storage/config.php", '<?php return ' . var_export(['url' => 'https://example.com'] + $config, true) . ';');
        $this->Boot();
    }

    protected function tearDown(): void
    {
        putenv('XEPRESS_SITES');
        RateLimit::$enabled = true;
        parent::tearDown();
    }

    private function MainConfig(): Config
    {
        return new Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage, true);
    }

    /** Makes the sub-site "blog" through Admin → Sites and boots it, sharing the browser's session with the main site. */
    private function MakeBlog(): void
    {
        $response = $this->Post('/admin/sites', ['name' => 'blog', 'title' => 'The Blog', 'password' => self::PASSWORD]);
        $this->assertSame(303, $response->status, self::Text($response));
        $this->Boot();
        $this->sub = new App($this->MainConfig()->ForSite("$this->sites/blog"), $this->session, false);
    }

    private function SubGet(string $route, array $query = []): Response
    {
        return $this->sub->Handle(new Request('GET', $route, $query, [], '', ''));
    }

    private function SubPost(string $route, array $data = [], bool $token = true): Response
    {
        if ($token)
        {
            $this->SubGet('/');
            $data += ['_token' => $this->session->Get('_csrf.blog')];
        }
        return $this->sub->Handle(new Request('POST', $route, [], $data, '', ''));
    }

    private function SignIn(string $email, string $password = self::PASSWORD, array $extra = []): Response
    {
        $this->Post('/signout');
        return $this->Post('/signin', ['email' => $email, 'password' => $password] + $extra);
    }

    public function testMakingASubSite(): void
    {
        $this->MakeBlog();
        $folder = "$this->sites/blog";
        foreach (['index.php', '.htaccess', 'storage/config.php', 'storage/.htaccess', 'uploads/.htaccess', 'build/admin/dashboard.php'] as $file)
            $this->assertFileExists("$folder/$file");
        $this->assertStringContainsString("define('XEPRESS_SITE', __DIR__);", file_get_contents("$folder/index.php"));
        $this->assertStringContainsString('/public/index.php', file_get_contents("$folder/index.php"));

        $site = require "$folder/storage/config.php";
        $this->assertSame('https://blog.example.com', $site['url']);
        $this->assertSame('blog', $site['site']);
        // Signing in is now shared with the subdomains.
        $this->assertSame('.example.com', (require "$this->storage/config.php")['cookie_domain']);
        $this->assertSame(['blog'], array_keys((new Sites($this->MainConfig()))->All()));

        $page = self::Text($this->Get('/admin/sites'));
        $this->assertStringContainsString('https://blog.example.com', $page);

        // Its own title and its own (empty) content.
        $this->assertStringContainsString('The Blog', $this->SubGet('/')->body);
        $this->assertStringNotContainsString('Test Site', $this->SubGet('/')->body);
    }

    public function testNamesAreChecked(): void
    {
        foreach (['www', 'my_blog', '-x', str_repeat('a', 41)] as $bad)
            $this->assertSame(422, $this->Post('/admin/sites', ['name' => $bad, 'password' => self::PASSWORD])->status, $bad);
        // It needs the owner's password.
        $this->session->Set('_confirmed_until', 0);
        $response = $this->Post('/admin/sites', ['name' => 'blog', 'password' => 'wrong']);
        $this->assertSame(422, $response->status);
        $this->assertDirectoryDoesNotExist("$this->sites/blog");
    }

    public function testTheMainOwnerOwnsTheSubSiteAndOthersAreMembersThere(): void
    {
        $this->MakeBlog();
        // The owner, signed in on the main site, is signed in here too, as the owner.
        $this->assertSame(200, $this->SubGet('/admin')->status);
        $this->assertSame(200, $this->SubGet('/admin/appearance')->status);

        // An editor on the main site is only a member here.
        (new UserRepository($this->Database()))->Create('Ed Itor', 'ed@example.com', self::PASSWORD, 'editor');
        $this->assertSame(303, $this->SignIn('ed@example.com')->status);
        $this->assertSame(200, $this->Get('/admin')->status);
        $response = $this->SubGet('/admin');
        $this->assertSame(303, $response->status);
        $this->assertSame('/account', $response->headers['Location']);
        $this->assertSame('https://example.com/account', $this->SubGet('/account')->headers['Location']);

        // The owner gives them a role there (by their email), which changes nothing on the main site.
        $this->assertSame(303, $this->SignIn('owner@example.com')->status);
        $response = $this->SubPost('/admin/users', ['email' => 'ed@example.com', 'role' => 'admin']);
        $this->assertSame(303, $response->status, self::Text($response));
        $this->assertSame(422, $this->SubPost('/admin/users', ['email' => 'nobody@example.com', 'role' => 'editor'])->status);

        $this->assertSame(303, $this->SignIn('ed@example.com')->status);
        $this->assertSame(200, $this->SubGet('/admin/appearance')->status);
        $this->assertSame(403, $this->Get('/admin/appearance')->status);
        $this->assertSame('editor', (new UserRepository($this->Database()))->FindByEmail('ed@example.com')['role']);

        // Sub-sites don't change accounts: no banning, deleting or handing over there.
        $this->assertSame(404, $this->SubPost('/admin/users/1/ban', ['length' => 'day'])->status);
        $this->assertSame(404, $this->SubGet('/admin/sites')->status);
        $this->assertSame(404, $this->SubGet('/admin/tools/updates')->status);
    }

    public function testSigningInHappensOnTheMainSiteAndComesBack(): void
    {
        $this->MakeBlog();
        $this->Post('/signout');
        $response = $this->SubGet('/admin');
        $this->assertSame('/signin?next=%2Fadmin', $response->headers['Location']);
        $response = $this->SubGet('/signin', ['next' => '/admin']);
        $this->assertSame('https://example.com/signin?next=' . rawurlencode('https://blog.example.com/admin'), $response->headers['Location']);
        $this->assertStringStartsWith('https://example.com/join?next=', $this->SubGet('/join')->headers['Location']);

        // The main site sends people back to a sub-site after signing in, but never anywhere else.
        $response = $this->SignIn('owner@example.com', self::PASSWORD, ['next' => 'https://blog.example.com/admin']);
        $this->assertSame('https://blog.example.com/admin', $response->headers['Location']);
        foreach (['https://evil.com/admin', 'https://blog.example.com.evil.com/', 'https://blog.example.com@evil.com/', '//evil.com'] as $next)
        {
            $response = $this->SignIn('owner@example.com', self::PASSWORD, ['next' => $next]);
            $this->assertSame('/site/admin', $response->headers['Location'], $next);
        }
        $this->assertSame(200, $this->SubGet('/admin')->status);

        // Signing out anywhere signs out everywhere.
        $this->assertSame(303, $this->SubPost('/signout')->status);
        $this->assertSame(303, $this->Get('/admin')->status);
    }

    public function testEachSiteHasItsOwnFormToken(): void
    {
        $this->MakeBlog();
        $this->Get('/');
        $main = $this->session->Get('_csrf');
        $this->SubGet('/');
        $this->assertNotSame($main, $this->session->Get('_csrf.blog'));
        // A page on one site can't post to the other with its token.
        $response = $this->SubPost('/admin/settings', ['_token' => $main, 'title' => 'Hacked'], false);
        $this->assertSame(419, $response->status);
    }

    public function testContentStaysOnItsSite(): void
    {
        $this->MakeBlog();
        $response = $this->SubPost('/admin/articles', ['title' => 'Only on the blog', 'body' => '<p>Hello.</p>', 'action' => 'publish', 'status' => 'draft']);
        $this->assertSame(303, $response->status, self::Text($response));
        $this->assertStringContainsString('Only on the blog', $this->SubGet('/')->body);
        $this->assertStringNotContainsString('Only on the blog', $this->Get('/')->body);
        // Written by the main site's owner, whose copy here carries their name.
        $this->assertStringContainsString('Owner', self::Text($this->SubGet('/admin')));
    }

    public function testABanOnTheMainSiteSignsThemOutEverywhere(): void
    {
        $this->MakeBlog();
        $users = new UserRepository($this->Database());
        $id = $users->Create('Mem Ber', 'mem@example.com', self::PASSWORD);
        $this->assertSame(303, $this->SignIn('mem@example.com')->status);
        $this->SubGet('/');
        $this->assertSame($id, $this->session->Get('_user'));
        $users->Ban($id, 'Spam', null, 1);
        $this->SubGet('/');
        $this->assertNull($this->session->Get('_user'));
    }

    public function testRemovingASubSiteKeepsItsFiles(): void
    {
        $this->MakeBlog();
        $this->assertSame(303, $this->Post('/admin/sites/blog/remove', ['confirm_name' => 'nope'])->status);
        $this->assertDirectoryExists("$this->sites/blog");
        $this->assertSame(303, $this->Post('/admin/sites/blog/remove', ['confirm_name' => 'blog'])->status);
        $this->assertDirectoryDoesNotExist("$this->sites/blog");
        $moved = glob("$this->storage/removed-sites/blog-*");
        $this->assertCount(1, $moved);
        $this->assertFileExists($moved[0] . '/storage/config.php');
    }

    public function testTheAdminsStylesAreServedWhereLinksDontWork(): void
    {
        $this->MakeBlog();
        @unlink("$this->sites/blog/assets");
        $response = $this->SubGet('/assets/admin.css');
        $this->assertSame(200, $response->status);
        $this->assertSame('text/css', $response->headers['Content-Type']);
        foreach (['/assets/../../src/Config.php', '/assets/vendor/../../index.php', '/plugins/x.php', '/assets/nothing.css'] as $route)
            $this->assertNotSame('text/css', $this->SubGet($route)->headers['Content-Type'] ?? '', $route);
    }

    public function testDeploysAndUpdatesNeverTouchSubSites(): void
    {
        $this->assertTrue(Deployer::ServerOwned('sub/blog/index.php'));
        $this->assertTrue(Deployer::ServerOwned('sub/blog/storage/config.php'));
        $this->assertFalse(Deployer::ServerOwned('src/Sites/Sites.php'));
    }

    public function testASubSiteRebuildsAfterTheMainSiteDoes(): void
    {
        $this->MakeBlog();
        $stamp = "$this->sites/blog/build/version";
        $main = trim(file_get_contents(dirname(__DIR__) . '/build/version'));
        $this->assertSame($main, trim(file_get_contents($stamp)));
        file_put_contents($stamp, 'an older build');
        $this->assertSame(200, $this->SubGet('/')->status);
        $this->assertSame($main, trim(file_get_contents($stamp)));
    }
}
