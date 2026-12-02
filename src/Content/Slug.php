<?php

namespace Xepress\Content;

final class Slug
{
    /** "Héllo, World!" => "hello-world" */
    public static function From(string $text): string
    {
        if (class_exists(\Transliterator::class))
            $text = \Transliterator::create('Any-Latin; Latin-ASCII')?->transliterate($text) ?? $text;
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
        return substr($slug, 0, 120) ?: 'article';
    }

    /** $slug, or $slug-2, $slug-3... whichever $taken() says is free. */
    public static function Unique(string $slug, callable $taken): string
    {
        $candidate = $slug;
        for ($n = 2; $taken($candidate); ++$n)
            $candidate = "$slug-$n";
        return $candidate;
    }
}
