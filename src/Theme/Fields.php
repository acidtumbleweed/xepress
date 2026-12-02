<?php

namespace Xepress\Theme;

use Xepress\Content\Html;

/**
 * Typed fields, shared by theme settings (theme.json "settings") and layout blocks. A field is
 * { key, label, type, default?, help?, options?, min?, max?, step?, unit?, placeholder? }.
 *
 * Define() checks a definition (from a theme author), Clean() turns whatever a form sent into a valid value (or the
 * default), so nothing a browser sends is stored unchecked.
 */
final class Fields
{
    public const TYPES = [
        'text' => 'One line of text',
        'textarea' => 'Several lines of text',
        'html' => 'Rich text (HTML, cleaned like articles)',
        'url' => 'A link (https://..., /a-page, #section or mailto:)',
        'links' => 'A list of links, one "Label | URL" per line',
        'color' => 'A colour (#rrggbb)',
        'select' => 'One of a list of options',
        'toggle' => 'On or off',
        'number' => 'A number between min and max',
        'image' => 'An image from the media library',
        'font' => 'A font from the built-in list',
        'categories' => 'Article categories, ticked from the site\'s list',
    ];

    /**
     * Font stacks that need no downloads (from modernfontstacks.com): every visitor's device has one of each.
     * key => [label, CSS font-family]
     */
    public const FONTS = [
        'system' => ['System UI', 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", sans-serif'],
        'transitional' => ['Transitional serif', 'Charter, "Bitstream Charter", "Sitka Text", Cambria, serif'],
        'old-style' => ['Old style serif', '"Iowan Old Style", "Palatino Linotype", "URW Palladio L", P052, serif'],
        'humanist' => ['Humanist sans', 'Seravek, "Gill Sans Nova", Ubuntu, Calibri, "DejaVu Sans", source-sans-pro, sans-serif'],
        'geometric' => ['Geometric sans', 'Avenir, Montserrat, Corbel, "URW Gothic", source-sans-pro, sans-serif'],
        'classical' => ['Classical humanist', 'Optima, Candara, "Noto Sans", source-sans-pro, sans-serif'],
        'neo-grotesque' => ['Neo-grotesque', 'Inter, Roboto, "Helvetica Neue", "Arial Nova", "Nimbus Sans", Arial, sans-serif'],
        'didone' => ['Didone (fashion serif)', 'Didot, "Bodoni MT", "Noto Serif Display", "URW Palladio L", P052, Sylfaen, serif'],
        'slab' => ['Slab serif', 'Rockwell, "Rockwell Nova", "Roboto Slab", "DejaVu Serif", "Sitka Small", serif'],
        'handwritten' => ['Handwritten', '"Segoe Print", "Bradley Hand", Chilanka, TSCu_Comic, casual, cursive'],
        'monospace' => ['Monospace', 'ui-monospace, "Cascadia Code", "Source Code Pro", Menlo, Consolas, "DejaVu Sans Mono", monospace'],
    ];

    /** Field keys a theme can't use for its settings: the theme variable already has them. */
    public const RESERVED = ['name', 'slug', 'version', 'assets', 'style', 'settings'];

    /**
     * Checks a field definition. $where names it in errors ("settings[3]").
     *
     * @throws ThemeException
     */
    public static function Define(mixed $raw, string $where): array
    {
        if (!is_array($raw))
            throw new ThemeException("$where must be an object.");
        $key = $raw['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key))
            throw new ThemeException("$where: \"key\" must be lower-case letters, digits and _ (starting with a letter).");
        $type = $raw['type'] ?? 'text';
        if (!is_string($type) || !isset(self::TYPES[$type]))
            throw new ThemeException("$where ($key): unknown type \"" . (is_string($type) ? $type : '?') . '". Use one of: ' . implode(', ', array_keys(self::TYPES)) . '.');

        $field = [
            'key' => $key,
            'type' => $type,
            'label' => self::Str($raw['label'] ?? ucfirst(str_replace('_', ' ', $key)), 80),
            'help' => self::Str($raw['help'] ?? '', 300),
            'placeholder' => self::Str($raw['placeholder'] ?? '', 120),
            'group' => self::Str($raw['group'] ?? '', 40),
        ];

        if ($type === 'select')
        {
            $options = $raw['options'] ?? null;
            if (!is_array($options) || $options === [])
                throw new ThemeException("$where ($key): a select needs \"options\" (a list, or value => label).");
            $field['options'] = [];
            foreach ($options as $value => $label)
            {
                $value = array_is_list($options) ? $label : $value;
                $field['options'][] = ['value' => (string)$value, 'label' => self::Str((string)$label, 80)];
            }
        }
        if ($type === 'font')
            $field['options'] = array_map(fn($k, $f) => ['value' => $k, 'label' => $f[0]], array_keys(self::FONTS), self::FONTS);
        if ($type === 'number')
        {
            $field['min'] = (float)($raw['min'] ?? 0);
            $field['max'] = (float)($raw['max'] ?? 100);
            $field['step'] = (float)($raw['step'] ?? 1);
            $field['unit'] = preg_match('/^(px|rem|em|%|vw|vh|ch|ms|s)?$/', (string)($raw['unit'] ?? '')) ? (string)($raw['unit'] ?? '') : '';
            if ($field['min'] > $field['max'])
                throw new ThemeException("$where ($key): min is larger than max.");
        }

        $field['default'] = self::Clean($field, $raw['default'] ?? null, true);
        return $field;
    }

    /**
     * A valid value for the field from whatever was sent: wrong values become the default.
     * Images are media ids (0 = none); toggles are booleans; numbers are clamped to min/max.
     */
    public static function Clean(array $field, mixed $raw, bool $definingDefault = false): mixed
    {
        $default = $definingDefault ? self::Blank($field) : ($field['default'] ?? self::Blank($field));
        if ($raw === null)
            return $default;

        switch ($field['type'])
        {
            case 'text':
                return is_scalar($raw) ? self::Str((string)$raw, 300) : $default;
            case 'textarea':
                return is_scalar($raw) ? self::Str((string)$raw, 5000, true) : $default;
            case 'html':
                return is_scalar($raw) ? (new Html())->Clean(mb_substr((string)$raw, 0, 20000)) : $default;
            case 'url':
                return is_scalar($raw) && self::SafeUrl(trim((string)$raw)) ? trim((string)$raw) : ($raw === '' ? '' : $default);
            case 'links':
                if (!is_scalar($raw))
                    return $default;
                $lines = [];
                foreach (self::ParseLinks((string)$raw) as $link)
                    $lines[] = $link['label'] . ' | ' . $link['url'];
                return implode("\n", array_slice($lines, 0, 30));
            case 'color':
                return is_string($raw) && preg_match('/^#[0-9a-fA-F]{6}$/', $raw) ? strtolower($raw) : $default;
            case 'select':
            case 'font':
                $values = array_column($field['options'] ?? [], 'value');
                return in_array((string)$raw, $values, true) ? (string)$raw : ($definingDefault ? ($values[0] ?? '') : $default);
            case 'toggle':
                return in_array($raw, [true, 1, '1', 'on', 'true', 'yes'], true);
            case 'number':
                if (!is_numeric($raw))
                    return $default;
                $n = max($field['min'], min($field['max'], (float)$raw));
                return floor($n) == $n ? (int)$n : $n;
            case 'image':
                return is_numeric($raw) && (int)$raw > 0 ? (int)$raw : 0;
            case 'categories':
                return self::CategorySlugs($raw, $default);
        }
        return $default;
    }

    /**
     * Category slugs (a list, or "a, b"), kept by slug so a layout or theme default works on any site: categories that
     * don't exist here are simply skipped when the page is drawn.
     *
     * @return string[]
     */
    private static function CategorySlugs(mixed $raw, mixed $default): array
    {
        if (is_string($raw))
            $raw = $raw === '' ? [] : explode(',', $raw);
        if (!is_array($raw))
            return is_array($default) ? $default : [];
        $slugs = [];
        foreach ($raw as $slug)
            if (is_string($slug) && preg_match('/^[a-z0-9][a-z0-9-]{0,189}$/', $slug = strtolower(trim($slug))))
                $slugs[$slug] = $slug;
        return array_slice(array_values($slugs), 0, 50);
    }

    /** The empty value of a type. */
    public static function Blank(array $field): mixed
    {
        return match ($field['type'])
        {
            'toggle' => false,
            'number' => $field['min'] ?? 0,
            'image' => 0,
            'categories' => [],
            'color' => '#000000',
            'select', 'font' => $field['options'][0]['value'] ?? '',
            default => '',
        };
    }

    /**
     * "Label | URL" lines, keeping only safe URLs. A line with only a URL uses it as its label.
     *
     * @return array<int, array{label: string, url: string}>
     */
    public static function ParseLinks(string $text): array
    {
        $links = [];
        foreach (preg_split('/\R/', $text) as $line)
        {
            $line = trim($line);
            if ($line === '')
                continue;
            [$label, $url] = str_contains($line, '|') ? array_map('trim', explode('|', $line, 2)) : [$line, $line];
            if ($url === '' || !self::SafeUrl($url))
                continue;
            $links[] = ['label' => self::Str($label === '' ? $url : $label, 80), 'url' => $url];
        }
        return $links;
    }

    /** Only links that can't run script: http(s), mailto, tel, site-relative paths and #anchors. */
    public static function SafeUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20"<>\\\\]/', $url))
            return false;
        if (str_starts_with($url, '/') && !str_starts_with($url, '//'))
            return true;
        if (str_starts_with($url, '#'))
            return true;
        return (bool)preg_match('#^(https?://[^/]|mailto:|tel:)#i', $url);
    }

    /** A site-relative URL ("/about") with the site's base prefixed; others unchanged. */
    public static function Href(string $url, string $base): string
    {
        return str_starts_with($url, '/') && !str_starts_with($url, '//') ? $base . ($url === '/' ? '/' : $url) : $url;
    }

    public static function FontStack(string $key): string
    {
        return self::FONTS[$key][1] ?? self::FONTS['system'][1];
    }

    private static function Str(string $value, int $max, bool $multiline = false): string
    {
        $value = $multiline ? str_replace("\r\n", "\n", $value) : preg_replace('/\s+/', ' ', $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string)$value);
        return mb_substr(trim((string)$value), 0, $max);
    }
}
