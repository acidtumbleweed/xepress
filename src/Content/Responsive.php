<?php

namespace Xepress\Content;

use Xepress\Http\Request;
use Xepress\Repository\MediaRepository;
use Xepress\View\Present;

/**
 * Images in an article's or page's text, made lighter when drawn: an <img> showing a library image that has smaller
 * copies gets srcset + sizes (the browser picks the smallest that's sharp enough), and every <img> without its own
 * loading gets loading="lazy" decoding="async". The stored HTML never changes, so new copies (or an optimised file)
 * show up at once.
 */
final class Responsive
{
    public static function Images(string $html, Request $request, MediaRepository $media): string
    {
        if (!str_contains($html, '<img'))
            return $html;
        $prefix = $request->assetBase . '/uploads/';
        if (!preg_match_all('/<img\b[^>]*>/i', $html, $tags))
            return $html;
        $paths = [];
        foreach ($tags[0] as $tag)
            if (($path = self::Path($tag, $prefix)) !== null)
                $paths[$path] = true;
        $rows = $media->ByPaths(array_keys($paths));

        return preg_replace_callback('/<img\b[^>]*>/i', function (array $m) use ($rows, $prefix, $request) {
            $tag = $m[0];
            $extra = '';
            $path = self::Path($tag, $prefix);
            if ($path !== null && isset($rows[$path]) && !preg_match('/\ssrcset\s*=/i', $tag))
            {
                $row = $rows[$path];
                $sizes = Present::Sizes($path, $row['variants'], $row['width'] === null ? null : (int)$row['width'], $request);
                if ($sizes['srcset'] !== '')
                {
                    $shown = preg_match('/\swidth\s*=\s*"?(\d+)/i', $tag, $w) ? (int)$w[1] : 0;
                    $extra .= ' srcset="' . htmlspecialchars($sizes['srcset'], ENT_QUOTES) . '" sizes="'
                        . ($shown > 0 ? "(max-width: {$shown}px) 100vw, {$shown}px" : $sizes['sizes']) . '"';
                }
            }
            if (!preg_match('/\sloading\s*=/i', $tag))
                $extra .= ' loading="lazy" decoding="async"';
            return $extra === '' ? $tag : preg_replace('#\s*/?>$#', $extra . (str_ends_with($tag, '/>') ? ' />' : '>'), $tag, 1);
        }, $html) ?? $html;
    }

    /** The library path an <img> shows ("2026/12/x.jpg"), or null when it's not one of the site's uploads. */
    private static function Path(string $tag, string $prefix): ?string
    {
        if (!preg_match('/\ssrc\s*=\s*"([^"]*)"/i', $tag, $m))
            return null;
        $src = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
        if (!str_starts_with($src, $prefix))
            return null;
        $path = rawurldecode(substr($src, strlen($prefix)));
        return preg_match('#^[A-Za-z0-9._/-]+$#', $path) && !str_contains($path, '..') ? $path : null;
    }
}
