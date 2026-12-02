<?php

namespace Xepress\Theme;

/**
 * One theme: a folder with theme.json, components/ (phpxe templates, used as <theme-name>), optional overrides/
 * (replace xepress's own site components, e.g. block.html) and optional assets/ (CSS, scripts, images, fonts).
 * themes/default/README.md documents the format.
 */
final class Theme
{
    /** The components every theme must have: the site's pages call them. */
    public const REQUIRED = ['home', 'article', 'not-found'];

    /**
     * @param array<string, array{label: string, help: string}> $regions
     * @param array<string, array<int, array>> $layout The default layout.
     * @param array<int, array> $settings Field definitions.
     */
    private function __construct(
        public readonly string $slug,
        public readonly string $directory,
        public readonly bool $bundled,
        public readonly string $name,
        public readonly string $version,
        public readonly string $author,
        public readonly string $homepage,
        public readonly string $description,
        public readonly string $screenshot,
        public readonly array $regions,
        public readonly array $layout,
        public readonly array $settings,
    ) {}

    /** @throws ThemeException when theme.json or the folder isn't a valid theme */
    public static function Load(string $directory, bool $bundled): self
    {
        $directory = rtrim($directory, '/');
        $slug = basename($directory);
        if (!self::ValidSlug($slug))
            throw new ThemeException("The theme folder \"$slug\" must be named with lower-case letters, digits and dashes.");
        $file = "$directory/theme.json";
        if (!is_file($file))
            throw new ThemeException("The theme \"$slug\" has no theme.json.");
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data))
            throw new ThemeException("$slug/theme.json isn't valid JSON: " . json_last_error_msg() . '.');
        return self::FromManifest($data, $slug, $directory, $bundled);
    }

    /** @throws ThemeException */
    public static function FromManifest(array $data, string $slug, string $directory, bool $bundled): self
    {
        $text = fn(string $key, int $max, string $default = '') => is_string($data[$key] ?? null) ? mb_substr(trim($data[$key]), 0, $max) : $default;

        $name = $text('name', 60);
        if ($name === '')
            throw new ThemeException("$slug/theme.json needs a \"name\".");

        $regions = [];
        foreach (($data['regions'] ?? []) as $key => $region)
        {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,29}$/', $key))
                throw new ThemeException("$slug/theme.json: region names are lower-case letters, digits and _ (\"" . $key . '").');
            $region = is_string($region) ? ['label' => $region] : (is_array($region) ? $region : []);
            $regions[$key] = [
                'label' => mb_substr((string)($region['label'] ?? ucfirst($key)), 0, 60),
                'help' => mb_substr((string)($region['help'] ?? ''), 0, 200),
            ];
        }
        if (count($regions) > 12)
            throw new ThemeException("$slug/theme.json: at most 12 regions.");

        $settings = [];
        $keys = [];
        foreach (array_values((array)($data['settings'] ?? [])) as $i => $raw)
        {
            $field = Fields::Define($raw, "$slug/theme.json settings[$i]");
            if (in_array($field['key'], Fields::RESERVED, true))
                throw new ThemeException("$slug/theme.json settings[$i]: \"{$field['key']}\" is reserved; pick another key.");
            if (isset($keys[$field['key']]))
                throw new ThemeException("$slug/theme.json settings[$i]: \"{$field['key']}\" is used twice.");
            $keys[$field['key']] = true;
            $settings[] = $field;
        }
        if (count($settings) > 60)
            throw new ThemeException("$slug/theme.json: at most 60 settings.");

        $screenshot = $text('screenshot', 200);
        if ($screenshot !== '' && !self::SafePath($screenshot))
            $screenshot = '';

        return new self(
            $slug, $directory, $bundled, $name,
            $text('version', 20, '1.0.0'), $text('author', 80), $text('homepage', 200), $text('description', 500), $screenshot,
            $regions, Blocks::CleanLayout($data['layout'] ?? [], $regions), $settings,
        );
    }

    public static function ValidSlug(string $slug): bool
    {
        return (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $slug);
    }

    /** A relative path inside a theme that can't climb out of it. */
    public static function SafePath(string $path): bool
    {
        return $path !== '' && !str_contains($path, '..') && !str_contains($path, '\\') && !str_starts_with($path, '/')
            && (bool)preg_match('#^[A-Za-z0-9._/-]+$#', $path);
    }

    /** Problems that stop this theme from working (missing required components). */
    public function Problems(): array
    {
        $problems = [];
        foreach (self::REQUIRED as $component)
        {
            if (!is_file("$this->directory/components/$component.html"))
                $problems[] = "components/$component.html is missing (the " . ($component === 'not-found' ? '404' : $component) . ' page calls it).';
        }
        return $problems;
    }

    /** Settings fields by group, for the Customize page. @return array<string, array<int, array>> */
    public function SettingGroups(): array
    {
        $groups = [];
        foreach ($this->settings as $field)
            $groups[$field['group'] ?: 'Settings'][] = $field;
        return $groups;
    }

    public function Setting(string $key): ?array
    {
        foreach ($this->settings as $field)
            if ($field['key'] === $key)
                return $field;
        return null;
    }
}
