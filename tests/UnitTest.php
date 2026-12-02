<?php

namespace Xepress\Tests;

use Xepress\Content\Markdown;
use Xepress\Content\Slug;
use Xepress\Database\Clock;
use Xepress\Http\Router;

final class UnitTest extends \PHPUnit\Framework\TestCase
{
    public function testSlugs(): void
    {
        $this->assertSame('hello-world', Slug::From('Héllo, World!'));
        $this->assertSame('article', Slug::From('!!!'));
        $this->assertSame('a-3', Slug::Unique('a', fn($s) => in_array($s, ['a', 'a-2'], true)));
    }

    public function testExcerptsUseTheFirstParagraph(): void
    {
        $markdown = new Markdown();
        $this->assertSame('First paragraph here.', $markdown->Excerpt("# Title\n\nFirst paragraph here.\n\n| a | b |\n|---|---|\n| 1 | 2 |"));
        $this->assertSame('one two…', $markdown->Excerpt('one two three', 9));
    }

    public function testClock(): void
    {
        $this->assertSame('2026-03-04 05:06:00', Clock::FromInput('2026-03-04T05:06'));
        $this->assertNull(Clock::FromInput('nope'));
        $this->assertSame('2026-03-04T05:06', Clock::ToInput('2026-03-04 05:06:00'));
        $this->assertSame('Mar 4, 2026', Clock::Human('2026-03-04 05:06:00'));
    }

    public function testRouter(): void
    {
        $router = (new Router())->Get('/article/{slug}', fn() => 'a')->Post('/admin/articles/{id}', fn() => 'b');
        $this->assertSame(['slug' => 'hello'], $router->Match('GET', '/article/hello')[1]);
        $this->assertNull($router->Match('GET', '/article/a/b'));
        $this->assertNull($router->Match('GET', '/admin/articles/1'));
        $this->assertTrue($router->Exists('/admin/articles/1'));
    }
}
