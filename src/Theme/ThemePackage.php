<?php

namespace Xepress\Theme;

/**
 * Themes as .zip files: checking and installing one that was submitted, and packing one up to download or share.
 *
 * A theme package holds only what a theme is made of: theme.json, templates (components/, overrides/: .html),
 * assets/ (CSS, scripts, images, fonts) and a README/LICENSE. Anything else, including PHP of any kind, is refused, so
 * installing a theme can never put code on the server: its templates are compiled by phpxe, which doesn't allow PHP.
 * Templates and scripts do run in visitors' browsers, so only install themes from people you trust.
 */
final class ThemePackage
{
    public const MAX_FILES = 300;
    public const MAX_BYTES = 25 * 1024 * 1024;   // unpacked
    public const MAX_ZIP = 20 * 1024 * 1024;

    private const ROOT_FILES = ['theme.json', 'README.md', 'README.txt', 'LICENSE', 'LICENSE.md', 'LICENSE.txt'];

    public function __construct(private readonly Themes $themes) {}

    /**
     * Checks a theme .zip and installs it into storage/themes/<slug>, then builds it. Nothing is left behind when
     * anything is wrong (including templates that don't compile).
     *
     * @param bool $replace Allow replacing an installed theme with the same name (an update).
     * @return array{theme: Theme, replaced: bool, checksum: string, size: int}
     * @throws ThemeException saying what's wrong
     */
    public function Install(string $zipFile, bool $replace = false): array
    {
        if (!class_exists(\ZipArchive::class))
            throw new ThemeException('This server\'s PHP has no zip support: install php-zip (for example: sudo apt install php-zip) and restart the web server.');
        $size = (int)@filesize($zipFile);
        if ($size === 0)
            throw new ThemeException('The file is empty.');
        if ($size > self::MAX_ZIP)
            throw new ThemeException('The file is too large (at most ' . (self::MAX_ZIP / 1024 / 1024) . ' MB).');

        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true)
            throw new ThemeException('That isn\'t a .zip file (or it\'s damaged).');
        try
        {
            [$files, $manifest] = $this->Read($zip);
            $slug = $this->Slug($manifest, $files['__folder'] ?? '');
            unset($files['__folder']);

            Theme::FromManifest($manifest, $slug, '', false);   // throws when theme.json is wrong

            $target = $this->themes->InstalledDirectory() . "/$slug";
            $existsBundled = is_dir($this->themes->BundledDirectory() . "/$slug");
            if ($existsBundled)
                throw new ThemeException("A built-in theme is already called \"$slug\": give your theme another name (\"slug\" in theme.json).");
            $replaced = is_dir($target);
            if ($replaced && !$replace)
                throw new ThemeException("A theme called \"$slug\" is already installed. Tick \"Replace\" to update it with this file.");

            // Unpack into a new folder next to the target, check it builds, then swap it in.
            $root = $this->themes->InstalledDirectory();
            if (!is_dir($root) && !@mkdir($root, 0775, true))
                throw new ThemeException("Can't create $root: make storage/ writable by the web server.");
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
                        throw new ThemeException("Couldn't unpack $path.");
                }
                $theme = Theme::Load($staging, false);
                $problems = $theme->Problems();
                if ($problems !== [])
                    throw new ThemeException('This isn\'t a complete theme: ' . implode(' ', $problems));
            }
            catch (\Throwable $e)
            {
                Themes::Remove($incoming);
                throw $e instanceof ThemeException ? $e : new ThemeException($e->getMessage(), 0, $e);
            }

            $old = null;
            if ($replaced)
            {
                $old = "$incoming/.old";
                rename($target, $old);
            }
            rename($staging, $target);
            $this->themes->Forget();
            $theme = $this->themes->Get($slug) ?? throw new ThemeException('The theme was unpacked but can\'t be loaded.');
            try
            {
                $this->themes->Build($theme);
            }
            catch (ThemeException $e)
            {
                // Put things back as they were.
                Themes::Remove($target);
                if ($old !== null)
                    rename($old, $target);
                else
                {
                    Themes::Remove($this->themes->BuildDirectory($slug));
                    $this->themes->ClearError($slug);
                }
                Themes::Remove($incoming);
                $this->themes->Forget();
                throw new ThemeException("The theme's templates don't compile, so it wasn't installed: " . $e->getMessage(), 0, $e);
            }
            Themes::Remove($incoming);
            return ['theme' => $theme, 'replaced' => $replaced, 'checksum' => hash_file('sha256', $zipFile), 'size' => $size];
        }
        finally
        {
            $zip->close();
        }
    }

    /**
     * The files to unpack (path => zip index) and theme.json. A zip may hold the theme at its root or in one folder.
     *
     * @return array{0: array<string, int|string>, 1: array}
     */
    private function Read(\ZipArchive $zip): array
    {
        if ($zip->numFiles === 0)
            throw new ThemeException('The .zip is empty.');
        if ($zip->numFiles > self::MAX_FILES * 2)
            throw new ThemeException('The .zip has too many files (at most ' . self::MAX_FILES . ').');

        // Where is theme.json? At the root, or inside a single top folder.
        $prefix = null;
        for ($i = 0; $i < $zip->numFiles; $i++)
        {
            $name = (string)$zip->getNameIndex($i);
            if ($name === 'theme.json' || preg_match('#^([^/]+)/theme\.json$#', $name))
            {
                $candidate = $name === 'theme.json' ? '' : substr($name, 0, -strlen('theme.json'));
                if ($prefix === null || strlen($candidate) < strlen($prefix))
                    $prefix = $candidate;
            }
        }
        if ($prefix === null)
            throw new ThemeException('There\'s no theme.json in the .zip (at its top, or in one folder): is this a theme?');

        $files = [];
        $total = 0;
        $refused = [];
        for ($i = 0; $i < $zip->numFiles; $i++)
        {
            $stat = $zip->statIndex($i);
            $name = (string)$stat['name'];
            if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store' || basename($name) === 'Thumbs.db')
                continue;
            if ($prefix !== '' && !str_starts_with($name, $prefix))
            {
                $refused[] = "$name (outside the theme's folder)";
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
            throw new ThemeException('The .zip has files a theme can\'t contain, so nothing was installed: ' . implode(', ', array_slice($refused, 0, 8)) . (count($refused) > 8 ? ' …' : '') . '.');
        if (count($files) > self::MAX_FILES)
            throw new ThemeException('The theme has too many files (at most ' . self::MAX_FILES . ').');
        if ($total > self::MAX_BYTES)
            throw new ThemeException('The theme is too large unpacked (at most ' . (self::MAX_BYTES / 1024 / 1024) . ' MB).');

        $manifest = json_decode((string)$zip->getFromIndex($files['theme.json']), true);
        if (!is_array($manifest))
            throw new ThemeException('theme.json isn\'t valid JSON: ' . json_last_error_msg() . '.');
        $files['__folder'] = rtrim($prefix, '/');
        return [$files, $manifest];
    }

    /** Why a path can't be part of a theme, or null when it can. */
    public static function Problem(string $path): ?string
    {
        if (!Theme::SafePath($path) || str_contains($path, '/.') || str_starts_with($path, '.'))
            return 'not an allowed file name';
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!str_contains($path, '/'))
            return in_array($path, self::ROOT_FILES, true) ? null : 'only theme.json, a README and a LICENSE go at the top';
        $folder = explode('/', $path)[0];
        if ($folder === 'components' || $folder === 'overrides')
            return $extension === 'html' && preg_match('#^[a-z0-9-]+\.html$#', basename($path)) ? null : "only .html templates (named like card.html) go in $folder/";
        if ($folder === 'assets')
            return isset(Themes::ASSET_TYPES[$extension]) || in_array($extension, ['md'], true) ? null : "a .$extension file isn't an allowed asset";
        return 'themes have components/, overrides/ and assets/ folders only';
    }

    /** The theme's folder name: theme.json's "slug", else the zip's folder, else its name. */
    private function Slug(array $manifest, string $folder): string
    {
        foreach ([$manifest['slug'] ?? null, $folder, $manifest['name'] ?? null] as $candidate)
        {
            if (!is_string($candidate) || trim($candidate) === '')
                continue;
            $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($candidate)), '-');
            if (Theme::ValidSlug($slug))
                return substr($slug, 0, 40);
        }
        throw new ThemeException('Give the theme a "name" (or a "slug") in theme.json.');
    }

    /**
     * Packs a theme into a .zip (one folder named after it) in the system's temp folder. Returns its path; delete it
     * after sending.
     */
    public function Export(Theme $theme): string
    {
        if (!class_exists(\ZipArchive::class))
            throw new ThemeException('This server\'s PHP has no zip support: install php-zip to download themes.');
        $file = tempnam(sys_get_temp_dir(), 'xepress-theme');
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::OVERWRITE) !== true)
            throw new ThemeException('Couldn\'t create the .zip.');
        foreach ($this->themes->Files($theme) as $entry)
        {
            if (self::Problem($entry['path']) === null)
                $zip->addFile("$theme->directory/{$entry['path']}", "$theme->slug/{$entry['path']}");
        }
        $zip->close();
        return $file;
    }
}
