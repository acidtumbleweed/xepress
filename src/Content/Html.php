<?php

namespace Xepress\Content;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Rich article content. Everything the editor sends goes through Clean() before it is stored: an allow-list of
 * elements and attributes, http(s)/mailto/tel links only, inline styles reduced to safe formatting properties, and
 * video embeds only from YouTube and Vimeo. What comes out is safe to print unescaped.
 */
final class Html
{
    /** Inline style properties the editor uses for formatting (alignment, colours, sizes, image floats, tables). */
    public const STYLE_PROPERTIES = [
        'text-align', 'vertical-align', 'float', 'clear', 'display',
        'width', 'height', 'max-width', 'min-width',
        'margin', 'margin-left', 'margin-right', 'margin-top', 'margin-bottom',
        'padding', 'padding-left', 'padding-right', 'padding-top', 'padding-bottom',
        'color', 'background-color', 'font-size', 'font-weight', 'font-style', 'font-family',
        'text-decoration', 'text-indent', 'line-height', 'letter-spacing',
        'border', 'border-width', 'border-style', 'border-color', 'border-collapse', 'list-style-type',
    ];

    /** Embeddable players: iframe src must start with one of these. */
    public const EMBED_PREFIXES = [
        'https://www.youtube.com/embed/',
        'https://www.youtube-nocookie.com/embed/',
        'https://player.vimeo.com/video/',
    ];

    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowElement('iframe', ['src', 'width', 'height', 'allowfullscreen', 'title', 'frameborder', 'allow'])
            ->allowElement('figure', ['class', 'data-embed', 'data-config'])   // data-*: a plugin component's place in the text (Content\Embeds)
            ->allowElement('figcaption', ['class'])
            ->allowAttribute('class', '*')
            ->allowAttribute('style', '*')
            ->allowAttribute('target', ['a'])
            ->allowAttribute('download', ['a'])
            ->allowAttribute('colspan', ['td', 'th'])
            ->allowAttribute('rowspan', ['td', 'th'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeMedias()
            ->withAttributeSanitizer(new StyleSanitizer())
            ->withAttributeSanitizer(new EmbedSanitizer())
            ->withMaxInputLength(2_000_000);

        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function Clean(string $html): string
    {
        // A component's placeholder keeps no content: what the editor drew inside it (a preview) isn't stored.
        return trim($this->sanitizer->sanitize(Embeds::Strip($html)));
    }

    /** Plain text, for word counts and excerpts. */
    public static function Text(string $html): string
    {
        $html = preg_replace('#<(br|/p|/div|/h[1-6]|/li|/tr|/blockquote)\b[^>]*>#i', '$0 ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    public static function Words(string $html): int
    {
        return count(preg_split('/\s+/u', self::Text($html), -1, PREG_SPLIT_NO_EMPTY));
    }

    /** The first paragraph with text in it (or the start of the text), up to ~$length characters. */
    public static function Excerpt(string $html, int $length = 200): string
    {
        $text = '';
        if (preg_match_all('#<p\b[^>]*>(.*?)</p>#si', $html, $paragraphs))
            foreach ($paragraphs[1] as $paragraph)
                if (($text = self::Text($paragraph)) !== '')
                    break;
        if ($text === '')
            $text = self::Text($html);

        if (mb_strlen($text) <= $length)
            return $text;
        $cut = mb_substr($text, 0, $length);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), " ,.;:-") . '…';
    }

    /** The first image in the content, e.g. for a cover when none was chosen. */
    public static function FirstImage(string $html): ?string
    {
        return preg_match('#<img\b[^>]*\bsrc="([^"]+)"#i', $html, $m) ? html_entity_decode($m[1]) : null;
    }
}
