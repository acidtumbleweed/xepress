<?php

namespace Xepress\Plugin;

use Xepress\Repository\SettingsRepository;

/**
 * Plugin marketplaces: anyone can host one. A source is a JSON file at an https:// address (a GitHub Pages site, any web
 * host) listing plugins and their versions; a site's owner adds the sources they trust in Admin → Plugins → Find
 * plugins, and installs or updates from there. docs/PLUGINS.md "Marketplaces" has the format:
 *
 *   {"xepress-plugins": 1, "name": "Acme plugins", "homepage": "https://…",
 *    "plugins": [{"slug": "boards", "name": "Boards", "description": "…", "author": "…", "homepage": "https://…",
 *                 "versions": [{"version": "1.2.0", "stable": true, "requires": {"xepress": ">=0.3.0"},
 *                               "download": "boards-1.2.0.zip", "sha256": "…", "released": "2026-12-01", "notes": "…"}]}]}
 *
 * A download is checked against its sha256 before it's unpacked, then installed like an uploaded .zip (PluginPackage:
 * the same allowlist, the password, the log). The list of sources is setting SETTING; what they said is kept in
 * storage/cache/plugin-sources.json (FRESH seconds), so the Plugins page can say "update available" without asking.
 */
final class Marketplace
{
    public const SETTING = 'plugin_sources';
    /**
     * The official marketplace (marketplace/ in xepress's repository): what a site lists until its owner changes the
     * list (removing it saves the list, so it stays removed).
     */
    public const DEFAULT_SOURCES = ['https://raw.githubusercontent.com/acidtumbleweed/xepress/main/marketplace/plugins.json'];
    public const FORMAT = 1;
    public const MAX_SOURCES = 20;
    public const MAX_PLUGINS = 500;
    public const MAX_VERSIONS = 50;
    public const MAX_SOURCE_BYTES = 2 * 1024 * 1024;
    /** How long what a source said counts as current. */
    public const FRESH = 6 * 3600;
    public const CACHE_FILE = 'cache/plugin-sources.json';

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Http $http,
        private readonly string $storage,
    ) {}

    // region Sources

    /** @return list<string> The sources' addresses, in the order they were added. */
    public function Sources(): array
    {
        $saved = $this->settings->Get(self::SETTING);
        if (trim($saved) === '')
            return self::DEFAULT_SOURCES;
        $list = json_decode($saved, true);
        return is_array($list) ? array_values(array_filter($list, fn($u) => is_string($u) && self::SafeUrl($u))) : [];
    }

    /** @throws PluginException */
    public function AddSource(string $url): string
    {
        $url = trim($url);
        if (!self::SafeUrl($url))
            throw new PluginException('A marketplace is an https:// address of its list (a .json file).');
        $sources = $this->Sources();
        if (in_array($url, $sources, true))
            throw new PluginException('That marketplace is already on the list.');
        if (count($sources) >= self::MAX_SOURCES)
            throw new PluginException('That\'s ' . self::MAX_SOURCES . ' marketplaces already: remove one first.');
        $answer = $this->Fetch($url);
        if ($answer['error'] !== null)
            throw new PluginException("That address didn't give a plugin list: {$answer['error']}");
        $sources[] = $url;
        $this->settings->Save([self::SETTING => json_encode($sources, JSON_UNESCAPED_SLASHES)]);
        $this->Remember($url, $answer);
        return $answer['name'];
    }

    public function RemoveSource(string $url): bool
    {
        $sources = $this->Sources();
        if (!in_array($url, $sources, true))
            return false;
        $this->settings->Save([self::SETTING => json_encode(array_values(array_diff($sources, [$url])), JSON_UNESCAPED_SLASHES)]);
        $known = $this->Known();
        unset($known[$url]);
        $this->Save($known);
        return true;
    }

    // endregion

    // region What the sources list

    /**
     * Every source's list: [url => ['url', 'name', 'homepage', 'plugins' => [...], 'error' => ?string, 'checked_at']].
     * Asks the sources whose answer is older than FRESH (or all, with $refresh); never asks with $offline.
     */
    public function Catalog(bool $refresh = false, bool $offline = false): array
    {
        $known = $this->Known();
        $catalog = [];
        $changed = false;
        foreach ($this->Sources() as $url)
        {
            $entry = $known[$url] ?? null;
            if (!$offline && ($refresh || $entry === null || strtotime($entry['checked_at'] ?? '') < time() - self::FRESH))
            {
                $answer = $this->Fetch($url);
                // A source that can't be reached keeps what it said last time, with the error.
                $entry = $answer['error'] !== null && $entry !== null ? ['error' => $answer['error'], 'checked_at' => $answer['checked_at']] + $entry : $answer;
                $known[$url] = $entry;
                $changed = true;
            }
            $catalog[$url] = $entry ?? ['url' => $url, 'name' => self::HostOf($url), 'homepage' => '', 'plugins' => [], 'error' => 'Not checked yet.', 'checked_at' => ''];
        }
        if ($changed)
            $this->Save(array_intersect_key($known, $catalog));
        return $catalog;
    }

    /**
     * Every plugin on offer, one row per source that lists it: ['source' => url, 'sourceName', 'plugin' => listing,
     * 'latest' => newest stable version or null, 'pick' => newest stable version that runs here or null].
     */
    public function Offers(array $catalog, ?array $running = null): array
    {
        $offers = [];
        foreach ($catalog as $url => $source)
            foreach ($source['plugins'] ?? [] as $plugin)
                $offers[] = ['source' => $url, 'sourceName' => $source['name'], 'plugin' => $plugin,
                    'latest' => self::Latest($plugin['versions']), 'pick' => self::Pick($plugin['versions'], $running)];
        return $offers;
    }

    /** The newest stable version (whatever it needs), or null. */
    public static function Latest(array $versions): ?array
    {
        $stable = array_values(array_filter($versions, fn($v) => $v['stable']));
        usort($stable, fn($a, $b) => Requires::Compare($b['version'], $a['version']));
        return $stable[0] ?? null;
    }

    /** The newest stable version that runs on this site, or null. */
    public static function Pick(array $versions, ?array $running = null): ?array
    {
        $fits = array_values(array_filter($versions, fn($v) => $v['stable'] && Requires::Problems($v['requires'], $running) === []));
        usort($fits, fn($a, $b) => Requires::Compare($b['version'], $a['version']));
        return $fits[0] ?? null;
    }

    /** One version of one plugin from one source (as the source says now): [plugin listing, version] or null. */
    public function Find(string $source, string $slug, string $version): ?array
    {
        if (!in_array($source, $this->Sources(), true))
            return null;
        foreach ($this->Catalog()[$source]['plugins'] ?? [] as $plugin)
            if ($plugin['slug'] === $slug)
                foreach ($plugin['versions'] as $v)
                    if ($v['version'] === $version)
                        return [$plugin, $v];
        return null;
    }

    /**
     * Downloads a version into a temporary file, checking its size and sha256. The caller installs and removes it.
     * @throws PluginException
     */
    public function Download(array $version): string
    {
        $answer = $this->http->Get($version['download'], ['timeout' => 60, 'max' => PluginPackage::MAX_ZIP + 1, 'headers' => ['Accept' => 'application/zip, */*']]);
        if (!$answer['ok'])
            throw new PluginException('Couldn\'t download it (' . ($answer['error'] ?? 'the server answered ' . $answer['status']) . ').');
        if (strlen($answer['body']) > PluginPackage::MAX_ZIP)
            throw new PluginException('The download is too large (at most ' . (PluginPackage::MAX_ZIP / 1024 / 1024) . ' MB).');
        if (!hash_equals($version['sha256'], hash('sha256', $answer['body'])))
            throw new PluginException('The download isn\'t the file the marketplace lists (its sha256 differs), so it wasn\'t installed.');
        $dir = $this->storage . '/cache';
        if (!is_dir($dir))
            @mkdir($dir, 0775, true);
        $file = tempnam($dir, 'plugin');
        if ($file === false || file_put_contents($file, $answer['body']) === false)
            throw new PluginException("Couldn't save the download in $dir: make storage/ writable by the web server.");
        return $file;
    }

    /** Asks one source: ['url', 'name', 'homepage', 'plugins', 'error', 'checked_at', 'skipped' => int]. */
    public function Fetch(string $url): array
    {
        $result = ['url' => $url, 'name' => self::HostOf($url), 'homepage' => '', 'plugins' => [], 'error' => null, 'checked_at' => gmdate('Y-m-d H:i:s'), 'skipped' => 0];
        $answer = $this->http->Get($url, ['timeout' => 10, 'max' => self::MAX_SOURCE_BYTES]);
        if (!$answer['ok'])
            return ['error' => $answer['status'] === 0 ? 'no answer (' . ($answer['error'] ?? 'unreachable') . ').' : "the server answered {$answer['status']}."] + $result;
        $parsed = self::Parse($answer['json'], $url);
        return is_string($parsed) ? ['error' => $parsed] + $result : $parsed + $result;
    }

    /**
     * A source's JSON, checked: ['name', 'homepage', 'plugins' => [...], 'skipped' => listings left out], or why it
     * isn't a source. Listings that are wrong are left out (counted), not the whole source.
     */
    public static function Parse(mixed $json, string $url): array|string
    {
        if (!is_array($json) || !is_array($json['plugins'] ?? null))
            return 'it isn\'t a plugin list (JSON with "plugins").';
        if ((int)($json['xepress-plugins'] ?? self::FORMAT) > self::FORMAT)
            return 'it\'s written for a newer xepress: update this site to read it.';
        $text = fn(array $a, string $key, int $max) => is_string($a[$key] ?? null) ? mb_substr(trim($a[$key]), 0, $max) : '';
        $plugins = [];
        $skipped = 0;
        foreach (array_slice($json['plugins'], 0, self::MAX_PLUGINS) as $item)
        {
            $slug = is_array($item) ? $text($item, 'slug', 40) : '';
            $name = is_array($item) ? $text($item, 'name', 60) : '';
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $slug) || in_array($slug, PluginInfo::RESERVED, true) || $name === '' || isset($plugins[$slug]))
            {
                $skipped++;
                continue;
            }
            $versions = [];
            foreach (array_slice(is_array($item['versions'] ?? null) ? $item['versions'] : [], 0, self::MAX_VERSIONS) as $v)
            {
                $version = is_array($v) ? self::Version($v, $url) : null;
                if ($version === null || isset($versions[$version['version']]))
                    continue;
                $versions[$version['version']] = $version;
            }
            if ($versions === [])
            {
                $skipped++;
                continue;
            }
            $homepage = $text($item, 'homepage', 200);
            $plugins[$slug] = ['slug' => $slug, 'name' => $name, 'description' => $text($item, 'description', 500), 'author' => $text($item, 'author', 80),
                'homepage' => self::SafeUrl($homepage) ? $homepage : '', 'versions' => array_values($versions)];
        }
        $name = $text($json, 'name', 80);
        $homepage = $text($json, 'homepage', 200);
        return ['name' => $name !== '' ? $name : self::HostOf($url), 'homepage' => self::SafeUrl($homepage) ? $homepage : '',
            'plugins' => array_values($plugins), 'skipped' => $skipped];
    }

    private static function Version(array $v, string $source): ?array
    {
        $version = is_string($v['version'] ?? null) ? trim($v['version']) : '';
        $sha = is_string($v['sha256'] ?? null) ? strtolower(trim($v['sha256'])) : '';
        $download = is_string($v['download'] ?? null) ? self::Resolve(trim($v['download']), $source) : null;
        if (!preg_match('/^v?\d+(\.\d+){0,2}(-[0-9A-Za-z.]+)?$/', $version) || !preg_match('/^[0-9a-f]{64}$/', $sha) || $download === null)
            return null;
        try
        {
            $requires = Requires::Parse($v['requires'] ?? null, 'listing');
        }
        catch (PluginException)
        {
            return null;
        }
        $released = is_string($v['released'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v['released']) ? substr($v['released'], 0, 10) : '';
        return ['version' => ltrim($version, 'v'), 'stable' => ($v['stable'] ?? true) !== false && !str_contains($version, '-'),
            'requires' => $requires, 'download' => $download, 'sha256' => $sha, 'released' => $released,
            'notes' => is_string($v['notes'] ?? null) ? mb_substr(trim($v['notes']), 0, 1000) : ''];
    }

    /** A download address: https://… as it is, or a path next to the source's file ("boards-1.2.0.zip"). */
    private static function Resolve(string $download, string $source): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $download))
            return self::SafeUrl($download) ? $download : null;
        if ($download === '' || str_starts_with($download, '//') || str_contains($download, '..') || preg_match('#[\s\\\\?\#]#', $download))
            return null;
        $parts = parse_url($source);
        $origin = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($download, '/'))
            return $origin . $download;
        $folder = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');
        return $origin . $folder . $download;
    }

    public static function SafeUrl(string $url): bool
    {
        return strlen($url) <= 500 && preg_match('#^https://[a-z0-9.-]+(:\d+)?(/[^\s<>"\'\\\\]*)?$#i', $url) === 1;
    }

    private static function HostOf(string $url): string
    {
        return (string)(parse_url($url, PHP_URL_HOST) ?: $url);
    }

    // endregion

    // region Hosting one

    /**
     * A marketplace list for a folder of plugin .zips (bin/xepress plugin market <folder>): every zip's plugin.json
     * (name, version, requires...) and sha256, downloads next to the list. What $existing already says (notes, release
     * dates, "stable": false, versions whose zips are gone elsewhere) is kept; a zip's own facts win.
     * @return array{list: array, added: list<string>}
     */
    public static function Build(string $folder, array $existing = [], string $name = ''): array
    {
        $plugins = [];
        foreach (is_array($existing['plugins'] ?? null) ? $existing['plugins'] : [] as $item)
            if (is_array($item) && is_string($item['slug'] ?? null))
                $plugins[$item['slug']] = $item;
        $added = [];
        $zips = glob(rtrim($folder, '/') . '/*.zip') ?: [];
        sort($zips);
        foreach ($zips as $file)
        {
            $manifest = self::ManifestIn($file);
            if ($manifest === null)
                throw new PluginException(basename($file) . ' has no plugin.json (at its top, or in one folder).');
            [$data, $folder] = $manifest;
            $slug = PluginPackage::Slug($data, $folder);
            $version = is_string($data['version'] ?? null) ? trim($data['version']) : '';
            if (!preg_match('/^v?\d+(\.\d+){0,2}(-[0-9A-Za-z.]+)?$/', $version))
                throw new PluginException(basename($file) . ': plugin.json needs a "version" like "1.2.0".');
            $requires = Requires::Parse($data['requires'] ?? null, $slug);
            $plugin = ($plugins[$slug] ?? []) + ['slug' => $slug, 'versions' => []];
            foreach (['name', 'description', 'author', 'homepage'] as $key)
                if (is_string($data[$key] ?? null) && trim($data[$key]) !== '')
                    $plugin[$key] = trim($data[$key]);
            $versions = [];
            foreach ($plugin['versions'] as $v)
                if (is_array($v) && is_string($v['version'] ?? null))
                    $versions[ltrim($v['version'], 'v')] = $v;
            $key = ltrim($version, 'v');
            $before = $versions[$key] ?? null;
            $versions[$key] = ['version' => $key] + ($before ?? []) + ['stable' => !str_contains($key, '-'), 'released' => gmdate('Y-m-d', (int)filemtime($file)), 'notes' => ''];
            $versions[$key] = array_merge(['version' => null, 'stable' => null, 'requires' => null, 'download' => null, 'sha256' => null],
                $versions[$key], ['requires' => (object)$requires, 'download' => basename($file), 'sha256' => hash_file('sha256', $file)]);
            if ($before === null)
                $added[] = "$slug $key";
            uksort($versions, fn($a, $b) => Requires::Compare($b, $a));
            $plugin['versions'] = array_values($versions);
            $plugins[$slug] = array_merge(['slug' => null, 'name' => null, 'description' => null, 'author' => null, 'homepage' => null],
                array_diff_key($plugin, ['versions' => 1]), ['versions' => $plugin['versions']]);
            $plugins[$slug] = array_filter($plugins[$slug], fn($v) => $v !== null);
        }
        ksort($plugins);
        $list = ['xepress-plugins' => self::FORMAT, 'name' => $name !== '' ? $name : (string)($existing['name'] ?? 'My plugins')]
            + array_diff_key($existing, ['plugins' => 1, 'name' => 1, 'xepress-plugins' => 1]) + ['plugins' => array_values($plugins)];
        return ['list' => $list, 'added' => $added];
    }

    /** [plugin.json as an array, the folder it's in ('' at the top)] or null. */
    private static function ManifestIn(string $file): ?array
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true)
            return null;
        try
        {
            foreach (['plugin.json'] as $top)
                if (($text = $zip->getFromName($top)) !== false)
                    return is_array($data = json_decode($text, true)) ? [$data, ''] : null;
            for ($i = 0; $i < $zip->numFiles; $i++)
            {
                $path = (string)$zip->getNameIndex($i);
                if (preg_match('#^([^/]+)/plugin\.json$#', $path, $m))
                    return is_array($data = json_decode((string)$zip->getFromIndex($i), true)) ? [$data, $m[1]] : null;
            }
            return null;
        }
        finally
        {
            $zip->close();
        }
    }

    // endregion

    // region What's remembered

    /** What the sources said last time, without asking: [url => entry]. */
    public function Known(): array
    {
        $known = json_decode((string)@file_get_contents("$this->storage/" . self::CACHE_FILE), true);
        return is_array($known) ? $known : [];
    }

    private function Remember(string $url, array $entry): void
    {
        $this->Save([$url => $entry] + $this->Known());
    }

    private function Save(array $known): void
    {
        $file = "$this->storage/" . self::CACHE_FILE;
        if (!is_dir(dirname($file)))
            @mkdir(dirname($file), 0775, true);
        @file_put_contents($file, json_encode($known, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    // endregion
}
