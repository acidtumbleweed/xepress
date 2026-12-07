<?php

namespace Xepress\Theme;

use Acidtumbleweed\Phpxe\Compiler\Compiler;
use Acidtumbleweed\Phpxe\Compiler\CompilerConfiguration;
use Xepress\Config;

/**
 * Every theme the site has, where they live, and building them.
 *
 *   themes/<slug>/           themes that ship with xepress (read-only here: copy one to change it)
 *   storage/themes/<slug>/   themes the owner installed, copied or edited in the admin
 *   build/themes/<slug>/     each theme's compiled pages: views/site/* drawn by that theme
 *
 * Each theme is compiled on its own, so switching themes needs no rebuild, and a theme whose templates don't compile
 * never replaces its last good build: the site keeps working while it's fixed.
 */
final class Themes
{
    public const DEFAULT = 'default';

    /** Files the theme editor can open and save. */
    public const EDITABLE = ['html', 'css', 'js', 'json', 'md', 'txt', 'svg'];

    /** Asset types served from a theme's assets/ folder. */
    public const ASSET_TYPES = [
        'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'json' => 'application/json',
        'txt' => 'text/plain; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif', 'ico' => 'image/x-icon',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
    ];

    public const MAX_FILE = 512 * 1024;

    /** @var array<string, Theme|ThemeException>|null */
    private ?array $all = null;

    public function __construct(private readonly Config $config) {}

    public function BundledDirectory(): string
    {
        return $this->config->root . '/themes';
    }

    public function InstalledDirectory(): string
    {
        return $this->config->storage . '/themes';
    }

    // region Finding themes

