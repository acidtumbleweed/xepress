<?php

namespace Xepress\Tests;

final class SiteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
    }

    public function testEmptySite(): void
    {
        $home = $this->Get('/');
        $this->assertSame(200, $home->status);
        $this->assertStringContainsString('Nothing published yet.', self::Text($home));
        $this->assertMatchesRegularExpression('/<!-- rendered by phpxe in [\d.]+ ms -->/', $home->body);
    }

    public function testPagination(): void
    {
        $this->Post('/admin/settings', ['title' => 'Test Site', 'tagline' => '', 'per_page' => '2']);
        foreach (['One', 'Two', 'Three'] as $n => $title)
            $this->Write($title, 'x', 'publish', ['published_at' => "2026-01-0" . ($n + 1) . 'T10:00']);

        $first = self::Text($this->Get('/'));
        $this->assertStringContainsString('Three', $first);
        $this->assertStringContainsString('Two', $first);
        $this->assertStringNotContainsString('One', $first);
        $this->assertStringContainsString('Page 1 of 2', $first);

        $second = self::Text($this->Get('/', ['page' => '2']));
        $this->assertStringContainsString('One', $second);
        $this->assertSame(404, $this->Get('/', ['page' => '3'])->status);
    }

    public function testArticleNeighboursAndMeta(): void
    {
        $this->Write('Older one', 'x', 'publish', ['published_at' => '2026-01-01T10:00']);
        $this->Write('Newer one', str_repeat('word ', 450), 'publish', ['published_at' => '2026-02-01T10:00']);
        $page = self::Text($this->Get('/article/newer-one'));
        $this->assertStringContainsString('3 min read', $page);
        $this->assertStringContainsString('Feb 1, 2026', $page);
        $this->assertStringContainsString('Older one', $page);
    }

    public function testUserContentIsEscaped(): void
    {
        $this->Write('<img src=x onerror=alert(1)> & co', 'Hi <script>alert(2)</script><a href="javascript:alert(3)">x</a>');
        $home = $this->Get('/');
        $this->assertStringNotContainsString('<img src=x', $home->body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; &amp; co', $home->body);

        $article = $this->Get('/article/img-src-x-onerror-alert-1-co');
        $this->assertStringNotContainsString('<script>alert(2)', $article->body);
        $this->assertStringNotContainsString('javascript:alert(3)', $article->body);
    }

    public function testNotFound(): void
    {
        $response = $this->Get('/no/such/page');
        $this->assertSame(404, $response->status);
        $this->assertStringContainsString('This page doesn\'t exist.', self::Text($response));
    }

    public function testSecurityHeaders(): void
    {
        $this->assertSame('nosniff', $this->Get('/')->headers['X-Content-Type-Options']);
        $this->assertSame('DENY', $this->Get('/admin')->headers['X-Frame-Options']);
    }
}
