<?php

namespace Xepress\Plugin;

use Acidtumbleweed\Phpxe\Compiler\Compiler;
use Acidtumbleweed\Phpxe\Compiler\CompilerConfiguration;
use Xepress\Config;
use Xepress\Theme\Themes;

/**
 * Every plugin the site has, which are enabled, and loading them.
 *
 *   plugins/<slug>/             plugins that ship with xepress (off until enabled)
 *   storage/plugins/<slug>/     plugins the owner installed
 *   storage/plugins.json        { "enabled": [slugs], "errors": { slug: why it was switched off } }
 *   build/plugins/<slug>/       a plugin's compiled admin pages
 *
 * The enabled list is a file, not a database row, so a plugin that breaks the site can be switched off on the server
 * (edit the file, or set XEPRESS_SAFE_MODE=1 / 'safe_mode' => true in storage/config.php to load none).
 */
final class Plugins
{
    /** @var array<string, PluginInfo|PluginException>|null */
    private ?array $all = null;
    private static array $autoloaded = [];

    public function __construct(private readonly Config $config) {}

    public function Config(): Config
    {
        return $this->config;
    }

    public function BundledDirectory(): string
    {
        return $this->config->root . '/plugins';
    }

    public function InstalledDirectory(): string
    {
        return $this->config->storage . '/plugins';
    }

    /** @return array<string, PluginInfo|PluginException> */
    public function All(): array
    {
        if ($this->all !== null)
            return $this->all;
        $this->all = [];
        foreach ([[$this->BundledDirectory(), true], [$this->InstalledDirectory(), false]] as [$root, $bundled])
        {
            foreach (\Xepress\Support\Files::Glob("$root/*", GLOB_ONLYDIR) ?: [] as $directory)
            {
                $slug = basename($directory);
                if (isset($this->all[$slug]) || str_starts_with($slug, '.'))
                    continue;
                try
                {
                    $this->all[$slug] = PluginInfo::Load($directory, $bundled);
                }
                catch (PluginException $e)
                {
                    $this->all[$slug] = $e;
                }
            }
        }
        ksort($this->all);
        return $this->all;
    }

    public function Get(string $slug): ?PluginInfo
    {
        $plugin = $this->All()[$slug] ?? null;
        return $plugin instanceof PluginInfo ? $plugin : null;
    }

    public function Forget(): void
    {
        $this->all = null;
    }

    // region Enabled or not

    /** True when no plugin may load: XEPRESS_SAFE_MODE=1, or 'safe_mode' => true in storage/config.php. */
    public function SafeMode(): bool
    {
        return $this->config->SafeMode();
    }

    /** @return array{enabled: string[], errors: array<string, string>} */
    public function State(): array
    {
        $file = $this->config->storage . '/plugins.json';
        $state = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        return [
            'enabled' => array_values(array_filter((array)($state['enabled'] ?? []), 'is_string')),
            'errors' => array_filter((array)($state['errors'] ?? []), 'is_string'),
        ];
    }

