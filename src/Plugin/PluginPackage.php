<?php

namespace Xepress\Plugin;

use Xepress\Theme\Themes;

/**
 * Plugins as .zip files: checking and installing one, and fingerprinting its files.
 *
 * Unlike themes, plugins may contain PHP: that's what makes them powerful, and why installing one asks for the
 * owner's password, can be switched off for the whole server ('plugin_code' => false), and goes into the admin log.
 * Installing never runs the plugin's code; enabling it does (Plugins::Enable).
 */
final class PluginPackage
{
    public const MAX_FILES = 2000;
    public const MAX_BYTES = 50 * 1024 * 1024;
    public const MAX_ZIP = 30 * 1024 * 1024;

    /** File types a plugin may contain. */
    public const EXTENSIONS = ['php', 'html', 'css', 'js', 'mjs', 'json', 'md', 'txt', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'csv', 'xml', 'sql', 'map', 'lock'];

    public function __construct(private readonly Plugins $plugins) {}

    /**
     * @param ?string $slug From a marketplace: the plugin it's meant to be (a plugin.json without "slug" gets it; one
     *        with another is refused).
     * @return array{plugin: PluginInfo, replaced: bool, checksum: string, size: int}
     * @throws PluginException
     */
    public function Install(string $zipFile, bool $replace = false, ?string $slug = null): array
    {
        if (!class_exists(\ZipArchive::class))
            throw new PluginException('This server\'s PHP has no zip support: install php-zip and restart the web server.');
        $size = (int)@filesize($zipFile);
        if ($size === 0 || $size > self::MAX_ZIP)
            throw new PluginException($size === 0 ? 'The file is empty.' : 'The file is too large (at most ' . (self::MAX_ZIP / 1024 / 1024) . ' MB).');
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true)
            throw new PluginException('That isn\'t a .zip file (or it\'s damaged).');
        try
        {
            [$files, $prefix] = $this->Read($zip);
            $manifest = json_decode((string)$zip->getFromIndex($files['plugin.json']), true);
            $manifest = is_array($manifest) ? $manifest : [];
            $expected = $slug;
            $slug = self::Slug($expected !== null && !is_string($manifest['slug'] ?? null) ? ['slug' => $expected] + $manifest : $manifest, basename(rtrim($prefix, '/')));
            if ($expected !== null && $slug !== $expected)
                throw new PluginException("The download is the plugin \"$slug\", not \"$expected\" as its listing says.");
            if (is_dir($this->plugins->BundledDirectory() . "/$slug"))
                throw new PluginException("A plugin that ships with xepress is already called \"$slug\": give yours another name (\"slug\" in plugin.json).");
            $root = $this->plugins->InstalledDirectory();
            $target = "$root/$slug";
            $replaced = is_dir($target);
            if ($replaced && !$replace)
                throw new PluginException("A plugin called \"$slug\" is already installed. Tick \"Replace\" to update it with this file.");
            if (!is_dir($root) && !@mkdir($root, 0775, true))
                throw new PluginException("Can't create $root: make storage/ writable by the web server.");

            $incoming = "$root/.incoming-" . bin2hex(random_bytes(4));
            $staging = "$incoming/$slug";
            mkdir($staging, 0775, true);
            try
            {
                foreach ($files as $path => $index)
                {
                    $file = "$staging/$path";
                    if (!is_dir(dirname($file)))
                        mkdir(dirname($file), 0775, true);
                    $stream = $zip->getStream($zip->getNameIndex($index));
                    if ($stream === false || file_put_contents($file, $stream) === false)
                        throw new PluginException("Couldn't unpack $path.");
                }
                $plugin = PluginInfo::Load($staging, false);   // throws when plugin.json is wrong
                if ($plugin->main !== '' && $plugin->autoload === [])
                    throw new PluginException('plugin.json names a "main" class but no "autoload" folder to find it in.');
                if (($problems = $plugin->Problems()) !== [])
                    throw new PluginException("$plugin->name $plugin->version can't run on this site. " . implode(' ', $problems));
            }
            catch (\Throwable $e)
            {
                Themes::Remove($incoming);
                throw $e instanceof PluginException ? $e : new PluginException($e->getMessage(), 0, $e);
            }

            $wasEnabled = $this->plugins->IsEnabled($slug);
            if ($replaced)
                rename($target, "$incoming/.old");
            rename($staging, $target);
            Themes::Remove($incoming);
            $this->plugins->Forget();
            $plugin = $this->plugins->Get($slug) ?? throw new PluginException('The plugin was unpacked but can\'t be read.');
            self::SaveFingerprints($plugin, $this->plugins->InstalledDirectory());
            if ($wasEnabled)
                $this->plugins->Rebuild($plugin);   // an update of an enabled plugin: its templates change too
            return ['plugin' => $plugin, 'replaced' => $replaced, 'checksum' => hash_file('sha256', $zipFile), 'size' => $size];
        }
        finally
        {
            $zip->close();
        }
    }

    /** @return array{0: array<string, int>, 1: string} the files (path => index) and the folder they're in */
    private function Read(\ZipArchive $zip): array
    {
        if ($zip->numFiles === 0 || $zip->numFiles > self::MAX_FILES * 2)
            throw new PluginException($zip->numFiles === 0 ? 'The .zip is empty.' : 'The .zip has too many files.');
        $prefix = null;
        for ($i = 0; $i < $zip->numFiles; $i++)
        {
            $name = (string)$zip->getNameIndex($i);
            if ($name === 'plugin.json' || preg_match('#^([^/]+)/plugin\.json$#', $name))
            {
                $candidate = $name === 'plugin.json' ? '' : substr($name, 0, -strlen('plugin.json'));
                if ($prefix === null || strlen($candidate) < strlen($prefix))
                    $prefix = $candidate;
            }
        }
        if ($prefix === null)
            throw new PluginException('There\'s no plugin.json in the .zip (at its top, or in one folder): is this a plugin?');

        $files = [];
        $total = 0;
        $refused = [];
        for ($i = 0; $i < $zip->numFiles; $i++)
        {
            $stat = $zip->statIndex($i);
            $name = (string)$stat['name'];
            if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || in_array(basename($name), ['.DS_Store', 'Thumbs.db'], true))
                continue;
            if ($prefix !== '' && !str_starts_with($name, $prefix))
            {
                $refused[] = "$name (outside the plugin's folder)";
                continue;
            }
            $path = substr($name, strlen($prefix));
            $problem = self::Problem($path);
            if ($problem !== null)
            {
                $refused[] = "$path ($problem)";
                continue;
            }
            $total += (int)$stat['size'];
            $files[$path] = $i;
        }
        if ($refused !== [])
            throw new PluginException('The .zip has files a plugin can\'t contain, so nothing was installed: ' . implode(', ', array_slice($refused, 0, 8)) . (count($refused) > 8 ? ' …' : '') . '.');
        if (count($files) > self::MAX_FILES || $total > self::MAX_BYTES)
            throw new PluginException('The plugin is too large (at most ' . self::MAX_FILES . ' files and ' . (self::MAX_BYTES / 1024 / 1024) . ' MB unpacked).');
        return [$files, $prefix];
    }

    public static function Problem(string $path): ?string
    {
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\') || str_starts_with($path, '/') || !preg_match('#^[A-Za-z0-9._/@+-]+$#', $path))
            return 'not an allowed file name';
        foreach (explode('/', $path) as $part)
            if (str_starts_with($part, '.'))
                return 'hidden files and folders aren\'t allowed';
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true) && !in_array(basename($path), ['LICENSE', 'README'], true))
            return "a .$extension file isn't allowed in a plugin";
        return null;
    }

    public static function Slug(array $manifest, string $folder): string
    {
        foreach ([$manifest['slug'] ?? null, $folder, $manifest['name'] ?? null] as $candidate)
        {
            if (!is_string($candidate) || trim($candidate) === '')
                continue;
            $slug = substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($candidate)), '-'), 0, 40);
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) && !in_array($slug, PluginInfo::RESERVED, true))
                return $slug;
        }
        throw new PluginException('Give the plugin a "name" (or a "slug") in plugin.json.');
    }

    // region Fingerprints: noticing files that changed after installing

    /** @return array<string, string> path => sha256 of every file */
    public static function Fingerprint(PluginInfo $plugin): array
    {
        $hashes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($plugin->directory, \FilesystemIterator::SKIP_DOTS)) as $file)
            $hashes[substr($file->getPathname(), strlen($plugin->directory) + 1)] = hash_file('sha256', $file->getPathname());
        ksort($hashes);
        return $hashes;
    }

    public static function SaveFingerprints(PluginInfo $plugin, string $installedDirectory): void
    {
        @file_put_contents("$installedDirectory/.{$plugin->slug}.files.json", json_encode(self::Fingerprint($plugin), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return string[]|null files added, changed or removed since installing (null: no record, e.g. built-in) */
    public static function Changes(PluginInfo $plugin, string $installedDirectory): ?array
    {
        $file = "$installedDirectory/.{$plugin->slug}.files.json";
        $saved = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($saved))
            return null;
        $now = self::Fingerprint($plugin);
        $changes = [];
        foreach ($now as $path => $hash)
            if (($saved[$path] ?? null) !== $hash)
                $changes[] = isset($saved[$path]) ? "changed: $path" : "added: $path";
        foreach (array_diff_key($saved, $now) as $path => $hash)
            $changes[] = "removed: $path";
        return $changes;
    }

    // endregion
}
