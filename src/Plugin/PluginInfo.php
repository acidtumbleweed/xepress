<?php

namespace Xepress\Plugin;

/**
 * A plugin folder and its plugin.json:
 *
 *   {
 *     "name": "World Clock", "version": "1.0.0", "author": "...", "description": "...", "homepage": "https://...",
 *     "main": "Vendor\\WorldClock\\Plugin",                  the class implementing Xepress\Plugin\Plugin
 *     "autoload": { "Vendor\\WorldClock\\": "src/" },        PSR-4: namespace prefix => folder in the plugin
 *     "requires": { "xepress": "0.1" }                       optional
 *   }
 *
 * The folder's name is the plugin's id (slug). docs/PLUGINS.md explains it all.
 */
final class PluginInfo
{
    /** Folder names xepress keeps for its own admin addresses (/admin/plugins/<slug>). */
    public const RESERVED = ['themes', 'upload', 'safe-mode', 'theme', 'browse', 'sources'];

    private function __construct(
        public readonly string $slug,
        public readonly string $directory,
        public readonly bool $bundled,
        public readonly string $name,
        public readonly string $version,
        public readonly string $author,
        public readonly string $homepage,
        public readonly string $description,
        public readonly string $main,
        /** @var array<string, string> namespace prefix => absolute folder */
        public readonly array $autoload,
        /** @var array<string, string> what it needs to run: key of Requires::KEYS => version range */
        public readonly array $requires = [],
    ) {}

    /** @throws PluginException */
    public static function Load(string $directory, bool $bundled): self
    {
        $directory = rtrim($directory, '/');
        $slug = basename($directory);
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $slug) || in_array($slug, self::RESERVED, true))
            throw new PluginException("The plugin folder \"$slug\" must be named with lower-case letters, digits and dashes (and not " . implode('/', self::RESERVED) . ').');
        $data = is_file("$directory/plugin.json") ? json_decode((string)file_get_contents("$directory/plugin.json"), true) : null;
        if (!is_array($data))
            throw new PluginException("$slug has no valid plugin.json" . (is_file("$directory/plugin.json") ? ': ' . json_last_error_msg() : '') . '.');
        $text = fn(string $key, int $max, string $default = '') => is_string($data[$key] ?? null) ? mb_substr(trim($data[$key]), 0, $max) : $default;

        $name = $text('name', 60);
        $main = $text('main', 200);
        if ($name === '')
            throw new PluginException("$slug/plugin.json needs a \"name\".");
        if ($main !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $main))
            throw new PluginException("$slug/plugin.json: \"main\" must be a class name, like \"Vendor\\\\Name\\\\Plugin\".");

        $autoload = [];
        foreach ((array)($data['autoload'] ?? []) as $prefix => $folder)
        {
            if (!is_string($prefix) || !is_string($folder) || str_contains($folder, '..') || str_starts_with($folder, '/'))
                throw new PluginException("$slug/plugin.json: \"autoload\" maps a namespace to a folder inside the plugin, like {\"Vendor\\\\Name\\\\\": \"src/\"}.");
            $autoload[rtrim($prefix, '\\') . '\\'] = $directory . '/' . trim($folder, '/');
        }

        return new self($slug, $directory, $bundled, $name, $text('version', 20, '1.0.0'), $text('author', 80),
            $text('homepage', 200), $text('description', 500), $main, $autoload, Requires::Parse($data['requires'] ?? null, $slug));
    }

    /** Why it can't run on this site (an older xepress or PHP than it needs): sentences, empty = it can. */
    public function Problems(?array $running = null): array
    {
        return Requires::Problems($this->requires, $running);
    }

    public function HasComponents(): bool
    {
        return is_dir("$this->directory/components");
    }

    public function HasAdminViews(): bool
    {
        return is_dir("$this->directory/admin");
    }

    /** The prefix of the plugin's components in templates: world-clock/components/clock.html is <world-clock-clock>. */
    public function Prefix(): string
    {
        return "$this->slug-";
    }
}
