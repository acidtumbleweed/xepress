<?php

namespace Xepress\Content;

use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * Article bodies are written in Markdown (GitHub flavour: tables, task lists, autolinks, strikethrough).
 * Raw HTML in the source is escaped and unsafe links are removed, so the output is safe to print unescaped.
 */
final class Markdown
{
    private GithubFlavoredMarkdownConverter $converter;

    public function __construct()
    {
        $this->converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 50,
        ]);
    }

    public function ToHtml(string $markdown): string
    {
        return trim((string)$this->converter->convert($markdown));
    }

    /** Plain text from Markdown, for excerpts and word counts. */
    public function ToText(string $markdown): string
    {
        $text = html_entity_decode(strip_tags($this->ToHtml($markdown)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** The opening paragraph (or the start of the text), up to ~$length characters, cut at a word boundary. */
    public function Excerpt(string $markdown, int $length = 200): string
    {
        $html = $this->ToHtml($markdown);
        $text = preg_match('#<p>(.*?)</p>#s', $html, $paragraph) ? $paragraph[1] : $html;
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (mb_strlen($text) <= $length)
            return $text;
        $cut = mb_substr($text, 0, $length);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), " ,.;:-") . '…';
    }
}
