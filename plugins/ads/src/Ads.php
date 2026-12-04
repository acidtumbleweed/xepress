<?php

namespace Xepress\Plugins\Ads;

use Xepress\Http\Response;
use Xepress\Plugin\Api;
use Xepress\Plugin\Plugin;

/**
 * Ads, bundled with xepress. Each ad belongs to a spot (a "slot", any name: sidebar, footer, in-articles...); an "Ad
 * spot" component draws one of that spot's ads, picked at random by weight among those switched on and within their
 * dates. An ad is a picture or a few words linking somewhere (views and clicks counted per day, clicks through
 * /p/ads/go/<id>), or an ad network's code, which goes through the same door as theme code ($api->CheckCode) and the
 * admin log. A network's script for every page's <head> is kept the same way. Robots and previews aren't counted.
 */
final class Ads implements Plugin
{
    public function Register(Api $api): void
    {
        $store = new AdStore($api->Database());

        $api->Settings([
            ['key' => 'label', 'label' => 'Label over each ad', 'type' => 'text', 'default' => 'Advertisement', 'help' => 'Leave empty to show none.'],
            ['key' => 'hide_signed_in', 'label' => 'Don\'t show ads to people who are signed in', 'type' => 'toggle'],
            ['key' => 'article_slot', 'label' => 'Spot to put inside every article', 'type' => 'text', 'default' => '',
                'help' => 'The name of a spot (like in-articles): one of its ads goes into each article, after the paragraph below. Empty = none.'],
            ['key' => 'article_after', 'label' => 'After paragraph', 'type' => 'number', 'default' => 3, 'min' => 1, 'max' => 50],
        ]);

        $slots = $store->Slots();
        $api->Component('spot', 'Ad spot', [
            ['key' => 'slot', 'label' => 'Spot', 'type' => 'text', 'default' => $slots[0] ?? 'sidebar',
                'help' => 'One of this spot\'s ads is shown, a different one each time when it has several.' . ($slots === [] ? '' : ' Spots so far: ' . implode(', ', $slots) . '.')],
        ], fn(array $values, Api $api) => ['html' => $api->Html(self::Draw($api, $store, (string)$values['slot']))],
            'An ad from one of your spots (Plugins → Ads).', '📣');

        // Inside every article, after a paragraph.
        $api->Filter('content', function (string $html, array $context) use ($api, $store) {
            $slot = trim((string)$api->Setting('article_slot'));
            if (($context['type'] ?? '') !== 'article' || $slot === '')
                return $html;
            $ad = self::Draw($api, $store, $slot);
            if ($ad === '')
                return $html;
            $after = max(1, (int)$api->Setting('article_after'));
            $parts = preg_split('#(</p>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (count($parts) < 2 * $after + 1)
                return $html . $ad;
            return implode('', array_slice($parts, 0, 2 * $after)) . $ad . implode('', array_slice($parts, 2 * $after));
        });

        // A network's script for every page's <head>.
        $api->Filter('head', function (string $head) use ($api) {
            $code = (string)$api->Get('head_code', '');
            return $code === '' || (bool)$api->Setting('hide_signed_in') && $api->User() !== null ? $head : $head . "\n" . $code;
        });

        // Clicks: counted, then on to the ad's address (only ever the address saved with the ad).
        $api->Route('GET', '/go/{id}', function ($request, array $p, Api $api) use ($store) {
            $ad = ctype_digit($p['id']) ? $store->Find((int)$p['id']) : null;
            if ($ad === null || !preg_match('#^https?://#i', $ad['url']))
                return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
            if (!$api->Robot())
                $store->Count((int)$ad['id'], 'clicks');
            return new Response('', 302, ['Location' => $ad['url'], 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
        });

        $admin = new AdminPages($store);
        $api->AdminPage('Ads', 'index', fn($request, Api $api) => $admin->Index($request, $api));
        $api->AdminPage('Ad', 'edit', fn($request, Api $api) => $admin->Edit($request, $api), 'edit');

        $api->SiteAsset('ads.css');
        $api->EditorAsset('ads.css');
    }

    /** One of a spot's ads as HTML ('' = nothing to show), counted as a view when a person sees it on the site. */
    public static function Draw(Api $api, AdStore $store, string $slot): string
    {
        if ((bool)$api->Setting('hide_signed_in') && $api->User() !== null)
            return '';
        $ad = $store->Pick(trim($slot), gmdate('Y-m-d'));
        if ($ad === null)
            return '';
        $inner = self::Inner($api, $ad);
        if ($inner === '')
            return '';
        if (!$api->Robot() && !$api->Previewing())
            $store->Count((int)$ad['id'], 'views');
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        $label = trim((string)$api->Setting('label'));
        return '<aside class="xp-ad xp-ad-' . $e($ad['kind']) . '" data-ad="' . (int)$ad['id'] . '">'
            . ($label === '' ? '' : '<span class="xp-ad-label">' . $e($label) . '</span>') . $inner . '</aside>';
    }

    /** The ad itself (its link through /p/ads/go/<id>, so the click is counted). */
    private static function Inner(Api $api, array $ad): string
    {
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        if ($ad['kind'] === 'code')
            return '<div class="xp-ad-code">' . $ad['code'] . '</div>';
        $href = $api->Url('/p/' . $api->Slug() . '/go/' . (int)$ad['id']);
        $open = '<a class="xp-ad-link" href="' . $e($href) . '" rel="sponsored noopener" target="_blank">';
        if ($ad['kind'] === 'image')
        {
            $image = $api->Media((int)$ad['image_id']);
            if ($image === null)
                return '';
            $alt = $ad['title'] !== '' ? $ad['title'] : ($image['alt'] !== '' ? $image['alt'] : $ad['name']);
            return $open . '<img src="' . $e($image['medium']) . '"' . ($image['srcset'] !== '' ? ' srcset="' . $e($image['srcset']) . '" sizes="(max-width: 800px) 100vw, 800px"' : '')
                . ($image['width'] ? ' width="' . $image['width'] . '" height="' . $image['height'] . '"' : '') . ' alt="' . $e($alt) . '" loading="lazy"></a>';
        }
        $host = (string)preg_replace('/^www\./', '', (string)parse_url($ad['url'], PHP_URL_HOST));
        return $open . '<strong class="xp-ad-title">' . $e($ad['title'] !== '' ? $ad['title'] : $ad['name']) . '</strong>'
            . ($ad['body'] !== '' ? '<span class="xp-ad-body">' . nl2br($e($ad['body'])) . '</span>' : '')
            . ($host !== '' ? '<span class="xp-ad-host">' . $e($host) . '</span>' : '') . '</a>';
    }
}
