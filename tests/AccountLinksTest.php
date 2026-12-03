<?php

namespace Xepress\Tests;

use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Roles;

/**
 * Sign in, Join and the user menu on the site: `{account}`, `<account-menu>`, the Account block and the built-in
 * themes' header setting. Links only show to people they'd work for.
 */
final class AccountLinksTest extends TestCase
{
    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
        $this->Post('/signout');
    }

    private function As(string $name, string $role): void
    {
        $email = strtolower(str_replace(' ', '.', $name)) . '@example.com';
        (new UserRepository($this->Database()))->Create($name, $email, self::PASSWORD, $role);
        $this->Post('/signout');
        $this->assertSame(303, $this->Post('/signin', ['email' => $email, 'password' => self::PASSWORD])->status);
    }

    private function Owner(): void
    {
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
    }

    public function testVisitorsSeeSignInAndJoin(): void
    {
        $this->Owner();
        $id = $this->Write('Hello world');
        // A new visitor: a browser with no session.
        $this->session = new \Xepress\Security\ArraySession();
        $this->Boot();
        $slug = (string)$this->Database()->Value('SELECT slug FROM articles WHERE id = ?', [$id]);
        $html = $this->Get("/article/$slug")->body;
        $this->assertStringContainsString('class="xp-account-link xp-account-signin" href="/site/signin?next=%2Farticle%2F' . $slug . '"', $html, 'signing in comes back here');
        $this->assertStringContainsString('href="/site/join?next=', $html);
        $this->assertStringNotContainsString('xp-account-menu', $html);
        $this->assertStringNotContainsString('Edit this article', $html);
        $this->assertStringNotContainsString('/admin/articles/new', $html);

        // Joining closed: no Join.
        (new SettingsRepository($this->Database()))->Save(['registration' => 'closed']);
        $this->Boot();
        $html = $this->Get('/')->body;
        $this->assertStringContainsString('xp-account-signin', $html);
        $this->assertStringNotContainsString('xp-account-join', $html);
    }

    public function testAMemberGetsTheirMenuButNoAdminLinks(): void
    {
        $this->As('Mo Member', Roles::MEMBER);
        $html = $this->Get('/')->body;
        $this->assertStringContainsString('xp-account-menu', $html);
        $this->assertStringContainsString('Mo Member', $html);
        $this->assertStringContainsString('>MM<', $html, 'their initials without a picture');
        $this->assertStringContainsString('Your account', $html);
        $this->assertStringContainsString('name="_token" value="' . $this->session->Get('_csrf') . '"', $html);
        $this->assertStringNotContainsString('/site/admin"', $html, 'no dashboard for a member');
        $this->assertStringNotContainsString('/admin/articles/new', $html);
        $this->assertStringNotContainsString('xp-account-signin', $html);
    }

    public function testStaffGetTheLinksTheirRoleAllows(): void
    {
        $this->Owner();
        $id = $this->Write('Hello world');
        $slug = (string)$this->Database()->Value('SELECT slug FROM articles WHERE id = ?', [$id]);

        $this->As('Cara Contributor', Roles::CONTRIBUTOR);
        $html = $this->Get("/article/$slug")->body;
        $this->assertStringContainsString('href="/site/admin"', $html);
        $this->assertStringContainsString('/site/admin/articles/new', $html);
        $this->assertStringNotContainsString('Edit this article', $html, 'only people who may edit anyone\'s');

        $this->Owner();
        $html = $this->Get("/article/$slug")->body;
        $this->assertStringContainsString('Edit this article', $html);
        $this->assertStringContainsString('Owner', $html);
    }

    public function testSigningOutComesBackToThePage(): void
    {
        $this->As('Mo Member', Roles::MEMBER);
        $response = $this->Post('/signout', ['next' => '/about']);
        $this->assertSame('/site/about', $response->headers['Location']);
        $this->assertNull($this->Get('/account')->headers['Location'] === null ? 'still signed in' : null);
        // Never somewhere else, and not back into the admin.
        $this->As('Ann Other', Roles::MEMBER);
        $this->assertSame('/site/', $this->Post('/signout', ['next' => '//evil.example'])->headers['Location']);
        $this->As('Ann Third', Roles::MEMBER);
        $this->assertSame('/site/', $this->Post('/signout', ['next' => '/admin/settings'])->headers['Location']);
    }

    public function testThemesChooseHowAndTheAccountBlock(): void
    {
        $this->Owner();
        $settings = json_decode((string)$this->Database()->Value("SELECT value FROM settings WHERE name = 'theme.default.settings'") ?: '[]', true);
        $this->Post('/admin/appearance/default/customize', ['settings' => ['account' => 'links'] + $settings]);
        $html = $this->Get('/')->body;
        $this->assertStringContainsString('xp-account-links', $html);
        $this->assertStringNotContainsString('xp-account-menu', $html);

        $this->Post('/admin/appearance/default/customize', ['settings' => ['account' => 'off'] + $settings]);
        $this->Post('/admin/appearance/default/layout', ['layout' => json_encode(['sidebar' => [
            ['type' => 'account', 'title' => 'Members', 'style' => 'menu', 'join' => false, 'signin' => 'Log in', 'join_label' => 'Sign up'],
        ]])]);
        $html = $this->Get('/')->body;
        $this->assertStringContainsString('block-account', $html);
        $this->assertSame(1, substr_count($html, 'class="xp-account '), 'only the block: the header has none');

        $this->Post('/signout');
        $html = $this->Get('/')->body;
        $this->assertStringContainsString('>Log in</a>', $html);
        $this->assertStringNotContainsString('Sign up', $html, 'the block hides Join');
    }

    public function testEveryBuiltInThemeDrawsIt(): void
    {
        $this->Owner();
        foreach (['broadsheet', 'reference', 'default'] as $theme)
        {
            $this->Post("/admin/appearance/$theme/activate");
            $this->assertStringContainsString('xp-account-menu', $this->Get('/')->body, $theme);
        }
        $this->Post('/signout');
        foreach (['broadsheet', 'reference', 'default'] as $theme)
        {
            (new SettingsRepository($this->Database()))->Save(['theme' => $theme]);
            $this->Boot();
            $this->assertStringContainsString('xp-account-signin', $this->Get('/')->body, $theme);
        }
    }
}
