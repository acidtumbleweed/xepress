<?php

namespace Xepress\Content;

/**
 * Plugin components inside an article or a page. The editor stores each one as a placeholder in the text:
 *
 *   <figure class="xp-embed" data-embed="world-clock/clock" data-config="{&quot;zone&quot;:&quot;Asia/Tokyo&quot;}">…</figure>
 *
 * and Render() swaps each placeholder for the component, drawn by the plugin (nothing when the plugin is off).
 */
final class Embeds
{
    private const PATTERN = '#<figure\b(?=[^>]*\bdata-embed="([a-z0-9-]+/[a-z0-9-]+)")[^>]*>.*?</figure>#s';

    /** @param callable(string $key, array $values): string $render */
    public static function Render(string $html, callable $render): string
    {
        if (!str_contains($html, 'data-embed="'))
            return $html;
        return (string)preg_replace_callback(self::PATTERN, function (array $m) use ($render) {
            $values = [];
            if (preg_match('#\bdata-config="([^"]*)"#', $m[0], $c))
            {
                $decoded = json_decode(html_entity_decode($c[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
                $values = is_array($decoded) ? $decoded : [];
            }
            return '<div class="xp-component" data-component="' . htmlspecialchars($m[1], ENT_QUOTES) . '">' . $render($m[1], $values) . '</div>';
        }, $html);
    }

    /** @return string[] the components an article or page uses ("slug/name") */
    public static function Keys(string $html): array
    {
        preg_match_all(self::PATTERN, $html, $m);
        return array_values(array_unique($m[1]));
    }
}