    private function SaveState(array $state): void
    {
        $file = $this->config->storage . '/plugins.json';
        $state['enabled'] = array_values(array_unique($state['enabled']));
        if (@file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX) === false)
            throw new PluginException("Can't write $file: make storage/ writable by the web server.");
    }

    /** @return PluginInfo[] the plugins that load (none in safe mode) */
    public function Enabled(): array
    {
        if ($this->SafeMode())
            return [];
        $enabled = [];
        foreach ($this->State()['enabled'] as $slug)
            if (($plugin = $this->Get($slug)) !== null)
                $enabled[$slug] = $plugin;
        return $enabled;
    }

    public function IsEnabled(string $slug): bool
    {
        return in_array($slug, $this->State()['enabled'], true);
    }

    public function Error(string $slug): ?string
    {
        return $this->State()['errors'][$slug] ?? null;
    }

    /** Switches a plugin on, checking it loads, then compiles its templates into the themes and its admin pages. */
    public function Enable(PluginInfo $plugin): void
    {
        $this->Instantiate($plugin);   // throws PluginException when its code doesn't load
        $state = $this->State();
        $state['enabled'][] = $plugin->slug;
        unset($state['errors'][$plugin->slug]);
        $this->SaveState($state);
        try
        {
            $this->Rebuild($plugin);
        }
        catch (PluginException $e)
        {
            $this->Disable($plugin->slug);   // all or nothing: it stays off until its templates compile
            throw $e;
        }
    }

    public function Disable(string $slug, ?string $error = null): void
    {
        $state = $this->State();
        $state['enabled'] = array_values(array_diff($state['enabled'], [$slug]));
        if ($error !== null)
            $state['errors'][$slug] = mb_substr($error, 0, 1000);
        else
            unset($state['errors'][$slug]);
        $this->SaveState($state);
        if ($error === null)
            $this->RebuildThemes();
    }

    /** Deletes an installed plugin (not one that ships with xepress), its build, its switch, its database and pictures. */
    public function Delete(string $slug): void
    {
        $plugin = $this->Get($slug);
        if ($plugin === null || $plugin->bundled)
            throw new PluginException('Only plugins you installed can be deleted.');
        $this->Disable($slug);
        Themes::Remove($plugin->directory);
        Themes::Remove($this->AdminBuildDirectory($slug));
        Store::Remove($this->config->storage, $slug);
        // Pictures its members uploaded (Api::StoreImage).
        $pictures = $this->config->Uploads() . "/plugins/$slug";
        if (is_dir($pictures))
        {
            $bytes = \Xepress\Storage\Quota::Count($pictures);
            Themes::Remove($pictures);
            (new \Xepress\Storage\Quota($this->config))->Removed($bytes);
        }
        @unlink($this->InstalledDirectory() . "/.$slug.files.json");
        $this->Forget();
    }

    // endregion

    // region Loading

    /**
     * Loads every enabled plugin and lets it register what it adds. A plugin that fails (an exception, a syntax error
     * in its PHP) is switched off with the reason, and the rest of the site carries on.
     *
     * @param callable(PluginInfo): Api $api
     */
    public function Boot(Registry $registry, callable $api): void
    {
        foreach ($this->Enabled() as $plugin)
        {
            try
            {
                $instance = $this->Instantiate($plugin);
                $instance->Register($api($plugin));
                $registry->plugins[$plugin->slug] = $plugin;
            }
            catch (\Throwable $e)
            {
                // Forget anything it registered before failing.
                foreach ($registry->components as $key => $component)
                    if ($component['slug'] === $plugin->slug)
                        unset($registry->components[$key]);
                unset($registry->adminPages[$plugin->slug], $registry->settings[$plugin->slug]);
                $registry->routes = array_values(array_filter($registry->routes, fn($r) => $r['slug'] !== $plugin->slug));
                $why = $e instanceof PluginException ? $e->getMessage() : $e::class . ': ' . $e->getMessage() . ' (' . str_replace($plugin->directory . '/', '', $e->getFile()) . ':' . $e->getLine() . ')';
                error_log("xepress: switched the plugin {$plugin->slug} off: $why");
                try
                {
                    $this->Disable($plugin->slug, $why);
                }
                catch (PluginException)
                {
                    // storage/ not writable: it stays off for this request at least.
                }
            }
        }
    }

    /** Loads a plugin's main class (with its autoload) and makes one. @throws PluginException */
    public function Instantiate(PluginInfo $plugin): Plugin
    {
        if (($problems = $plugin->Problems()) !== [])
            throw new PluginException("$plugin->name $plugin->version can't run on this site. " . implode(' ', $problems));
        if ($plugin->main === '')
            return new class implements Plugin { public function Register(Api $api): void {} };   // templates only
        $this->Autoload($plugin);
        try
        {
            if (!class_exists($plugin->main))
                throw new PluginException("{$plugin->slug}: the class {$plugin->main} (plugin.json \"main\") wasn't found. Check \"autoload\".");
            $instance = new ($plugin->main)();
        }
        catch (PluginException $e)
        {
            throw $e;
        }
        catch (\Throwable $e)
        {
            throw new PluginException("{$plugin->slug} doesn't load: " . $e->getMessage() . ' (' . str_replace($plugin->directory . '/', '', $e->getFile()) . ':' . $e->getLine() . ')', 0, $e);
        }
        if (!$instance instanceof Plugin)
            throw new PluginException("{$plugin->slug}: {$plugin->main} must implement Xepress\\Plugin\\Plugin.");
        return $instance;
    }

    private function Autoload(PluginInfo $plugin): void
    {
        foreach ($plugin->autoload as $prefix => $folder)
        {
            if (isset(self::$autoloaded[$prefix]))
                continue;
            self::$autoloaded[$prefix] = true;
            spl_autoload_register(static function (string $class) use ($prefix, $folder): void {
                if (!str_starts_with($class, $prefix))
                    return;
                $file = $folder . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                $real = \Xepress\Support\Files::Real($file);
                $base = \Xepress\Support\Files::Real($folder);
                if ($real !== false && $base !== false && str_starts_with($real, $base . '/'))
                    require_once $real;
            });
        }
    }

    // endregion

    // region Building (the admin compiler)

    /** @return array<string, string> component folder => prefix, for every enabled plugin with components */
    public function ComponentDirectories(): array
    {
        $directories = [];
        foreach ($this->Enabled() as $plugin)
            if ($plugin->HasComponents())
                $directories[$plugin->directory . '/components'] = $plugin->Prefix();
        return $directories;
    }

    public function AdminBuildDirectory(string $slug): string
    {
        return $this->config->Build() . "/plugins/$slug";
    }

    /** Compiles a plugin's admin/ pages (with the admin's components and its own) into build/plugins/<slug>. */
    public function BuildAdmin(PluginInfo $plugin): int
    {
        if (!$plugin->HasAdminViews())
            return 0;
        $configuration = CompilerConfiguration::FromFile($this->config->root . '/phpxe.json');
        if ($plugin->HasComponents())
            $configuration->DiscoverComponents($plugin->directory . '/components', false, $plugin->Prefix());
        // Like a theme: compiled into a fresh folder, then swapped in, so a failed build never replaces a working one
        // and only build/plugins itself has to be writable (not folders an earlier build left, maybe by another user).
        $target = $this->AdminBuildDirectory($plugin->slug);
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0775, true))
            throw new PluginException("Can't create $parent: make build/ writable by the web server (see Admin → Tools).");
        if (!is_writable($parent))
            throw new PluginException("Can't write to $parent. It must be writable by the web server and by whoever runs "
                . 'commands: sudo chgrp -R www-data build && sudo chmod -R g+rwX build');
        $temporary = "$parent/.$plugin->slug-" . bin2hex(random_bytes(4));
        try
        {
            $built = (new Compiler($configuration))->Build($plugin->directory . '/admin', $temporary);
        }
        catch (\Throwable $e)
        {
            Themes::Remove($temporary);
            throw new PluginException("{$plugin->slug}'s admin pages don't compile: " . str_replace([$plugin->directory . '/', $temporary], ['', $target], $e->getMessage()), 0, $e);
        }
        $old = null;
        if (is_dir($target))
        {
            $old = "$parent/.$plugin->slug-old-" . bin2hex(random_bytes(4));
            if (!@rename($target, $old))
            {
                Themes::Remove($temporary);
                throw new PluginException("Can't replace $target: make build/plugins writable by the web server and by you (see Admin → Tools).");
            }
        }
        rename($temporary, $target);
        if ($old !== null)
            Themes::Remove($old);
        if (function_exists('opcache_invalidate'))
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS)) as $file)
                if ($file->getExtension() === 'php')
                    @opcache_invalidate($file->getPathname(), true);
        return count($built);
    }

    /** Rebuilds the themes (so they include the enabled plugins' components) and, given one, its admin pages. */
    public function Rebuild(?PluginInfo $plugin = null): array
    {
        $results = $this->RebuildThemes();
        if ($plugin !== null)
            $results["plugin {$plugin->slug}"] = $this->BuildAdmin($plugin) . ' admin pages';
        return $results;
    }

    public function RebuildThemes(): array
    {
        return (new Themes($this->config))->BuildAll();
    }

    // endregion

    // region Assets

    /** A version for asset URLs: changes when the plugin's version, plugin.json or any file in assets/ changes. */
    public static function AssetVersion(PluginInfo $plugin): string
    {
        static $versions = [];
        if (isset($versions[$plugin->directory]))
            return $versions[$plugin->directory];
        $newest = (int)@filemtime("$plugin->directory/plugin.json");
        if (is_dir("$plugin->directory/assets"))
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$plugin->directory/assets", \FilesystemIterator::SKIP_DOTS)) as $file)
                $newest = max($newest, $file->getMTime());
        return $versions[$plugin->directory] = substr(sha1($plugin->version . '|' . $newest), 0, 10);
    }

    /** @return array{file: string, type: string}|null a file in an enabled plugin's assets/ folder */
    public function Asset(string $slug, string $path): ?array
    {
        $plugin = $this->Enabled()[$slug] ?? null;
        $type = Themes::ASSET_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        if ($plugin === null || $type === null || str_contains($path, '..'))
            return null;
        $real = \Xepress\Support\Files::Real("$plugin->directory/assets/$path");
        $folder = \Xepress\Support\Files::Real("$plugin->directory/assets");
        if ($real === false || $folder === false || !str_starts_with($real, $folder . '/') || !is_file($real))
            return null;
        return ['file' => $real, 'type' => $type];
    }

    // endregion
}
