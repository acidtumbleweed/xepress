<?php

namespace Xepress\Tests;

use Xepress\Repository\UserRepository;

/**
 * Previews: the editor's unsaved form drawn by the site's theme (components included), and saved drafts, for the
 * people who may see them, never saved, counted or indexed.
 */
final class PreviewTest extends TestCase
{
    private const CLOCK = '<figure class="xp-embed" data-embed="world-clock/clock" data-config="{&quot;zone&quot;:&quot;Asia/Tokyo&quot;}"></figure>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new \Xepress\Theme\Themes(new \Xepress\Config(dirname(__DIR__), [], sys_get_temp_dir())))->BuildAll();
    }

    private function Rows(string $table): int
    {
        return (int)$this->Database()->Value("SELECT COUNT(*) FROM $table");
    }

    public function testPreviewingAnArticleBeforeSaving(): void
    {
        $this->Post('/admin/plugins/world-clock/enable');
        $this->Boot();

        // A new article, never saved: drawn by the theme, with the component drawn as on the site.
        $response = $this->Post('/admin/articles/preview', ['title' => 'Hello Tokyo', 'body' => '<p>Before the clock.</p>' . self::CLOCK . '<script>alert(1)</script>']);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('<h1', $response->body);
        $this->assertStringContainsString('Hello Tokyo', $response->body);
        $this->assertStringContainsString('Before the clock.', $response->body);
        $this->assertStringContainsString('data-zone="Asia/Tokyo"', $response->body, 'the component is drawn');
        $this->assertStringNotContainsString('alert(1)', $response->body, 'cleaned like a saved article');
        $this->assertStringContainsString('class="xp-preview-bar"', $response->body);
        $this->assertStringContainsString('not saved yet', $response->body);
        $this->assertSame('noindex, nofollow', $response->headers['X-Robots-Tag'] ?? null);
        $this->assertSame(0, $this->Rows('articles'));

        // An article's unsaved changes: the saved one stays as it was.
        $id = $this->Write('Saved title', '<p>Saved text.</p>' . self::CLOCK, 'draft');
        $response = $this->Post("/admin/articles/$id/preview", ['title' => 'Changed title', 'body' => '<p>Changed text.</p>']);
        $this->assertStringContainsString('Changed text.', $response->body);
        $this->assertSame('Saved title', $this->Database()->Value('SELECT title FROM articles WHERE id = ?', [$id]));

        // The saved draft, on the site's theme (it isn't at its address yet).
        $this->assertSame(404, $this->Get('/article/saved-title')->status);
        $draft = $this->Get("/admin/articles/$id/preview");
        $this->assertSame(200, $draft->status);
        $this->assertStringContainsString('Saved text.', $draft->body);
        $this->assertStringContainsString('This is a draft', $draft->body);
        $this->assertStringContainsString('data-zone="Asia/Tokyo"', $draft->body, 'its components are drawn');
        $this->assertStringContainsString("/admin/articles/$id/edit", $draft->body, 'Back to editing');
        $this->assertSame(0, $this->Rows('analytics_views'), 'previews are never counted');

        // The editor offers both; the lists offer drafts' previews.
        $editor = $this->Get("/admin/articles/$id/edit")->body;
        $this->assertStringContainsString("data-editor-preview=\"/site/admin/articles/$id/preview\"", $editor);
        $this->assertStringContainsString('View as saved', $editor);
        $this->assertStringContainsString("/site/admin/articles/$id/preview", $this->Get('/admin')->body);
        $this->Post('/admin/plugins/world-clock/disable');
    }

    public function testOnlyThoseWhoMaySeeItPreview(): void
    {
        $id = $this->Write('Owner draft', '<p>Secret plans.</p>', 'draft');
        $users = new UserRepository($this->Database());
        $users->Create('Ann Author', 'ann@example.com', 'a-good-long-password', 'author');
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'ann@example.com', 'password' => 'a-good-long-password']);
        $this->assertStringNotContainsString('Secret plans.', $this->Get("/admin/articles/$id/preview")->body, 'authors see their own only');
        $this->assertSame(200, $this->Post('/admin/articles/preview', ['title' => 'Mine', 'body' => '<p>My words.</p>'])->status);

        $this->Post('/signout');
        $this->assertSame(303, $this->Get("/admin/articles/$id/preview")->status);
        $this->assertNotSame(200, $this->Post('/admin/articles/preview', ['title' => 'x', 'body' => '<p>Signed out.</p>'])->status);
    }

    public function testPreviewingAPage(): void
    {
        $response = $this->Post('/admin/pages/preview', ['title' => 'About us', 'body' => '<p>We make things.</p>', 'kind' => 'content']);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('We make things.', $response->body);
        $this->assertStringContainsString('xp-preview-bar', $response->body);
        $this->assertSame(0, $this->Rows('pages'));

        $this->Post('/admin/pages', ['title' => 'Draft page', 'body' => '<p>Not out yet.</p>', 'kind' => 'content', 'action' => 'draft']);
        $id = (int)$this->Database()->Value("SELECT id FROM pages WHERE title = 'Draft page'");
        $this->assertSame(404, $this->Get('/draft-page')->status);
        $this->assertStringContainsString('Not out yet.', $this->Get("/admin/pages/$id/preview")->body);
        $this->assertStringContainsString("/site/admin/pages/$id/preview", $this->Get('/admin/pages')->body);
    }
}
