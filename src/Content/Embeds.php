<?php

namespace Xepress\Content;

/**
 * Plugin components inside an article or a page. The editor stores each one as an empty placeholder in the text:
 *
 *   <figure class="xp-embed xp-place-left xp-width-33" data-embed="world-clock/clock" data-config="{&quot;zone&quot;:&quot;Asia/Tokyo&quot;}"></figure>
 *
 * and Render() swaps each placeholder for the component, drawn by the plugin (nothing when the plugin is off), in a
 * box that keeps its placement and width:
 *
 *   placement (xp-place-*): block (its own line, the default), center (its own line, centred), left / right (text
 *   wraps around it), inline (side by side with the components next to it)
 *   width (xp-width-*): auto (the default), 25, 33, 50, 66, 100 (% of the text column)
 *
 * The editor draws the component itself inside the placeholder while you write; Strip() empties placeholders again
 * before the text is saved (and keeps only their own classes), so only the placeholder is kept.
 */
final class Embeds
{
    public const PLACES = ['block' => 'Own line', 'center' => 'Own line, centred', 'left' => 'Left, text around it', 'right' => 'Right, text around it', 'inline' => 'Side by side'];
    public const WIDTHS = ['auto' => 'Its own width', '25' => '¼', '33' => '⅓', '50' => '½', '66' => '⅔', '100' => 'Full width'];

    /** CSS for placed components, shared by the site and the editor (public/assets/components.css). */
    public const STYLESHEET = '/assets/components.css';

    /** @param callable(string $key, array $values): string $render */
    public static function Render(string $html, callable $render): string
    {
        if (!str_contains($html, 'data-embed="'))
            return $html;
        return self::Replace($html, function (string $key, array $values, array $classes) use ($render): string {
            return '<div class="' . implode(' ', array_merge(['xp-component'], $classes)) . '" data-component="' . htmlspecialchars($key, ENT_QUOTES) . '">'
                . $render($key, $values) . '</div>';
        });
    }

    /** The same text with every placeholder emptied (what the editor drew inside is never kept). */
    public static function Strip(string $html): string
    {
        if (!str_contains($html, 'data-embed="'))
            return $html;
        return self::Replace($html, function (string $key, array $values, array $classes): string {
            $config = $values === [] ? '' : ' data-config="' . htmlspecialchars(json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES) . '"';
            return '<figure class="xp-embed ' . implode(' ', $classes) . '" data-embed="' . htmlspecialchars($key, ENT_QUOTES) . '"' . $config . '></figure>';
        });
    }

    /** @return string[] the components an article or page uses ("slug/name") */
    public static function Keys(string $html): array
    {
        $keys = [];
        self::Replace($html, function (string $key) use (&$keys): string { $keys[] = $key; return ''; });
        return array_values(array_unique($keys));
    }

    /** The layout classes a placeholder asks for, checked: always a xp-place-* and a xp-width-*. */
    public static function LayoutClasses(string $class): array
    {
        $place = preg_match('/\bxp-place-([a-z]+)\b/', $class, $m) && isset(self::PLACES[$m[1]]) ? $m[1] : 'block';
        $width = preg_match('/\bxp-width-([a-z0-9]+)\b/', $class, $m) && isset(self::WIDTHS[$m[1]]) ? $m[1] : 'auto';
        return ["xp-place-$place", "xp-width-$width"];
    }

    /**
     * Calls $replace for each placeholder (key, values, layout classes, its opening tag) and puts what it returns in
     * its place. Finds each placeholder's own </figure>, even with figures drawn inside it.
     */
    private static function Replace(string $html, callable $replace): string
    {
        $out = '';
        $at = 0;
        while (preg_match('#<figure\b[^>]*\bdata-embed="([a-z0-9-]+/[a-z0-9-]+)"[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $at))
        {
            [$open, $start] = $m[0];
            $end = self::Close($html, $start + strlen($open));
            $values = [];
            if (preg_match('#\bdata-config="([^"]*)"#', $open, $c))
            {
                $decoded = json_decode(html_entity_decode($c[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
                $values = is_array($decoded) ? $decoded : [];
            }
            $classes = self::LayoutClasses(preg_match('#\bclass="([^"]*)"#', $open, $c) ? $c[1] : '');
            $out .= substr($html, $at, $start - $at) . $replace($m[1][0], $values, $classes, $open);
            $at = $end;
        }
        return $out . substr($html, $at);
    }

    /** The offset just after the </figure> that closes a figure opened before $from (or the end of the text). */
    private static function Close(string $html, int $from): int
    {
        $depth = 1;
        while ($depth > 0 && preg_match('#<(/?)figure\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE, $from))
        {
            $depth += $m[1][0] === '/' ? -1 : 1;
            $from = $m[0][1] + strlen($m[0][0]);
        }
        return $depth > 0 ? strlen($html) : $from;
    }
}
