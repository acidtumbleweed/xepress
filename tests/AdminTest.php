<?php

namespace Xepress\Tests;

use Xepress\Database\Clock;

final class AdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
    }

    private function SignOut(): void
    {
        $this->Post('/admin/logout');
        $this->assertNull($this->session->Get('_user'));
    }

    public function testAdminRequiresSigningIn(): void
    {
        $this->SignOut();
        foreach (['/admin', '/admin/articles/new', '/admin/settings', '/admin/articles/1/edit'] as $route)
            $this->assertSame('/site/admin/login', $this->Get($route)->headers['Location'] ?? null, $route);
        $this->assertSame('/site/admin/login', $this->Post('/admin/articles', ['title' => 'x'])->headers['Location']);
    }

    public function testSignIn(): void
    {
        $this->SignOut();
        $wrong = $this->Post('/admin/login', ['email' => 'owner@example.com', 'password' => 'not-the-password']);
        $this->assertSame(422, $wrong->status);
        $this->assertStringContainsString('don\'t match', self::Text($wrong));

        $regenerated = $this->session->regenerated;
        $right = $this->Post('/admin/login', ['email' => 'OWNER@example.com', 'password' => 'correct-horse-battery']);
        $this->assertSame('/site/admin', $right->headers['Location']);
        $this->assertGreaterThan($regenerated, $this->session->regenerated, 'session id is regenerated on sign-in');
    }

    public function testPostsWithoutCsrfTokenAreRejected(): void
    {
        $this->assertSame(419, $this->Post('/admin/articles', ['title' => 'x', 'body' => 'y', 'action' => 'publish'], false)->status);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM articles'));
    }

    public function testDraftsAreNotPublic(): void
    {
        $id = $this->Write('Secret draft', 'Not yet.', 'draft');
        $this->assertStringContainsString('Draft saved.', $this->Get("/admin/articles/$id/edit")->body);
        $this->assertStringNotContainsString('Secret draft', $this->Get('/')->body);
        $this->assertSame(404, $this->Get('/article/secret-draft')->status);
    }

    public function testPublishEditUnpublish(): void
    {
        $id = $this->Write('Hello World', "# Hi\n\nSome **bold** text.");
        $article = $this->Get('/article/hello-world');
        $this->assertSame(200, $article->status);
        $this->assertStringContainsString('<strong>bold</strong>', $article->body);

        $this->Post("/admin/articles/$id", ['title' => 'Hello Again', 'slug' => 'hello-world', 'body' => 'Changed.', 'action' => 'save', 'status' => 'published']);
        $this->assertStringContainsString('Hello Again', $this->Get('/article/hello-world')->body);

        $this->Post("/admin/articles/$id", ['title' => 'Hello Again', 'slug' => 'hello-world', 'body' => 'Changed.', 'action' => 'unpublish', 'status' => 'published']);
        $this->assertSame(404, $this->Get('/article/hello-world')->status);
    }

    public function testScheduledArticlesAppearOnlyOnceTheirDateArrives(): void
    {
        $this->Write('From the future', 'Soon.', 'publish', ['published_at' => '2999-01-01T09:00']);
        $this->assertSame(404, $this->Get('/article/from-the-future')->status);
        $this->assertStringContainsString('Scheduled', $this->Get('/admin')->body);

        $this->Write('From the past', 'Old.', 'publish', ['published_at' => '2001-01-01T09:00']);
        $this->assertSame(200, $this->Get('/article/from-the-past')->status);
    }

    public function testSlugsAreUnique(): void
    {
        $this->Write('Same Title');
        $second = $this->Write('Same Title');
        $this->assertSame('same-title-2', $this->Database()->Value('SELECT slug FROM articles WHERE id = ?', [$second]));
        $this->assertSame(200, $this->Get('/article/same-title-2')->status);
    }

    public function testValidation(): void
    {
        $response = $this->Post('/admin/articles', ['title' => '', 'body' => 'x', 'action' => 'publish', 'published_at' => 'yesterday']);
        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('Give the article a title.', self::Text($response));
        $this->assertStringContainsString('isn\'t a valid date', self::Text($response));
        $this->assertStringContainsString('value="yesterday"', $response->body, 'the form keeps what was typed');
    }

    public function testDelete(): void
    {
        $id = $this->Write('Short lived');
        $this->assertSame('/site/admin', $this->Post("/admin/articles/$id/delete")->headers['Location']);
        $this->assertStringContainsString('Deleted “Short lived”.', $this->Get('/admin')->body);   // shown once, on the next page
        $this->assertSame(404, $this->Get('/article/short-lived')->status);
    }

    public function testPreview(): void
    {
        $response = $this->Post('/admin/preview', ['body' => "**hi** <script>x</script>"]);
        $this->assertStringContainsString('<strong>hi</strong> &lt;script&gt;x&lt;/script&gt;', $response->body);
    }

    public function testSettingsAndPasswordChange(): void
    {
        $this->Post('/admin/settings', ['title' => 'Renamed', 'tagline' => 'New line', 'per_page' => '2']);
        $this->assertStringContainsString('Renamed', $this->Get('/')->body);

        $wrong = $this->Post('/admin/settings', ['title' => 'Renamed', 'tagline' => '', 'per_page' => '2', 'current_password' => 'nope', 'new_password' => 'a-new-password', 'new_password_confirm' => 'a-new-password']);
        $this->assertStringContainsString('current password isn\'t right', self::Text($wrong));

        $this->Post('/admin/settings', ['title' => 'Renamed', 'tagline' => '', 'per_page' => '2', 'current_password' => 'correct-horse-battery', 'new_password' => 'a-new-password', 'new_password_confirm' => 'a-new-password']);
        $this->SignOut();
        $this->assertSame('/site/admin', $this->Post('/admin/login', ['email' => 'owner@example.com', 'password' => 'a-new-password'])->headers['Location']);
    }
}
