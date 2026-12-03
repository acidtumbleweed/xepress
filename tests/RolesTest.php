<?php

namespace Xepress\Tests;

use Xepress\Repository\UserRepository;
use Xepress\Security\RateLimit;
use Xepress\Security\Roles;

/** Who may do what: members, contributors, authors, editors, admins and the owner. */
final class RolesTest extends TestCase
{
    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        RateLimit::$enabled = false;
        $this->Install();
    }

    protected function tearDown(): void
    {
        RateLimit::$enabled = true;
        parent::tearDown();
    }

    /** Makes an account with this role and returns its id. */
    private function Person(string $name, string $role): int
    {
        return (new UserRepository($this->Database()))->Create($name, strtolower(str_replace(' ', '.', $name)) . '@example.com', self::PASSWORD, $role);
    }

    private function SignInAs(string $name): void
    {
        $this->Post('/signout');
        $response = $this->Post('/signin', ['email' => strtolower(str_replace(' ', '.', $name)) . '@example.com', 'password' => self::PASSWORD]);
        $this->assertSame(303, $response->status, self::Text($response));
    }

    private function SignInAsOwner(): void
    {
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
    }

    private function ArticleStatus(int $id): string
    {
        return (string)$this->Database()->Value('SELECT status FROM articles WHERE id = ?', [$id]);
    }

    public function testTheInstallerMakesTheOwner(): void
    {
        $this->assertSame(Roles::OWNER, $this->Database()->Value('SELECT role FROM users WHERE email = ?', ['owner@example.com']));
    }

    public function testAnyoneCanJoinAsAMemberWhoCantReachTheAdmin(): void
    {
        $this->Post('/signout');
        $joined = $this->Post('/join', ['name' => 'Mel Member', 'email' => 'mel@example.com', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        $this->assertSame(303, $joined->status, self::Text($joined));
        $this->assertSame(Roles::MEMBER, $this->Database()->Value('SELECT role FROM users WHERE email = ?', ['mel@example.com']));

        foreach (['/admin', '/admin/media', '/admin/settings', '/admin/users', '/admin/appearance'] as $route)
            $this->assertStringStartsWith('/site/account', (string)($this->Get($route)->headers['Location'] ?? ''), $route);
        $this->assertSame(200, $this->Get('/account')->status);
    }

    public function testJoiningCanBeClosed(): void
    {
        $this->Post('/admin/settings', ['title' => 'Test Site', 'tagline' => '', 'per_page' => '10', 'registration' => 'closed']);
        $this->Post('/signout');
        $this->assertSame(403, $this->Post('/join', ['name' => 'Nope', 'email' => 'nope@example.com', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD])->status);
        $this->assertNull($this->Database()->Value('SELECT id FROM users WHERE email = ?', ['nope@example.com']));
    }

    public function testContributorsSendArticlesForReview(): void
    {
        $this->Person('Cora Contributor', Roles::CONTRIBUTOR);
        $this->SignInAs('Cora Contributor');

        $id = $this->Write('My first piece', 'Words.', 'publish');
        $this->assertSame('pending', $this->ArticleStatus($id), 'publishing becomes "waiting for review"');
        $this->assertSame(404, $this->Get('/article/my-first-piece')->status);

        // Contributors can't upload or reach site settings.
        $this->assertSame(422, $this->Upload(['photo.png' => self::Png()], ['format' => 'json'])->status);
        $this->assertSame(403, $this->Get('/admin/settings')->status);

        // An editor publishes it; after that the contributor can't change it.
        $this->Person('Eddie Editor', Roles::EDITOR);
        $this->SignInAs('Eddie Editor');
        $this->assertStringContainsString('waiting for review', strtolower(self::Text($this->Get('/admin'))));
        $this->Post("/admin/articles/$id", ['title' => 'My first piece', 'slug' => 'my-first-piece', 'body' => 'Words.', 'action' => 'publish']);
        $this->assertSame('published', $this->ArticleStatus($id));

        $this->SignInAs('Cora Contributor');
        $this->Post("/admin/articles/$id", ['title' => 'Changed', 'slug' => 'my-first-piece', 'body' => 'Changed.', 'action' => 'save']);
        $this->assertSame('My first piece', $this->Database()->Value('SELECT title FROM articles WHERE id = ?', [$id]));
        $this->Post("/admin/articles/$id/delete");
        $this->assertSame('published', $this->ArticleStatus($id));
    }

    public function testAuthorsPublishAndChangeOnlyTheirOwn(): void
    {
        $theirs = $this->Write('The owner\'s article');
        $this->Person('Ava Author', Roles::AUTHOR);
        $this->SignInAs('Ava Author');

        $mine = $this->Write('Ava writes');
        $this->assertSame('published', $this->ArticleStatus($mine));
        $dashboard = self::Text($this->Get('/admin'));
        $this->assertStringContainsString('Ava writes', $dashboard);
        $this->assertStringNotContainsString('The owner\'s article', $dashboard);

        $this->Post("/admin/articles/$theirs", ['title' => 'Taken over', 'body' => 'x', 'action' => 'save']);
        $this->assertSame('The owner\'s article', $this->Database()->Value('SELECT title FROM articles WHERE id = ?', [$theirs]));
        $this->Post("/admin/articles/$theirs/delete");
        $this->assertNotNull($this->Database()->Value('SELECT id FROM articles WHERE id = ?', [$theirs]));
        $this->assertStringStartsWith('/site/admin', (string)$this->Get("/admin/articles/$theirs/edit")->headers['Location']);
    }

    public function testAuthorsChangeOnlyTheFilesTheyUploaded(): void
    {
        $this->Upload(['owners.png' => self::Png()], ['format' => 'json']);
        $owners = (int)$this->Database()->Value('SELECT id FROM media WHERE original_name = ?', ['owners.png']);

        $this->Person('Ava Author', Roles::AUTHOR);
        $this->SignInAs('Ava Author');
        $this->assertSame(200, $this->Upload(['avas.png' => self::Png()], ['format' => 'json'])->status);
        $avas = (int)$this->Database()->Value('SELECT id FROM media WHERE original_name = ?', ['avas.png']);
        $this->assertNotNull($this->Database()->Value('SELECT uploaded_by FROM media WHERE id = ?', [$avas]));

        $this->assertSame(422, $this->app->Handle(new \Xepress\Http\Request('POST', "/admin/media/$owners/delete", ['format' => 'json'], ['_token' => $this->session->Get('_csrf')], '/site', '/site'))->status);
        $this->assertNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$owners]));
        $this->Post('/admin/media/delete', ['ids' => "$avas,$owners"]);
        $this->assertNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$avas]), 'nothing is deleted when some of it isn\'t theirs');
        $this->Post("/admin/media/$avas/delete");
        $this->assertNotNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$avas]));

        // Authors make folders, but only editors and up rename, move or delete them, or use the bin.
        $this->Post('/admin/media/folders', ['name' => 'Ava\'s']);
        $folder = (int)$this->Database()->Value('SELECT id FROM media_folders WHERE name = ?', ['Ava\'s']);
        $this->assertGreaterThan(0, $folder);
        $this->Post("/admin/media/folders/$folder/delete");
        $this->assertNull($this->Database()->Value('SELECT deleted_at FROM media_folders WHERE id = ?', [$folder]));
        $this->Post('/admin/media/purge', ['all' => '1']);
        $this->assertNotNull($this->Database()->Value('SELECT id FROM media WHERE id = ?', [$avas]), 'authors can\'t empty the bin');
    }

    public function testOnlyTheOwnerUpdatesXepress(): void
    {
        \Xepress\Plugin\Http::$transport = fn() => ['status' => 404, 'body' => '{}'];
        try
        {
            $this->SignInAsOwner();
            $this->assertStringContainsString('Updates…', self::Text($this->Get('/admin/tools')));
            $page = self::Text($this->Get('/admin/tools/updates'));
            $this->assertStringContainsString('This site runs xepress ' . \Xepress\Config::VERSION, $page);
            $this->assertStringContainsString('repository is private', $page);
            // This test runs from a git checkout, which updates with git.
            $this->assertStringContainsString('git checkout', $page);
            $this->assertStringContainsString('No token is saved', $page);

            // A private repository: the token is saved (signing in counts as the password), never shown again.
            $sent = [];
            \Xepress\Plugin\Http::$transport = function (string $m, string $url, array $headers) use (&$sent) { $sent[] = $headers['Authorization'] ?? ''; return ['status' => 404, 'body' => '{}']; };
            $this->Post('/admin/tools/updates/token', ['token' => 'not a token']);
            $this->assertStringNotContainsString('update_token', (string)file_get_contents("$this->storage/config.php"));
            $this->Post('/admin/tools/updates/token', ['token' => 'github_pat_SECRET0123456789abcdef']);
            $this->assertStringContainsString('github_pat_SECRET0123456789abcdef', (string)file_get_contents("$this->storage/config.php"));
            $this->assertSame('Bearer github_pat_SECRET0123456789abcdef', end($sent), 'checked again with the token');
            $this->assertStringNotContainsString('SECRET0123456789', $this->Get('/admin/tools/updates')->body);
            $this->Post('/admin/tools/updates/token', ['remove' => '1']);
            $this->assertStringNotContainsString('update_token', (string)file_get_contents("$this->storage/config.php"));

            $this->Person('Adi Admin', Roles::ADMIN);
            $this->SignInAs('Adi Admin');
            $this->assertStringNotContainsString('Updates…', self::Text($this->Get('/admin/tools')));
            $this->assertSame(403, $this->Get('/admin/tools/updates')->status);
            $this->assertSame(403, $this->Post('/admin/tools/updates/apply', ['version' => '9.9.9'])->status);
            $this->assertSame(403, $this->Post('/admin/tools/updates/token', ['token' => 'github_pat_SECRET0123456789abcdef'])->status);
        }
        finally
        {
            \Xepress\Plugin\Http::$transport = null;
        }
    }

    public function testPeopleAdmin(): void
    {
        $member = $this->Person('Mel Member', Roles::MEMBER);
        $admin = $this->Person('Adi Admin', Roles::ADMIN);

        // An admin promotes a member, but can't make admins or change the owner.
        $this->SignInAs('Adi Admin');
        $this->Post("/admin/users/$member", ['name' => 'Mel Member', 'email' => 'mel.member@example.com', 'role' => Roles::EDITOR]);
        $this->assertSame(Roles::EDITOR, $this->Database()->Value('SELECT role FROM users WHERE id = ?', [$member]));
        $this->Post("/admin/users/$member", ['name' => 'Mel Member', 'email' => 'mel.member@example.com', 'role' => Roles::ADMIN]);
        $this->assertSame(Roles::EDITOR, $this->Database()->Value('SELECT role FROM users WHERE id = ?', [$member]));
        $owner = (int)$this->Database()->Value('SELECT id FROM users WHERE role = ?', [Roles::OWNER]);
        $this->Post("/admin/users/$owner", ['name' => 'Owner', 'email' => 'owner@example.com', 'role' => Roles::MEMBER]);
        $this->assertSame(Roles::OWNER, $this->Database()->Value('SELECT role FROM users WHERE id = ?', [$owner]));

        // Editors don't see People at all.
        $this->SignInAs('Mel Member');
        $this->assertSame(403, $this->Get('/admin/users')->status);

        // The owner makes admins; a banned account is signed out and can't sign in.
        $this->SignInAsOwner();
        $this->Post("/admin/users/$member", ['name' => 'Mel Member', 'email' => 'mel.member@example.com', 'role' => Roles::ADMIN]);
        $this->assertSame(Roles::ADMIN, $this->Database()->Value('SELECT role FROM users WHERE id = ?', [$member]));
        $this->Post("/admin/users/$admin/ban", ['length' => 'forever', 'reason' => 'Spam']);
        $this->assertSame('banned', $this->Database()->Value('SELECT status FROM users WHERE id = ?', [$admin]));
        $this->Post('/signout');
        $refused = $this->Post('/signin', ['email' => 'adi.admin@example.com', 'password' => self::PASSWORD]);
        $this->assertSame(422, $refused->status);
        $this->assertStringContainsString('Reason: Spam', self::Text($refused));
        // Their email stays taken.
        $this->assertSame(422, $this->Post('/join', ['name' => 'Adi Again', 'email' => 'adi.admin@example.com', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD])->status);
    }

    public function testBansEndOnTheirOwnAndCanBeLifted(): void
    {
        $member = $this->Person('Mel Member', Roles::MEMBER);
        $this->SignInAs('Mel Member');
        $this->assertSame(200, $this->Get('/account')->status);

        // Banned while signed in: signed out on the next request.
        $this->SignInAsOwner();
        $this->Post("/admin/users/$member/ban", ['length' => 'day', 'reason' => '']);
        $this->assertStringContainsString('Banned', self::Text($this->Get('/admin/users')));
        $this->Post('/signout');
        $this->assertSame(422, $this->Post('/signin', ['email' => 'mel.member@example.com', 'password' => self::PASSWORD])->status);

        // The day passes.
        $this->Database()->Run('UPDATE users SET banned_until = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 60), $member]);
        $this->SignInAs('Mel Member');
        $this->assertSame('active', $this->Database()->Value('SELECT status FROM users WHERE id = ?', [$member]));

        // Lifted by hand; owners can't be banned, and admins can't ban admins.
        $this->SignInAsOwner();
        $this->Post("/admin/users/$member/ban", ['length' => 'forever']);
        $this->Post("/admin/users/$member/unban");
        $this->assertSame('active', $this->Database()->Value('SELECT status FROM users WHERE id = ?', [$member]));
        $admin = $this->Person('Adi Admin', Roles::ADMIN);
        $other = $this->Person('Ari Admin', Roles::ADMIN);
        $this->SignInAs('Adi Admin');
        $owner = (int)$this->Database()->Value('SELECT id FROM users WHERE role = ?', [Roles::OWNER]);
        $this->Post("/admin/users/$owner/ban", ['length' => 'forever']);
        $this->Post("/admin/users/$other/ban", ['length' => 'forever']);
        $this->assertSame(0, (int)$this->Database()->Value("SELECT COUNT(*) FROM users WHERE status = 'banned'"));
        $this->Post("/admin/users/$member/ban", ['length' => 'week']);
        $this->assertSame('banned', $this->Database()->Value('SELECT status FROM users WHERE id = ?', [$member]));
        $this->assertNotNull($admin);
    }

    public function testRolesMap(): void
    {
        $as = fn(string $role) => ['id' => 1, 'role' => $role, 'status' => 'active'];
        $this->assertFalse(Roles::Can($as(Roles::MEMBER), 'admin'));
        $this->assertTrue(Roles::Can($as(Roles::CONTRIBUTOR), 'articles.write'));
        $this->assertFalse(Roles::Can($as(Roles::CONTRIBUTOR), 'media.upload'));
        $this->assertTrue(Roles::Can($as(Roles::AUTHOR), 'media.upload'));
        $this->assertFalse(Roles::Can($as(Roles::AUTHOR), 'media.all'));
        $this->assertTrue(Roles::Can($as(Roles::EDITOR), 'pages'));
        $this->assertFalse(Roles::Can($as(Roles::EDITOR), 'plugins'));
        $this->assertTrue(Roles::Can($as(Roles::ADMIN), 'plugins'));
        $this->assertFalse(Roles::Can(['id' => 1, 'role' => Roles::OWNER, 'status' => 'banned'], 'admin'));
        $this->assertSame('site', Roles::ForRoute('/admin/something-new'), 'unlisted admin routes need the highest everyday power');
        $this->assertSame('categories', Roles::ForRoute('/admin/articles/categories/3'));
    }
}
