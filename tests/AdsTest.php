<?php

namespace Xepress\Tests;

use Xepress\Http\Request;
use Xepress\Http\Response;

/** The bundled Ads plugin: spots, the owner's own ads with views and clicks, network code behind the code gate. */
final class AdsTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';

    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
        $this->Boot();
        $this->Post('/admin/plugins/ads/enable');
        $this->assertSame('success', $this->session->TakeFlash()['type'] ?? null);
        $this->Boot();
    }

    protected function tearDown(): void
    {
        \Xepress\Theme\Themes::Remove(dirname(__DIR__) . '/build/plugins/ads');
        parent::tearDown();
        // Themes were rebuilt with the plugin's components: rebuild them as they were.
        (new \Xepress\Theme\Themes(new \Xepress\Config(dirname(__DIR__), [], sys_get_temp_dir())))->BuildAll();
    }

    /** A person's visit (robots and previews aren't counted). */
    private function Visit(string $route, string $agent = self::BROWSER): Response
    {
        return $this->app->Handle(new Request('GET', $route, [], [], '/site', '/site', true, '203.0.113.5', [], 'example.com', ['user-agent' => $agent]));
    }

    private function Ads(): \PDO
    {
        return new \PDO("sqlite:$this->storage/plugin-data/ads.sqlite");
    }

    private function Counts(int $id): array
    {
        $row = $this->Ads()->query("SELECT COALESCE(SUM(views), 0) AS v, COALESCE(SUM(clicks), 0) AS c FROM ad_days WHERE ad_id = $id")->fetch(\PDO::FETCH_ASSOC);
        return [(int)$row['v'], (int)$row['c']];
    }

    public function testOwnAdsInASpotWithViewsAndClicks(): void
    {
        $this->assertStringContainsString('No ads yet', self::Text($this->Get('/admin/plugins/ads')));
        $this->Upload(['banner.png' => self::Png(600, 120)]);
        $image = (int)$this->Database()->Value("SELECT id FROM media WHERE original_name = 'banner.png'");
        $this->assertGreaterThan(0, $image);

        // Mistakes are named; then an image ad and a text ad in the sidebar.
        $bad = self::Text($this->Post('/admin/plugins/ads/edit', ['name' => '', 'kind' => 'image', 'slot' => 'Side Bar', 'url' => 'javascript:alert(1)', 'weight' => '1']));
        foreach (['Give the ad a name', 'lower-case letters', 'starting with https://', 'Choose a picture'] as $words)
            $this->assertStringContainsString($words, $bad);
        $this->assertSame(303, $this->Post('/admin/plugins/ads/edit', ['name' => 'Spring sale', 'kind' => 'image', 'slot' => 'sidebar', 'image_id' => (string)$image,
            'title' => 'Half price shoes', 'url' => 'https://shop.example/sale', 'weight' => '1', 'active' => '1'])->status);
        $this->assertSame(1, (int)$this->Database()->Value("SELECT COUNT(*) FROM admin_log WHERE action = 'plugin.change'"));

        // The spot in the theme's sidebar.
        $this->Post('/admin/appearance/default/layout', ['layout' => json_encode(['sidebar' => [['type' => 'p-ads-spot', 'slot' => 'sidebar']]])]);
        $this->Post('/signout');
        $home = $this->Visit('/')->body;
        $this->assertStringContainsString('<aside class="xp-ad xp-ad-image" data-ad="1">', $home);
        $this->assertStringContainsString('Advertisement', $home);
        $this->assertStringContainsString('href="/site/p/ads/go/1" rel="sponsored noopener"', $home);
        $this->assertStringContainsString('alt="Half price shoes"', $home);
        $this->Visit('/');
        $this->Visit('/', 'Googlebot/2.1 (+http://www.google.com/bot.html)');
        $this->assertSame([2, 0], $this->Counts(1), 'robots aren\'t counted');

        // A click is counted on the way to the ad's address (and only that address).
        $go = $this->Visit('/p/ads/go/1');
        $this->assertSame(302, $go->status);
        $this->assertSame('https://shop.example/sale', $go->headers['Location']);
        $this->assertSame([2, 1], $this->Counts(1));
        $this->assertSame(404, $this->Visit('/p/ads/go/99')->status);

        // Switched off, nothing shows; the admin lists it with its numbers.
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
        $list = self::Text($this->Get('/admin/plugins/ads'));
        $this->assertStringContainsString('Spring sale', $list);
        $this->assertStringContainsString('50%', $list, 'clicks per view');
        $this->Post('/admin/plugins/ads', ['id' => '1', 'do' => 'off']);
        $this->Post('/signout');
        $this->assertStringNotContainsString('xp-ad-image', $this->Visit('/')->body);
    }

    public function testAdsInsideArticlesAndHiddenFromMembers(): void
    {
        $this->Post('/admin/plugins/ads/edit', ['name' => 'Newsletter', 'kind' => 'text', 'slot' => 'in-articles', 'title' => 'Get the newsletter',
            'body' => 'Once a week. <b>No spam</b>.', 'url' => 'https://letters.example/', 'weight' => '1', 'active' => '1']);
        $this->Post('/admin/plugins/ads/settings', ['settings' => ['label' => 'Sponsored', 'article_slot' => 'in-articles', 'article_after' => '1', 'hide_signed_in' => '1']]);
        $this->Write('Long read', '<p>One.</p><p>Two.</p><p>Three.</p>');

        $this->assertStringNotContainsString('xp-ad', $this->Get('/article/long-read')->body, 'hidden from people signed in');
        $this->Post('/signout');
        $page = $this->Visit('/article/long-read')->body;
        $this->assertMatchesRegularExpression('#<p>One\.</p><aside class="xp-ad xp-ad-text" data-ad="1"><span class="xp-ad-label">Sponsored</span>.*</aside><p>Two\.</p>#s', $page);
        $this->assertStringContainsString('Once a week. &lt;b&gt;No spam&lt;/b&gt;.', $page, 'text ads are text');
        $this->assertStringContainsString('letters.example', $page);
    }

    public function testNetworkCodeGoesThroughTheCodeGate(): void
    {
        $code = '<ins class="network-ad" data-slot="42"></ins><script>(window.ads = window.ads || []).push({});</script>';
        $this->session->Set('_confirmed_until', time() - 1);
        $ad = ['name' => 'Network', 'kind' => 'code', 'slot' => 'footer', 'code' => $code, 'weight' => '1', 'active' => '1'];
        $refused = self::Text($this->Post('/admin/plugins/ads/edit', $ad));
        $this->assertStringContainsString('Confirm your password', $refused);
        $this->assertFalse($this->Ads()->query('SELECT COUNT(*) FROM ads')->fetchColumn() > 0);
        $this->assertStringContainsString('Your password', $refused, 'the form asks for it');
        $this->assertSame(303, $this->Post('/admin/plugins/ads/edit', $ad + ['password' => 'correct-horse-battery'])->status);
        $this->assertStringContainsString('code sha256', (string)$this->Database()->Value("SELECT detail FROM admin_log WHERE action = 'plugin.change'"));

        // The head script, the same way.
        $this->session->Set('_confirmed_until', time() - 1);
        $this->Post('/admin/plugins/ads', ['do' => 'head', 'head_code' => '<script src="https://ads.example/x.js" async></script>']);
        $this->assertStringNotContainsString('ads.example/x.js', $this->Visit('/')->body);
        $this->Post('/admin/plugins/ads', ['do' => 'head', 'head_code' => '<script src="https://ads.example/x.js" async></script>', 'password' => 'correct-horse-battery']);

        $this->Post('/admin/appearance/default/layout', ['layout' => json_encode(['footer' => [['type' => 'p-ads-spot', 'slot' => 'footer']]])]);
        $this->Post('/signout');
        $home = $this->Visit('/')->body;
        $this->assertStringContainsString('<div class="xp-ad-code">' . $code . '</div>', $home, 'network code as it is');
        $this->assertStringContainsString('<script src="https://ads.example/x.js" async></script>', $home);
        $this->assertSame([1, 0], $this->Counts(1));
    }
}