    /**
     * Every theme folder: a Theme, or the ThemeException saying why the folder isn't a working theme.
     *
     * @return array<string, Theme|ThemeException> by slug, bundled first
     */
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
                    $this->all[$slug] = Theme::Load($directory, $bundled);
                }
                catch (ThemeException $e)
                {
                    $this->all[$slug] = $e;
                }
            }
        }
        return $this->all;
    }

    public function Get(string $slug): ?Theme
    {
        $theme = $this->All()[$slug] ?? null;
        return $theme instanceof Theme ? $theme : null;
    }

    public function Forget(): void
    {
        $this->all = null;
    }

    /** True when a folder name is free for a new theme. */
    public function Available(string $slug): bool
    {
        return Theme::ValidSlug($slug) && !is_dir($this->BundledDirectory() . "/$slug") && !is_dir($this->InstalledDirectory() . "/$slug");
    }

    /** A free slug based on $name ("My theme" -> my-theme, my-theme-2 ...). */
    public function FreeSlug(string $name): string
    {
        $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'theme';
        $base = substr($base, 0, 32);
        for ($slug = $base, $n = 2; !$this->Available($slug); $n++)
            $slug = "$base-$n";
        return $slug;
    }

    // endregion

    // region Building

    public function BuildDirectory(string $slug): string
    {
        return $this->config->Build() . "/themes/$slug";
    }

    public function IsBuilt(string $slug): bool
    {
        return is_file($this->BuildDirectory($slug) . '/home.php');
    }

    /** The last build error of a theme (its live build is then the one before), or null. */
    public function BuildError(string $slug): ?string
    {
        $file = $this->config->Build() . "/themes/$slug.error";
        return is_file($file) ? (string)file_get_contents($file) : null;
    }

    /** Forgets a theme's last build error (when the theme itself is gone). */
    public function ClearError(string $slug): void
    {
        @unlink($this->config->Build() . "/themes/$slug.error");
    }

    /** A version for asset URLs that changes whenever the theme is built, so browsers fetch the new files. */
    public function AssetVersion(string $slug): string
    {
        $file = $this->BuildDirectory($slug) . '/theme.stamp';
        return is_file($file) ? trim((string)file_get_contents($file)) : '0';
    }

    /**
     * Site variables some pages don't set, with the value they have there (compiled into every theme). Themes without
     * page.html draw pages with article.html, which may place {comments}: pages have none.
     */
    public const DEFAULTS = ['comments' => ''];

    /**
     * Compiles views/site/* with this theme into build/themes/<slug>. The new build replaces the old one only when
     * everything compiled.
     *
     * @return array{pages: int, ms: int}
     * @throws ThemeException with the compiler's message (file and line) when the templates don't compile
     */
    public function Build(Theme $theme): array
    {
        $start = hrtime(true);
        $root = $this->config->root;
        $themesBuild = $this->config->Build() . '/themes';
        if (!is_dir($themesBuild) && !@mkdir($themesBuild, 0775, true))
            throw new ThemeException("Can't create $themesBuild: make build/ writable by the web server (see Admin → Tools).");
        $errorFile = "$themesBuild/$theme->slug.error";

        try
        {
            $problems = [...$theme->Problems(), ...$this->UnknownSettings($theme)];
            if ($problems !== [])
                throw new ThemeException(implode(' ', $problems));

            $configuration = CompilerConfiguration::FromArray(['plugins' => false, 'componentDirectory' => 'views/site-components',
                'defaults' => self::DEFAULTS], $root);
            if (is_dir("$theme->directory/components"))
                $configuration->DiscoverComponents("$theme->directory/components", false, 'theme-');
            if (is_dir("$theme->directory/overrides"))
                $configuration->DiscoverComponents("$theme->directory/overrides");
            // Enabled plugins' components, so owners can place them in articles, pages and regions with any theme.
            $pluginComponents = [];
            foreach ((new \Xepress\Plugin\Plugins($this->config))->ComponentDirectories() as $directory => $prefix)
            {
                $configuration->DiscoverComponents($directory, false, $prefix);
                foreach (\Xepress\Support\Files::Glob("$directory/*.html") ?: [] as $file)
                    $pluginComponents[] = $prefix . basename($file, '.html');
            }

            $temporary = "$themesBuild/.$theme->slug-" . bin2hex(random_bytes(4));
            try
            {
                $compiler = new Compiler($configuration);
                foreach ($pluginComponents as $component)   // compiled even when no page uses them yet
                    $compiler->CompileComponent($component);
                $built = $compiler->Build("$root/views/site", $temporary);
            }
            catch (\Throwable $e)
            {
                self::Remove($temporary);
                throw new ThemeException(self::Readable($e->getMessage(), $theme), 0, $e);
            }
            file_put_contents("$temporary/theme.stamp", self::Stamp($temporary, $theme->directory));

            // Swap the new build in.
            $target = $this->BuildDirectory($theme->slug);
            $old = null;
            if (is_dir($target))
            {
                $old = "$themesBuild/.$theme->slug-old-" . bin2hex(random_bytes(4));
                rename($target, $old);
            }
            rename($temporary, $target);
            if ($old !== null)
                self::Remove($old);
            if (function_exists('opcache_invalidate'))
            {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS)) as $file)
                    if ($file->getExtension() === 'php')
                        @opcache_invalidate($file->getPathname(), true);
            }
            @unlink($errorFile);
            return ['pages' => count($built), 'ms' => (int)((hrtime(true) - $start) / 1e6)];
        }
        catch (ThemeException $e)
        {
            @file_put_contents($errorFile, $e->getMessage());
            throw $e;
        }
    }

    /**
     * The asset version of a build: a hash of what was compiled and of the theme's own files (theme.json, components,
     * assets), so it changes exactly when something a browser may have cached changes. The same theme built on two
     * machines gets the same stamp (a deploy doesn't re-upload it, browsers keep their copies).
     */
    public static function Stamp(string $build, string $themeDirectory): string
    {
        $hash = hash_init('sha1');
        foreach (['build' => $build, 'theme' => $themeDirectory] as $label => $dir)
        {
            if (!is_dir($dir))
                continue;
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file)
                if ($file->isFile() && $file->getFilename() !== 'theme.stamp')
                    $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            sort($files, SORT_STRING);
            foreach ($files as $path)
                hash_update($hash, "$label/$path\0" . sha1_file("$dir/$path") . "\n");
        }
        return substr(hash_final($hash), 0, 12);
    }

    /**
     * Builds every theme. @return array<string, string> slug => what happened (built in N ms / the error)
     */
    public function BuildAll(): array
    {
        $results = [];
        foreach ($this->All() as $slug => $theme)
        {
            if ($theme instanceof ThemeException)
            {
                $results[$slug] = 'not a working theme: ' . $theme->getMessage();
                continue;
            }
            try
            {
                $done = $this->Build($theme);
                $results[$slug] = "built in {$done['ms']} ms";
            }
            catch (ThemeException $e)
            {
                $results[$slug] = 'FAILED: ' . $e->getMessage();
            }
        }
        return $results;
    }

    /**
     * Templates that use a setting theme.json doesn't have ({theme[x]} with no "x" in its settings) would stop the
     * site with an error on every page, so they don't build. {theme[x?]}, optional, is fine.
     *
     * @return string[]
     */
    public function UnknownSettings(Theme $theme): array
    {
        $known = array_fill_keys([...Fields::RESERVED, ...array_column($theme->settings, 'key')], true);
        foreach ($theme->settings as $field)
            if ($field['type'] === 'image')
                $known[$field['key'] . '_alt'] = true;

        $problems = [];
        foreach (['components', 'overrides'] as $folder)
        {
            foreach (\Xepress\Support\Files::Glob("$theme->directory/$folder/*.html") ?: [] as $file)
            {
                preg_match_all('/\{theme\[([A-Za-z0-9_]+)\](\?)?\}/', (string)file_get_contents($file), $matches, PREG_SET_ORDER);
                foreach ($matches as $m)
                    if (!isset($known[$m[1]]) && ($m[2] ?? '') === '')
                        $problems["$folder/" . basename($file) . $m[1]] = "$folder/" . basename($file) . " uses {theme[{$m[1]}]}, but theme.json has no setting \"{$m[1]}\": add it, or write {theme[{$m[1]}]?}.";
            }
        }
        return array_values($problems);
    }

    /** Compiler messages name temporary or absolute paths: make them about the theme's own files. */
    private static function Readable(string $message, Theme $theme): string
    {
        return str_replace([$theme->directory . '/', dirname(__DIR__, 2) . '/'], ['', ''], $message);
    }

    // endregion

    // region Copying, deleting

    /**
     * Copies a theme into storage/themes as a new theme the owner can change. Returns the copy (built).
     */
    public function Copy(Theme $theme, string $name): Theme
    {
        $name = trim($name) !== '' ? mb_substr(trim($name), 0, 60) : "$theme->name (copy)";
        $slug = $this->FreeSlug($name);
        $target = $this->InstalledDirectory() . "/$slug";
        if (!is_dir($this->InstalledDirectory()) && !@mkdir($this->InstalledDirectory(), 0775, true))
            throw new ThemeException("Can't create " . $this->InstalledDirectory() . ': make storage/ writable by the web server.');
        self::CopyDirectory($theme->directory, $target);

        $manifest = json_decode((string)file_get_contents("$target/theme.json"), true) ?: [];
        $manifest['name'] = $name;
        $manifest['description'] = trim(($manifest['description'] ?? '') . " Based on $theme->name $theme->version.");
        file_put_contents("$target/theme.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        $this->Forget();
        $copy = $this->Get($slug) ?? throw new ThemeException("The copy in $target isn't a valid theme.");
        $this->Build($copy);
        return $copy;
    }

    /** Deletes an installed theme and its build. Themes that ship with xepress can't be deleted. */
    public function Delete(string $slug): void
    {
        if (!Theme::ValidSlug($slug) || !is_dir($this->InstalledDirectory() . "/$slug"))
            throw new ThemeException('Only themes you installed or copied can be deleted.');
        self::Remove($this->InstalledDirectory() . "/$slug");
        self::Remove($this->BuildDirectory($slug));
        $this->ClearError($slug);
        $this->Forget();
    }

    // endregion

    // region Files (the theme editor)

    /** @return array<int, array{path: string, size: int, editable: bool}> every file, sorted by folder */
    public function Files(Theme $theme): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($theme->directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file)
        {
            $path = substr($file->getPathname(), strlen($theme->directory) + 1);
            if (str_contains($path, '/.') || str_starts_with($path, '.'))
                continue;
            $files[] = ['path' => $path, 'size' => $file->getSize(), 'editable' => in_array(strtolower($file->getExtension()), self::EDITABLE, true)];
        }
        usort($files, fn($a, $b) => [substr_count($a['path'], '/') > 0, $a['path']] <=> [substr_count($b['path'], '/') > 0, $b['path']]);
        return $files;
    }

    /** @throws ThemeException */
    public function ReadFile(Theme $theme, string $path): string
    {
        $file = $this->EditablePath($theme, $path);
        if (!is_file($file))
            throw new ThemeException("$path doesn't exist.");
        return (string)file_get_contents($file);
    }

    /**
     * Saves a file of an installed theme (and creates folders). Themes that ship with xepress are read-only: copy one.
     *
     * @throws ThemeException
     */
    public function WriteFile(Theme $theme, string $path, string $contents): void
    {
        if ($theme->bundled)
            throw new ThemeException("$theme->name ships with xepress, so it can't be changed here (updates would undo your work). Make a copy and edit that.");
        if (strlen($contents) > self::MAX_FILE)
            throw new ThemeException("$path is too large (at most " . (self::MAX_FILE / 1024) . ' KB).');
        $file = $this->EditablePath($theme, $path);
        if ($path === 'theme.json')
        {
            $data = json_decode($contents, true);
            if (!is_array($data))
                throw new ThemeException('theme.json isn\'t valid JSON: ' . json_last_error_msg() . '. Not saved.');
            Theme::FromManifest($data, $theme->slug, $theme->directory, false);   // throws when the manifest is wrong
        }
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0775, true))
            throw new ThemeException("Can't create the folder for $path.");
        if (@file_put_contents($file, str_replace("\r\n", "\n", $contents), LOCK_EX) === false)
            throw new ThemeException("Can't write $path: make storage/themes writable by the web server.");
        $this->Forget();
    }

    /** @throws ThemeException */
    public function DeleteFile(Theme $theme, string $path): void
    {
        if ($theme->bundled)
            throw new ThemeException("$theme->name ships with xepress, so its files can't be deleted.");
        if ($path === 'theme.json' || in_array($path, array_map(fn($c) => "components/$c.html", Theme::REQUIRED), true))
            throw new ThemeException("$path is required, so it can't be deleted.");
        $file = $this->EditablePath($theme, $path);
        if (is_file($file))
            unlink($file);
        $this->Forget();
    }

    /** Where an editable file lives, or an exception when $path isn't one the editor may touch. */
    private function EditablePath(Theme $theme, string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $allowedRoot = in_array($path, ['theme.json', 'README.md'], true);
        $inFolder = (bool)preg_match('#^(components|overrides|assets)/#', $path);
        if (!Theme::SafePath($path) || !in_array($extension, self::EDITABLE, true) || (!$allowedRoot && !$inFolder))
            throw new ThemeException("\"$path\" isn't a file the editor can open: use components/, overrides/ or assets/ and one of: ." . implode(', .', self::EDITABLE) . '.');
        if (str_starts_with($path, 'components/') || str_starts_with($path, 'overrides/'))
        {
            if ($extension !== 'html')
                throw new ThemeException('components/ and overrides/ hold .html templates only.');
            if (!preg_match('#^[a-z0-9-]+\.html$#', basename($path)))
                throw new ThemeException('Component names are lower-case letters, digits and dashes, like article-card.html.');
        }
        return "$theme->directory/$path";
    }

    // endregion

    // region Assets

    /**
     * A file in a theme's assets/ folder to send to a browser, or null.
     *
     * @return array{file: string, type: string}|null
     */
    public function Asset(string $slug, string $path): ?array
    {
        $theme = $this->Get($slug);
        $type = self::ASSET_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        if ($theme === null || $type === null || !Theme::SafePath($path))
            return null;
        $file = "$theme->directory/assets/$path";
        $real = \Xepress\Support\Files::Real($file);
        $folder = \Xepress\Support\Files::Real("$theme->directory/assets");
        if ($real === false || $folder === false || !str_starts_with($real, $folder . '/') || !is_file($real))
            return null;
        return ['file' => $real, 'type' => $type];
    }

    // endregion

    // region File helpers

    public static function CopyDirectory(string $from, string $to): void
    {
        if (!is_dir($to) && !@mkdir($to, 0775, true))
            throw new ThemeException("Can't create $to.");
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item)
        {
            $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
            if ($item->isLink())
                continue;
            if ($item->isDir())
                @mkdir($target, 0775, true);
            else
                copy($item->getPathname(), $target);
        }
    }

    public static function Remove(string $path): void
    {
        if (is_link($path) || is_file($path))
        {
            @unlink($path);
            return;
        }
        if (!is_dir($path))
            return;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item)
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($path);
    }

    // endregion
}
