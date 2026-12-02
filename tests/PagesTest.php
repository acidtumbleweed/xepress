<?php

namespace Xepress\Tests;

use Xepress\Content\Menu;

/**
 * Pages (content and article feeds), the front page, and the site menu.
 */
final class PagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
    }

    /** Creates a page through the editor; returns its id. */
    private function Page(string $title, array $extra = []): int
    {
        $response = $this->Post('/admin/pages', $extra + ['title' => $title, 'kind' => 'content', 'body' => "<p>About $title.</p>", 'action' => 'publish', 'in_menu' => '1', 'front' => '0']);
        $this->assertSame(303, $response->status, $response->body);
        preg_match('#/admin/pages/(\d+)/edit#', $response->headers['Location'], $m);
        return (int)$m[1];
    }

    public function testPagesNeedSigningIn(): void
    {
        $this->Post('/admin/logout');
        foreach (['/admin/pages', '/admin/pages/new', '/admin/pages/menu'] as $route)
            $this->assertStringStartsWith('/site/signin', (string)($this->Get($route)->headers['Location'] ?? null), $route);
        $this->assertStringStartsWith('/site/signin', (string)($this->Post('/admin/pages', ['title' => 'x'])->headers['Location'] ?? null));
    }

    public function testContentPagesAndDrafts(): void
    {
        $this->Page('About me', ['body' => '<p>Hello <strong>there</strong>.</p><script>alert(1)</script>']);
        $about = $this->Get('/about-me');
        $this->assertSame(200, $about->status);
        $this->assertStringContainsString('Hello <strong>there</strong>', $about->body);
        $this->assertStringNotContainsString('alert(1)', $about->body, 'bodies are cleaned like articles');

        $this->Page('Secret', ['action' => 'draft']);
        $this->assertSame(404, $this->Get('/secret')->status, 'drafts aren\'t public');
        $this->assertStringContainsString('Secret', $this->Get('/admin/pages')->body);
    }

    public function testReservedAddressesStayXepresss(): void
    {
        $this->Page('Admin');
        $this->assertSame(200, $this->Get('/admin-page')->status);
        $this->assertStringStartsWith('/site/signin', (string)($this->Post('/admin/logout')->status === 303 ? $this->Get('/admin')->headers['Location'] : ''), 'the admin still answers /admin');
    }

    public function testFeedPages(): void
    {
        for ($i = 1; $i <= 5; $i++)
            $this->Write("Story $i");
        $this->Page('Writing', ['kind' => 'feed', 'body' => '<p>All my stories.</p>', 'per_page' => '2']);

        $first = $this->Get('/writing')->body;
        $this->assertStringContainsString('All my stories.', $first);
        $this->assertSame(2, substr_count($first, '<article class="card'), 'two per page');
        $this->assertStringContainsString('/site/writing?page=2', $first);
        $this->assertSame(200, $this->Get('/writing', ['page' => '3'])->status);
        $this->assertSame(404, $this->Get('/writing', ['page' => '9'])->status);
    }

    public function testAPageAsTheFrontPage(): void
    {
        $this->Write('An article');
        $id = $this->Page('Welcome', ['front' => '1', 'body' => '<p>Static front.</p>']);
        $home = $this->Get('/')->body;
        $this->assertStringContainsString('Static front.', $home);
        $this->assertStringNotContainsString('An article', $home);
        $this->assertSame('/site/', $this->Get('/welcome')->headers['Location'] ?? null, 'it lives at / only');

        // A draft can't be the front page; unpublishing it gives the front page back to the articles.
        $refused = $this->Post("/admin/pages/$id", ['title' => 'Welcome', 'kind' => 'content', 'body' => 'x', 'action' => 'draft', 'front' => '1']);
        $this->assertSame(422, $refused->status);
        $this->Post("/admin/pages/$id", ['title' => 'Welcome', 'kind' => 'content', 'body' => 'x', 'action' => 'unpublish', 'front' => '0']);
        $this->assertStringContainsString('An article', $this->Get('/')->body);
    }

    public function testTheMenu(): void
    {
        $about = $this->Page('About');
        $team = $this->Page('Team', ['in_menu' => '0']);
        $draft = $this->Page('Later', ['action' => 'draft']);

        $saved = $this->Post('/admin/pages/menu', ['menu' => json_encode([
            ['kind' => 'home', 'label' => 'Start'],
            ['kind' => 'page', 'page' => $about, 'children' => [
                ['kind' => 'page', 'page' => $team, 'label' => 'The team', 'children' => [['kind' => 'home']]],
            ]],
            ['kind' => 'page', 'page' => $draft],
            ['kind' => 'link', 'label' => 'Bad', 'url' => 'javascript:alert(1)'],
            ['kind' => 'link', 'label' => 'GitHub', 'url' => 'https://github.com/'],
            ['kind' => 'nonsense'],
        ])]);
        $this->assertSame(303, $saved->status);

        $html = $this->Get('/team')->body;
        $this->assertStringContainsString('>Start</a>', $html);
        $this->assertStringContainsString('>The team</a>', $html);
        $this->assertStringContainsString('class="block-submenu"', $html, 'sub-menus are drawn');
        $this->assertMatchesRegularExpression('#<li class="has-children is-active">\s*<a href="/site/about" class="active">About</a>#', $html, 'the parent of the current page is active');
        $this->assertStringContainsString('href="https://github.com/"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('>Later</a>', $html, 'drafts stay out of the menu');

        $items = (new Menu(new \Xepress\Repository\SettingsRepository($this->Database()), new \Xepress\Repository\PageRepository($this->Database())))->Items();
        $this->assertCount(4, $items);
        $this->assertSame([], $items[1]['children'][0]['children'], 'only one level of sub-menus');

        // Deleting a page takes it out of the menu.
        $this->Post("/admin/pages/$about/delete");
        $this->assertStringNotContainsString('>About</a>', $this->Get('/')->body);
    }

    public function testOldLayoutsGetTheMenuInOneClick(): void
    {
        $this->Page('About');
        // A layout saved before the menu existed: a hand-made Home link in the header.
        $this->Post('/admin/appearance/default/layout', ['layout' => json_encode(['menu' => [['type' => 'links', 'links' => 'Home | /', 'style' => 'inline']]])]);
        $this->assertStringNotContainsString('>About</a>', $this->Get('/')->body);
        $this->assertStringContainsString('doesn\'t show this menu yet', $this->Get('/admin/pages/menu')->body);

        $this->Post('/admin/pages/menu/place');
        $this->assertStringContainsString('>About</a>', $this->Get('/')->body);
        $this->assertStringNotContainsString('doesn\'t show this menu yet', $this->Get('/admin/pages/menu')->body);
    }

    public function testThemesWithoutAPageTemplateStillShowPages(): void
    {
        $this->Post('/admin/appearance/default/copy', ['name' => 'Older']);
        unlink("$this->storage/themes/older/components/page.html");
        $this->Post('/admin/appearance/older/build');
        $this->Post('/admin/appearance/older/activate');
        $this->Page('About', ['body' => '<p>Fallback body.</p>']);
        $page = $this->Get('/about');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Fallback body.', $page->body);
    }

    public function testTemplatesUsingUnknownSettingsDontBuild(): void
    {
        $this->Post('/admin/appearance/default/copy', ['name' => 'Typo']);
        $this->Post('/admin/appearance/typo/activate');
        $layout = (string)file_get_contents("$this->storage/themes/typo/components/layout.html");
        $this->Post('/admin/appearance/typo/editor', ['path' => 'components/layout.html', 'contents' => str_replace('<body', '<body data-x="{theme[colour_typo]}"', $layout)]);
        $this->assertStringContainsString('doesn\'t build', $this->session->TakeFlash()['text'] ?? '');
        $this->assertStringContainsString('no setting &quot;colour_typo&quot;', $this->Get('/admin/appearance/typo/editor')->body);
        $this->assertSame(200, $this->Get('/')->status, 'the site keeps its last good build');

        $this->Post('/admin/appearance/typo/editor', ['path' => 'components/layout.html', 'contents' => str_replace('<body', '<body data-x="{theme[colour_typo]?}"', $layout)]);
        $this->assertSame('success', $this->session->TakeFlash()['type'] ?? null, 'optional settings are fine');
    }
}
