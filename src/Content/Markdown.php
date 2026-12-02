<?php

namespace Xepress\Content;

/**
 * A small Markdown converter for imported content (docs/CONTENT.md): what people write in .md files, turned into the
 * HTML the editor stores. Its output always goes through Html::Clean afterwards, so it only has to be right, not safe.
 *
 * Blocks: # headings, paragraphs (lines joined; two spaces or "\" at the end = a line break), > quotes, - * + and 1.
 * lists (nested by indenting), ``` fenced code, --- rules, | tables |, HTML blocks (a line starting with a tag, until a
 * blank line), and plugin components on a line of their own:
 *
 *   {{component world-clock/clock place=left width=33 zone="Asia/Tokyo" seconds=true}}
 *
 * Inline: **strong**, *em* / _em_, ~~struck~~, `code`, [links](url "title"), ![images](src "title"), <https://autolinks>,
 * \escapes and inline HTML.
 */
final class Markdown
{
    private const BLOCK_TAGS = 'address|article|aside|blockquote|details|div|dl|figure|figcaption|footer|form|h[1-6]|header|hr|iframe|ol|p|pre|section|summary|table|ul|video|audio|picture';

    public static function ToHtml(string $markdown): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $markdown));
        return trim(self::Blocks($lines));
    }

    // region Blocks

    /** @param string[] $lines */
    private static function Blocks(array $lines): string
    {
        $html = [];
        $paragraph = [];
        $flush = function () use (&$paragraph, &$html) {
            if ($paragraph !== [])
                $html[] = '<p>' . self::Lines($paragraph) . '</p>';
            $paragraph = [];
        };
        $count = count($lines);
        for ($i = 0; $i < $count; $i++)
        {
            $line = $lines[$i];
            $trim = trim($line);

            if ($trim === '')
            {
                $flush();
                continue;
            }
            // Fenced code
            if (preg_match('/^\s*(`{3,}|~{3,})\s*([\w+#.-]*)/', $line, $m))
            {
                $flush();
                $code = [];
                for ($i++; $i < $count && !preg_match('/^\s*' . preg_quote($m[1][0], '/') . '{' . strlen($m[1]) . ',}\s*$/', $lines[$i]); $i++)
                    $code[] = $lines[$i];
                $class = $m[2] !== '' ? ' class="language-' . htmlspecialchars($m[2], ENT_QUOTES) . '"' : '';
                $html[] = "<pre><code$class>" . htmlspecialchars(implode("\n", $code), ENT_NOQUOTES) . '</code></pre>';
                continue;
            }
            // Headings
            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m))
            {
                $flush();
                $level = strlen($m[1]);
                $html[] = "<h$level>" . self::Inline($m[2]) . "</h$level>";
                continue;
            }
            // Rules
            if (preg_match('/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line))
            {
                $flush();
                $html[] = '<hr>';
                continue;
            }
            // Components
            if (preg_match('/^\{\{\s*component\s+([a-z0-9-]+\/[a-z0-9-]+)(.*?)\}\}$/', $trim, $m))
            {
                $flush();
                $html[] = self::Component($m[1], $m[2]);
                continue;
            }
            // HTML blocks
            if ($paragraph === [] && preg_match('#^<(/?)(' . self::BLOCK_TAGS . ')\b#i', $trim))
            {
                $block = [];
                for (; $i < $count && trim($lines[$i]) !== ''; $i++)
                    $block[] = $lines[$i];
                $html[] = implode("\n", $block);
                continue;
            }
            // Quotes
            if (preg_match('/^\s{0,3}>/', $line))
            {
                $flush();
                $quote = [];
                for (; $i < $count && trim($lines[$i]) !== '' && preg_match('/^\s{0,3}>\s?(.*)$/', $lines[$i], $q); $i++)
                    $quote[] = $q[1];
                $i--;
                $html[] = '<blockquote>' . self::Blocks($quote) . '</blockquote>';
                continue;
            }
            // Lists
            if (preg_match('/^(\s*)([-*+]|\d{1,9}[.)])\s+/', $line) && ($paragraph === [] || preg_match('/^\s*([-*+]|1[.)])\s+/', $line)))
            {
                $flush();
                $i = self::List($lines, $i, $html);
                continue;
            }
            // Tables: a header row, then a |---|---| row.
            if (str_contains($line, '|') && isset($lines[$i + 1]) && preg_match('/^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/', $lines[$i + 1]))
            {
                $flush();
                $i = self::Table($lines, $i, $html);
                continue;
            }
            $paragraph[] = $line;
        }
        $flush();
        return implode("\n", $html);
    }

    /** A list starting at $i (and the lists nested in it); returns the last line it used. */
    private static function List(array $lines, int $i, array &$html): int
    {
        preg_match('/^(\s*)([-*+]|\d{1,9}[.)])\s+/', $lines[$i], $m);
        $indent = strlen($m[1]);
        $ordered = !in_array($m[2], ['-', '*', '+'], true);
        $start = $ordered ? (int)$m[2] : 1;
        $items = [];
        $count = count($lines);
        $blank = false;
        $loose = false;
        for (; $i < $count; $i++)
        {
            $line = $lines[$i];
            if (trim($line) === '')
            {
                $blank = true;
                continue;
            }
            $lead = strlen($line) - strlen(ltrim($line));
            if ($lead === $indent && preg_match('/^\s*([-*+]|\d{1,9}[.)])\s+(.*)$/', $line, $item) && in_array($item[1], ['-', '*', '+'], true) !== $ordered)
            {
                $loose = $loose || ($blank && $items !== []);
                $items[] = [$item[2]];
                $blank = false;
                continue;
            }
            if ($lead > $indent && $items !== [])
            {
                // A continuation or a nested block: keep it, without the item's indent.
                if ($blank)
                    $items[count($items) - 1][] = '';
                $items[count($items) - 1][] = substr($line, min($lead, $indent + 2 + (preg_match('/^\s*\d/', $line) ? 1 : 0)));
                $blank = false;
                continue;
            }
            if (!$blank && $items !== [] && $lead >= $indent && !preg_match('/^\s*([-*+]|\d{1,9}[.)])\s+/', $line))
            {
                $items[count($items) - 1][] = ltrim($line);   // a lazy continuation of the paragraph
                continue;
            }
            break;
        }
        $tag = $ordered ? 'ol' : 'ul';
        $out = $ordered && $start !== 1 ? "<ol start=\"$start\">" : "<$tag>";
        foreach ($items as $item)
        {
            $body = self::Blocks($item);
            if (!$loose && str_starts_with($body, '<p>'))
                $body = preg_replace('#^<p>(.*?)</p>#s', '$1', $body, 1);
            $out .= '<li>' . $body . '</li>';
        }
        $html[] = $out . "</$tag>";
        return $i - 1;
    }

    private static function Table(array $lines, int $i, array &$html): int
    {
        $cells = fn(string $row) => array_map('trim', preg_split('/(?<!\\\\)\|/', trim(trim($row), '|')));
        $head = $cells($lines[$i]);
        $aligns = array_map(fn(string $c) => str_starts_with($c, ':') && str_ends_with($c, ':') ? 'center' : (str_ends_with($c, ':') ? 'right' : (str_starts_with($c, ':') ? 'left' : '')), $cells($lines[$i + 1]));
        $cell = function (string $tag, string $text, int $n) use ($aligns) {
            $align = ($aligns[$n] ?? '') !== '' ? ' style="text-align: ' . $aligns[$n] . '"' : '';
            return "<$tag$align>" . self::Inline(str_replace('\\|', '|', $text)) . "</$tag>";
        };
        $out = '<table><thead><tr>';
        foreach ($head as $n => $text)
            $out .= $cell('th', $text, $n);
        $out .= '</tr></thead><tbody>';
        $count = count($lines);
        for ($i += 2; $i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|'); $i++)
        {
            $out .= '<tr>';
            $row = $cells($lines[$i]);
            foreach ($head as $n => $_)
                $out .= $cell('td', $row[$n] ?? '', $n);
            $out .= '</tr>';
        }
        $html[] = $out . '</tbody></table>';
        return $i - 1;
    }

    /** {{component slug/name place=left width=33 key="value" n=3 on=true}} → its placeholder (Content\Embeds). */
    private static function Component(string $key, string $attributes): string
    {
        $values = [];
        $place = 'block';
        $width = 'auto';
        preg_match_all('/([a-zA-Z_][\w-]*)=("((?:[^"\\\\]|\\\\.)*)"|\S+)/', $attributes, $pairs, PREG_SET_ORDER);
        foreach ($pairs as $pair)
        {
            $value = isset($pair[3]) && $pair[2][0] === '"' ? stripcslashes($pair[3]) : $pair[2];
            if ($pair[1] === 'place')
                $place = $value;
            elseif ($pair[1] === 'width')
                $width = $value;
            elseif ($pair[2][0] !== '"' && in_array($value, ['true', 'false'], true))
                $values[$pair[1]] = $value === 'true';
            elseif ($pair[2][0] !== '"' && is_numeric($value))
                $values[$pair[1]] = $value + 0;
            else
                $values[$pair[1]] = $value;
        }
        $classes = Embeds::LayoutClasses("xp-place-$place xp-width-$width");
        $config = $values === [] ? '' : ' data-config="' . htmlspecialchars(json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES) . '"';
        return '<figure class="xp-embed ' . implode(' ', $classes) . '" data-embed="' . $key . '"' . $config . '></figure>';
    }

    // endregion

    // region Inline

    /** A paragraph's lines: joined, with hard breaks where a line ends in two spaces or a backslash. */
    private static function Lines(array $lines): string
    {
        $out = '';
        $last = count($lines) - 1;
        foreach ($lines as $n => $line)
        {
            $break = $n < $last && (str_ends_with($line, '  ') || str_ends_with(rtrim($line), '\\'));
            $text = trim($line);
            if ($break && str_ends_with($text, '\\'))
                $text = substr($text, 0, -1);
            $out .= self::Inline($text) . ($n < $last ? ($break ? "<br>\n" : "\n") : '');
        }
        return $out;
    }

    public static function Inline(string $text): string
    {
        $kept = [];
        $keep = function (string $html) use (&$kept): string {
            $kept[] = $html;
            return "\x1A" . (count($kept) - 1) . "\x1A";
        };

        // Code spans, escapes, autolinks and inline HTML are set aside first, so nothing else touches them.
        $text = preg_replace_callback('/(`+)(.+?)(?<!`)\1(?!`)/s', fn($m) => $keep('<code>' . htmlspecialchars(trim($m[2]), ENT_NOQUOTES) . '</code>'), $text);
        $text = preg_replace_callback('/\\\\([\\\\`*_{}\[\]()#+\-.!|~<>])/', fn($m) => $keep(htmlspecialchars($m[1], ENT_NOQUOTES)), $text);
        $text = preg_replace_callback('#<((?:https?://|mailto:)[^\s<>]+)>#', fn($m) => $keep('<a href="' . htmlspecialchars($m[1], ENT_QUOTES) . '">' . htmlspecialchars(preg_replace('/^mailto:/', '', $m[1]), ENT_NOQUOTES) . '</a>'), $text);
        $text = preg_replace_callback('#</?[a-zA-Z][a-zA-Z0-9-]*(?:\s+[^<>]*)?/?>|<!--.*?-->#s', fn($m) => $keep($m[0]), $text);

        $text = htmlspecialchars($text, ENT_NOQUOTES);

        // Images, then links (the text of a link may hold an image).
        $target = '\(\s*(<[^>]*>|[^\s()]*(?:\([^\s()]*\)[^\s()]*)*)(?:\s+"([^"]*)")?\s*\)';
        $url = fn(string $u) => htmlspecialchars(html_entity_decode(trim($u, '<>'), ENT_QUOTES), ENT_QUOTES);
        $text = preg_replace_callback('/!\[([^\]]*)\]' . $target . '/', fn($m) => $keep('<img src="' . $url($m[2]) . '" alt="' . htmlspecialchars(html_entity_decode($m[1]), ENT_QUOTES) . '"'
            . (($m[3] ?? '') !== '' ? ' title="' . htmlspecialchars(html_entity_decode($m[3]), ENT_QUOTES) . '"' : '') . '>'), $text);
        $text = preg_replace_callback('/\[((?:[^\[\]]|\[[^\]]*\])*)\]' . $target . '/', fn($m) => '<a href="' . $url($m[2]) . '"'
            . (($m[3] ?? '') !== '' ? ' title="' . htmlspecialchars(html_entity_decode($m[3]), ENT_QUOTES) . '"' : '') . '>' . $m[1] . '</a>', $text);

        $text = preg_replace('/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/s', '<strong>$2</strong>', $text);
        $text = preg_replace('/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?![\w*])/s', '<em>$1</em>', $text);
        $text = preg_replace('/(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?![\w_])/s', '<em>$1</em>', $text);
        $text = preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/s', '<del>$1</del>', $text);

        // Put back what was set aside (it may itself hold set-aside parts, e.g. a code span in an image's alt).
        for ($round = 0; $round < 3 && str_contains($text, "\x1A"); $round++)
            $text = preg_replace_callback('/\x1A(\d+)\x1A/', fn($m) => $kept[(int)$m[1]], $text);
        return $text;
    }

    // endregion
}
