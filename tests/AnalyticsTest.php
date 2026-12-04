<?php

namespace Xepress\Tests;

use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\UserRepository;
use Xepress\Security\Roles;

/** Counting visits without cookies or addresses kept, and Admin → Analytics. */
final class AnalyticsTest extends TestCase
{
    private const FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
    private const SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
        $this->Boot();
    }

    /** A browser's visit: an address and headers. */
    private function Visit(string $route, string $ip = '203.0.113.5', array $headers = ['user-agent' => self::FIREFOX]): Response
    {
        return $this->app->Handle(new Request('GET', $route, [], [], '/site', '/site', true, $ip, [], 'example.com', $headers));
    }

    private function Beacon(string $url, array $headers = ['user-agent' => self::FIREFOX, 'referer' => 'https://example.com/site/article/hello']): Response
    {
        return $this->app->Handle(new Request('POST', '/analytics/click', [], ['url' => $url], '/site', '/site', true, '203.0.113.5', [], 'example.com', $headers));
    }

    private function Number(string $sql): int
    {
        return (int)$this->Database()->Value($sql);
    }

    public function testViewsAreCountedWithoutKeepingAnyone(): void
    {
        $article = $this->Write('Hello');
        $this->Post('/signout');

        // Two visits from one browser, one from another, one signed in later; robots, previews and "don't track" aren't.
        $this->Visit('/article/hello', '203.0.113.5', ['user-agent' => self::FIREFOX, 'referer' => 'https://www.news.example/story?id=7']);
        $this->Visit('/article/hello');
        $this->Visit('/', '198.51.100.9', ['user-agent' => self::SAFARI]);
        $this->Visit('/article/hello', '198.51.100.20', ['user-agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']);
        $this->Visit('/article/hello', '198.51.100.21', ['user-agent' => self::FIREFOX, 'dnt' => '1']);
        $this->Visit('/article/hello', '198.51.100.22', ['user-agent' => self::FIREFOX, 'sec-purpose' => 'prefetch']);
        $this->Visit('/article/hello', '198.51.100.23', []);
        $this->Visit('/nowhere');                 // not found: not counted
        $this->Visit('/signin');                  // not content
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $this->Visit('/article/hello', '192.0.2.1');
        $this->Visit('/admin', '192.0.2.1');     // the admin isn't counted

        $this->assertSame(3, $this->Number('SELECT public_views FROM analytics_days'));
        $this->assertSame(1, $this->Number('SELECT member_views FROM analytics_days'));
        $this->assertSame(3, $this->Number('SELECT visitors FROM analytics_days'));
        $this->assertSame(2, $this->Number("SELECT public_views FROM analytics_views WHERE kind = 'article' AND target_id = $article"));
        $this->assertSame(1, $this->Number("SELECT member_views FROM analytics_views WHERE kind = 'article'"));
        $this->assertSame('news.example', $this->Database()->Value('SELECT host FROM analytics_referrers'));

        // Nothing that could name a visitor is stored: no address anywhere, only today's scrambled codes.
        $stored = json_encode($this->Database()->All('SELECT * FROM analytics_visitors')) . json_encode($this->Database()->All('SELECT * FROM analytics_views'));
        foreach (['203.0.113.5', '198.51.100.9', 'Firefox', 'Safari'] as $secret)
            $this->assertStringNotContainsString($secret, $stored);
        $this->assertSame(3, $this->Number('SELECT COUNT(*) FROM analytics_visitors'));
        $this->assertFileExists("$this->storage/analytics-salt.json");

        // A new day: a new secret, and yesterday's codes go.
        $salt = json_decode((string)file_get_contents("$this->storage/analytics-salt.json"), true);
        $this->Database()->Run("UPDATE analytics_visitors SET day = '2000-01-01'");
        file_put_contents("$this->storage/analytics-salt.json", json_encode(['day' => '2000-01-01', 'salt' => $salt['salt']]));
        $this->Visit('/article/hello');
        $this->assertSame(1, $this->Number('SELECT COUNT(*) FROM analytics_visitors'));
        $this->assertNotSame($salt['salt'], json_decode((string)file_get_contents("$this->storage/analytics-salt.json"), true)['salt']);
    }

    public function testClicksOnLinksToOtherSites(): void
    {
        $this->assertSame(204, $this->Beacon('https://shop.example/watch?id=3#reviews')->status);
        $this->Beacon('https://shop.example/watch?id=3');
        $this->Beacon('https://example.com/site/article/hello');                         // this site
        $this->Beacon('javascript:alert(1)');
        $this->Beacon('https://elsewhere.example/', ['user-agent' => self::FIREFOX]);   // not from this site's pages
        $this->Beacon('https://elsewhere.example/', ['user-agent' => self::FIREFOX, 'referer' => 'https://evil.example/']);
        $this->assertSame([['url' => 'https://shop.example/watch?id=3', 'host' => 'shop.example', 'clicks' => 2]],
            $this->Database()->All('SELECT url, host, clicks FROM analytics_clicks'));
        $this->assertStringContainsString('analytics.js', $this->Visit('/')->body, 'site pages carry the beacon');
    }

    public function testTheAnalyticsPage(): void
    {
        $this->Write('Hello');
        $this->Post('/admin/pages', ['title' => 'About us', 'body' => 'We are.', 'action' => 'publish', 'status' => 'draft']);
        $this->Post('/signout');
        $this->Visit('/article/hello');
        $this->Visit('/about-us', '198.51.100.9', ['user-agent' => self::SAFARI, 'referer' => 'https://search.example/?q=x']);
        $this->Beacon('https://shop.example/');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);

        $page = self::Text($this->Get('/admin/analytics', ['days' => '7']));
        foreach (['Most viewed articles', 'Hello', 'About us', 'search.example', 'shop.example', 'Views by day'] as $words)
            $this->assertStringContainsString($words, $page);
        $this->assertStringContainsString('<svg class="xp-chart"', $this->Get('/admin/analytics')->body);
        $this->assertStringContainsString('1 view in 30 days', self::Text($this->Get('/admin')), 'the articles list shows each one\'s views');

        // Editors see it; authors don't.
        $users = new UserRepository($this->Database());
        $users->Create('Eda Editor', 'eda@example.com', 'a-long-enough-password', Roles::EDITOR);
        $users->Create('Ari Author', 'ari@example.com', 'a-long-enough-password', Roles::AUTHOR);
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'eda@example.com', 'password' => 'a-long-enough-password']);
        $this->assertSame(200, $this->Get('/admin/analytics')->status);
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'ari@example.com', 'password' => 'a-long-enough-password']);
        $this->assertSame(403, $this->Get('/admin/analytics')->status);

        // Off: nothing counted, no beacon; clearing forgets everything. Both logged.
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $this->Post('/admin/analytics', ['do' => 'off']);
        $this->Post('/signout');
        $before = $this->Number('SELECT SUM(public_views) FROM analytics_days');
        $this->Visit('/article/hello');
        $this->assertSame($before, $this->Number('SELECT SUM(public_views) FROM analytics_days'));
        $this->assertStringNotContainsString('analytics.js', $this->Visit('/')->body);
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $this->Post('/admin/analytics', ['do' => 'clear']);
        $this->assertSame(0, $this->Number('SELECT COUNT(*) FROM analytics_views'));
        $this->assertSame(2, $this->Number("SELECT COUNT(*) FROM admin_log WHERE action LIKE 'analytics.%'"));
    }
}
