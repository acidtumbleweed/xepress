<?php

namespace Xepress\Content;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * What members write (a forum post, a profile's "about"), as Markdown, turned into HTML that's safe to print: much
 * stricter than the article editor's Html::Clean. No classes, styles, iframes, forms or components; links only
 * http(s)/mailto and marked rel="nofollow ugc noopener"; images by the caller's policy:
 *
 *   'all'   any http(s) image (and the site's own uploads),
 *   'local' only the site's own uploads (nothing loaded from other servers, so nobody else sees who reads),
 *   'none'  images become links.
 *
 * Single line breaks are kept (people expect what they typed), except inside code blocks.
 */
final class UserHtml
{
    public const IMAGES = ['all', 'local', 'none'];

    private static ?HtmlSanitizer $sanitizer = null;

    /** @param string $uploadsUrl the site's uploads address ("/uploads/" or "https://site/uploads/"), for 'local' */
    public static function FromMarkdown(string $markdown, string $images = 'all', string $uploadsUrl = '/uploads/'): string
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        // No components ({{component …}}) and no raw HTML blocks: what people type is text.
        $markdown = str_replace(['{{', '}}'], ['{&#8203;{', '}&#8203;}'], $markdown);
        $markdown = self::KeepBreaks($markdown);
        return self::Clean(Markdown::ToHtml($markdown), $images, $uploadsUrl);
    }

    public static function Clean(string $html, string $images = 'all', string $uploadsUrl = '/uploads/'): string
    {
        // The page's own headings stay the page's: members' big headings become h3.
        $html = preg_replace('#<(/?)h[12](\s[^>]*)?>#i', '<$1h3>', $html);
        $html = self::Sanitizer()->sanitize($html);
        $html = preg_replace_callback('/<a\s([^>]*)>/i', fn(array $m) => '<a ' . preg_replace('/\srel="[^"]*"/i', '', ' ' . $m[1]) . ' rel="nofollow ugc noopener noreferrer">', $html);
        $html = preg_replace('/<a\s+/', '<a ', $html);
        return preg_replace_callback('/<img\s[^>]*>/i', function (array $m) use ($images, $uploadsUrl): string {
            $src = preg_match('/\ssrc="([^"]*)"/i', $m[0], $s) ? html_entity_decode($s[1], ENT_QUOTES | ENT_HTML5) : '';
            $alt = preg_match('/\salt="([^"]*)"/i', $m[0], $a) ? $a[1] : '';
            $local = $src !== '' && (str_starts_with($src, $uploadsUrl) || ($uploadsUrl !== '' && str_starts_with($src, parse_url($uploadsUrl, PHP_URL_PATH) ?: "\0")));
            $remote = (bool)preg_match('#^https?://#i', $src);
            if ($src === '' || $images === 'none' || ($images === 'local' && !$local) || (!$local && !$remote))
                return $src === '' || !$remote && !$local ? htmlspecialchars(html_entity_decode($alt, ENT_QUOTES | ENT_HTML5), ENT_QUOTES)
                    : '<a href="' . htmlspecialchars($src, ENT_QUOTES) . '" rel="nofollow ugc noopener noreferrer">' . ($alt !== '' ? $alt : 'a picture') . '</a>';
            return '<img src="' . htmlspecialchars($src, ENT_QUOTES) . '" alt="' . $alt . '" loading="lazy"' . ($remote && !$local ? ' referrerpolicy="no-referrer"' : '') . '>';
        }, $html);
    }

    /** Two spaces at the end of every line that has text (Markdown's line break), outside ``` code. */
    private static function KeepBreaks(string $markdown): string
    {
        $out = [];
        $code = false;
        foreach (explode("\n", $markdown) as $line)
        {
            if (preg_match('/^\s*```/', $line))
                $code = !$code;
            elseif (!$code && trim($line) !== '' && !str_ends_with($line, '  '))
                $line .= '  ';
            $out[] = $line;
        }
        return implode("\n", $out);
    }

    private static function Sanitizer(): HtmlSanitizer
    {
        if (self::$sanitizer !== null)
            return self::$sanitizer;
        $config = new HtmlSanitizerConfig();
        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'del', 's', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li', 'hr',
            'h3', 'h4', 'h5', 'h6', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'sup', 'sub'] as $tag)
            $config = $config->allowElement($tag);
        $config = $config
            ->allowElement('a', ['href', 'title'])
            ->allowElement('img', ['src', 'alt', 'title'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeMedias()
            ->withMaxInputLength(200_000);
        return self::$sanitizer = new HtmlSanitizer($config);
    }
}
