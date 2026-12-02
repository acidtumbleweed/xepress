<?php

namespace Xepress\Plugins\MagicCards;

/**
 * Card links: <a class="mtg-card" href="https://scryfall.com/..." target="_blank">Name</a>. The editor's card button
 * writes them; Brackets() turns [[Card name]] in an article's text into them as the article is shown.
 */
final class CardLinks
{
    /** A link to a card's Scryfall page (a search for exactly that name when we don't know the printing). */
    public static function Html(string $name, string $uri = '', string $text = ''): string
    {
        $uri = $uri !== '' && preg_match('#^https://scryfall\.com/[^\s"<>]*$#', $uri) ? $uri : self::SearchUrl($name);
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<a class="mtg-card" href="' . $e($uri) . '" target="_blank" rel="noopener noreferrer">' . $e($text !== '' ? $text : $name) . '</a>';
    }

    public static function SearchUrl(string $name, string $set = ''): string
    {
        return 'https://scryfall.com/search?q=' . rawurlencode('!"' . $name . '"' . ($set !== '' ? " set:$set" : ''));
    }

    /**
     * [[Lightning Bolt]], [[Lightning Bolt|M10]] (a set) and [[Lightning Bolt|M10|the Bolt]] (shown text) become card
     * links; text inside links, code, pre, scripts and styles is left alone. Takes and returns HTML.
     */
    public static function Brackets(string $html): string
    {
        if (!str_contains($html, '[['))
            return $html;
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $skip = 0;
        foreach ($parts as $i => $part)
        {
            if ($part !== '' && $part[0] === '<')
            {
                if (preg_match('#^<(/?)(a|code|pre|script|style|textarea)\b#i', $part, $m))
                    $skip = max(0, $skip + ($m[1] === '/' ? -1 : 1));
                continue;
            }
            if ($skip > 0 || !str_contains($part, '[['))
                continue;
            $parts[$i] = preg_replace_callback('/\[\[([^\[\]|]{1,150})(?:\|([^\[\]|]{0,10}))?(?:\|([^\[\]|]{1,150}))?\]\]/u', function (array $m): string {
                $decode = fn(string $s) => trim(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $name = $decode($m[1]);
                $set = strtolower($decode($m[2] ?? ''));
                $set = preg_match('/^[a-z0-9]{2,6}$/', $set) ? $set : '';
                return $name === '' ? $m[0] : self::Html($name, self::SearchUrl($name, $set), $decode($m[3] ?? ''));
            }, $part);
        }
        return implode('', $parts);
    }
}
