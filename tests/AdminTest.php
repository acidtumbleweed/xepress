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
            $this->assertStringStartsWith('/site/signin', (string)($this->Get($route)->headers['Location'] ?? null), $route);
        $this->assertStringStartsWith('/site/signin', (string)($this->Post('/admin/articles', ['title' => 'x'])->headers['Location']));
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
        $id = $this->Write('Hello World', '<h2>Hi</h2><p style="text-align: center">Some <strong>bold</strong> text.</p>');
        $article = $this->Get('/article/hello-world');
        $this->assertSame(200, $article->status);
        $this->assertStringContainsString('<p style="text-align: center">Some <strong>bold</strong> text.</p>', $article->body);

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

    public function testRichContentIsSanitized(): void
    {
        $this->Write('Rich', '<p style="color: red; position: fixed">Hi <a href="javascript:alert(1)">x</a></p><script>alert(2)</script><img src="/a.png" onerror="alert(3)"><iframe src="https://www.youtube.com/embed/abc"></iframe><iframe src="https://evil.example/"></iframe>');
        $body = $this->Database()->Value('SELECT body_html FROM articles');
        $this->assertStringContainsString('<p style="color: red">', $body);
        $this->assertStringNotContainsString('position', $body);
        $this->assertStringNotContainsString('javascript:', $body);
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onerror', $body);
        $this->assertStringContainsString('<iframe src="https://www.youtube.com/embed/abc"', $body);
        $this->assertStringNotContainsString('evil.example', $body);
    }

    public function testUploadAndManageMedia(): void
    {
        $response = $this->Upload(['Holiday Photo.png' => self::Png(40, 30), 'notes.txt' => "hello\n"]);
        $this->assertSame('/site/admin/media', $response->headers['Location']);

        $rows = $this->Database()->All('SELECT * FROM media ORDER BY id');
        $this->assertCount(2, $rows);
        $this->assertSame('image/png', $rows[0]['mime']);
        $this->assertSame(40, (int)$rows[0]['width']);
        $this->assertMatchesRegularExpression('#^\d{4}/\d{2}/holiday-photo-[0-9a-f]{6}\.png$#', $rows[0]['path']);
        $this->assertFileExists("$this->storage/uploads/{$rows[0]['path']}");
        $this->assertSame('text/plain', $rows[1]['mime']);

        $page = $this->Get('/admin/media');
        $this->assertStringContainsString('Uploaded 2 files.', self::Text($page));
        $this->assertStringContainsString('/site/uploads/' . $rows[0]['path'], $page->body);

        $this->Post('/admin/media/' . $rows[0]['id'], ['alt' => 'A beach']);
        $this->assertSame('A beach', $this->Database()->Value('SELECT alt FROM media WHERE id = ?', [$rows[0]['id']]));

        // Deleting puts it in the recycle bin (the file stays until it's purged).
        $this->Post('/admin/media/' . $rows[0]['id'] . '/delete');
        $this->assertFileExists("$this->storage/uploads/{$rows[0]['path']}");
        $this->assertSame(1, (int)$this->Database()->Value('SELECT COUNT(*) FROM media WHERE deleted_at IS NULL'));
        $this->Post('/admin/media/purge', ['ids' => (string)$rows[0]['id']]);
        $this->assertFileDoesNotExist("$this->storage/uploads/{$rows[0]['path']}");
        $this->assertSame(1, (int)$this->Database()->Value('SELECT COUNT(*) FROM media'));
    }

    public function testDangerousFilesAreRefused(): void
    {
        // A PHP script disguised as an image, and an SVG (which can carry scripts).
        $response = $this->Upload(['shell.php.png' => '<?php system($_GET["c"]); ?>', 'logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'], ['format' => 'json']);
        $this->assertSame(422, $response->status);
        $json = json_decode($response->body, true);
        $this->assertFalse($json['ok']);
        $this->assertStringContainsString('can\'t be uploaded', $json['error']);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM media'));
        $this->assertSame([], glob("$this->storage/uploads/*/*/*") ?: []);
    }

    public function testEditorUploadsAndLibraryUseJson(): void
    {
        $json = json_decode($this->Upload(['pic.png' => self::Png()], ['format' => 'json'])->body, true);
        $this->assertTrue($json['ok']);
        $this->assertTrue($json['files'][0]['isImage']);
        $this->assertStringStartsWith('/site/uploads/', $json['files'][0]['url']);

        $this->Upload(['doc.txt' => 'text']);
        $all = json_decode($this->Get('/admin/media', ['format' => 'json'])->body, true)['files'];
        $images = json_decode($this->Get('/admin/media', ['format' => 'json', 'type' => 'images'])->body, true)['files'];
        $this->assertCount(2, $all);
        $this->assertCount(1, $images);
    }

    public function testCoverImage(): void
    {
        $this->Upload(['cover.png' => self::Png(800, 400)]);
        $mediaId = (int)$this->Database()->Value('SELECT id FROM media');
        $this->Write('With a cover', '<p>Text</p>', 'publish', ['cover_id' => (string)$mediaId]);

        $home = $this->Get('/');
        $this->assertStringContainsString('class="card has-cover"', $home->body);
        $this->assertMatchesRegularExpression('#<img src="/site/uploads/\d{4}/\d{2}/cover-[0-9a-f]{6}-thumb\.webp" srcset="[^"]*cover-[0-9a-f]{6}\.png 800w"[^>]* alt="cover"#', $home->body);
        $this->assertStringContainsString('class="article-cover"', $this->Get('/article/with-a-cover')->body);

        $bad = $this->Post('/admin/articles', ['title' => 'Bad cover', 'body' => 'x', 'action' => 'publish', 'cover_id' => '999']);
        $this->assertSame(422, $bad->status);
        $this->assertStringContainsString('cover image no longer exists', self::Text($bad));
    }

    public function testSettingsAndPasswordChange(): void
    {
        $this->Post('/admin/settings', ['title' => 'Renamed', 'tagline' => 'New line', 'per_page' => '2', 'registration' => 'open']);
        $this->assertStringContainsString('Renamed', $this->Get('/')->body);

        $wrong = $this->Post('/account/password', ['current_password' => 'nope', 'new_password' => 'a-new-password', 'new_password_confirm' => 'a-new-password']);
        $this->assertStringContainsString('current password isn\'t right', self::Text($wrong));

        $this->Post('/account/password', ['current_password' => 'correct-horse-battery', 'new_password' => 'a-new-password', 'new_password_confirm' => 'a-new-password']);
        $this->SignOut();
        $this->assertSame('/site/admin', $this->Post('/admin/login', ['email' => 'owner@example.com', 'password' => 'a-new-password'])->headers['Location']);
    }
}
