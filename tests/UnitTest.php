<?php

namespace Xepress\Tests;

use Xepress\Content\Html;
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
        $this->assertSame('First paragraph here.', Html::Excerpt('<h1>Title</h1><p><img src="x"></p><p>First <b>paragraph</b> here.</p><table><tr><td>1</td></tr></table>'));
        $this->assertSame('one two…', Html::Excerpt('<p>one two three</p>', 9));
        $this->assertSame(4, Html::Words('<p>one two</p><ul><li>three</li><li>four</li></ul>'));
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

    public function testRouterParameters(): void
    {
        $router = (new \Xepress\Http\Router())->Get('/a/{id}', fn() => 1)->Get('/theme/{slug}/{v}/{path*}', fn() => 2);
        $this->assertSame(['id' => '5'], $router->Match('GET', '/a/5')[1]);
        $this->assertNull($router->Match('GET', '/a/5/6'), 'a parameter is one segment');
        $this->assertSame(['slug' => 'x', 'v' => '1', 'path' => 'fonts/a.woff2'], $router->Match('GET', '/theme/x/1/fonts/a.woff2')[1]);
    }
}
