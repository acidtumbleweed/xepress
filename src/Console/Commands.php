<?php

namespace Xepress\Console;

use Acidtumbleweed\Phpxe\Compiler\Compiler;
use Acidtumbleweed\Phpxe\Compiler\CompilerConfiguration;
use Xepress\App;
use Xepress\Config;
use Xepress\Content\ContentExport;
use Xepress\Content\ContentImport;
use Xepress\Content\ContentPackage;
use Xepress\Database\Database;
use Xepress\Database\Schema;
use Xepress\Database\SchemaTool;
use Xepress\Repository\SettingsRepository;
use Xepress\Theme\Themes;
use Xepress\Storage\Quota;

/**
 * xepress's commands, shared by the command line (bin/xepress) and Admin → Tools. Each one is fixed PHP code: nothing
 * here ever runs a shell command or takes code from a request.
 *
 * Commands marked "web" can be run from the admin; the others change files that belong in git (schema new/cut), so
 * they stay on the command line.
 */
final class Commands
{
    public function __construct(private readonly Config $config) {}

    /**
     * @return array<string, array{title: string, summary: string, web: bool, confirm: ?string}>
     */
    public static function All(): array
    {
        return [
            'build' => ['title' => 'Build', 'web' => true, 'confirm' => null,
                'summary' => 'Compile the admin screens and every theme. Run it after changing views/ or a theme\'s files by hand. (Runs on composer install.)'],
            'check' => ['title' => 'Check the installation', 'web' => true, 'confirm' => null,
                'summary' => 'Is everything built and installed, can the web server write where it needs to, what are the upload limits.'],
            'themes' => ['title' => 'List themes', 'web' => true, 'confirm' => null,
                'summary' => 'Every theme, where it lives, and whether it\'s built.'],
            'schema status' => ['title' => 'Database status', 'web' => true, 'confirm' => null,
                'summary' => 'Where the database stands against database/: its baseline and patches, and what an upgrade would do. Changes nothing.'],
            'schema upgrade' => ['title' => 'Upgrade the database', 'web' => true, 'confirm' => 'Upgrade the database now? It is backed up to storage/backups first.',
                'summary' => 'Apply any pending patches now (xepress also does it on the first request after an update). SQLite is backed up first.'],
            'schema check' => ['title' => 'Check the schema files', 'web' => true, 'confirm' => null,
                'summary' => 'Build database/ in memory and prove the baseline matches its history. Touches no database.'],
            'schema new' => ['title' => 'New patch', 'web' => false, 'confirm' => null,
                'summary' => 'Start the next patch file in database/migrations/. Developers only: it belongs in git.'],
            'schema cut' => ['title' => 'Cut a baseline', 'web' => false, 'confirm' => null,
                'summary' => 'Fold the pending patches into a new baseline, right before merging to main. Developers only.'],
            'content import' => ['title' => 'Import content', 'web' => false, 'confirm' => null, 'note' => 'Takes a file: use Import content on this page.',
                'summary' => 'Import a content file (.json, .zip or a pack in content/): pages, articles, categories, media, menu, settings. --dry-run shows what it would do; --update replaces pages and articles with the same address.'],
            'update check' => ['title' => 'Check for updates', 'web' => false, 'confirm' => null, 'note' => 'Use Updates on this page.',
                'summary' => 'Is a newer xepress release out.'],
            'update apply' => ['title' => 'Update xepress', 'web' => false, 'confirm' => null, 'note' => 'Use Updates on this page.',
                'summary' => 'Download the latest signed release and install it over this copy.'],
            'site list' => ['title' => 'List the sub-sites', 'web' => false, 'confirm' => null, 'note' => 'Use Sites in the menu.',
                'summary' => 'Every sub-site in sub/: its address, folder and whether it\'s built. Other commands act on one with --site=<name>.'],
            'site new' => ['title' => 'Make a sub-site', 'web' => false, 'confirm' => null, 'note' => 'Use Sites in the menu.',
                'summary' => 'Make sub/<name>/: a site at <name>.example.com with its own content, settings, themes and plugins, sharing this site\'s accounts.'],
            'media thumbnails' => ['title' => 'Make thumbnails', 'web' => true, 'confirm' => null,
                'summary' => 'Make the smaller copies (a thumbnail, a size for pages) of large images uploaded before xepress made them. New uploads get them by themselves.'],
            'storage' => ['title' => 'Storage use', 'web' => true, 'confirm' => null,
                'summary' => 'How much room uploaded files take on this site (and every sub-site), the limits, and the disk\'s free space.'],
            'storage limit' => ['title' => 'Set the storage limit', 'web' => false, 'confirm' => null, 'note' => 'Use Storage on this page.',
                'summary' => 'Set the limit for uploaded files: on the main site for all the sites together, with --site=<name> a sub-site\'s own. "off" removes it.'],
            'plugin market' => ['title' => 'Make a plugin marketplace list', 'web' => false, 'confirm' => null, 'note' => 'For plugin developers, on their own computer.',
                'summary' => 'Write plugins.json for a folder of plugin .zips (name, version, what each needs, sha256): upload the folder anywhere on https and people add its plugins.json in Find plugins. Run it again after adding a version.'],
            'content export' => ['title' => 'Export content', 'web' => false, 'confirm' => null, 'note' => 'Writes a file: use Export content on this page.',
                'summary' => 'Write the site\'s content to a .zip (or .json) that Import content can read: for backups, moving or sharing it.'],
        ];
    }

    /** Which build a site has (build/version), '' when unknown. */
    public static function BuildStamp(Config $config): string
    {
        return trim((string)@file_get_contents($config->Build() . '/version'));
    }

    /**
     * Which code a build was made from, on a git checkout: xepress's version and the commit checked out (resolved
     * from .git without running git), or what XEPRESS_SOURCE says (a packaged copy, e.g. a desktop app: it changes
     * with the package). '' otherwise (releases rebuild after an update).
     */
    public static function SourceStamp(string $root): string
    {
        // Packaged without .git (a desktop app): the package says which code this is.
        $given = trim((string)getenv('XEPRESS_SOURCE'));
        if ($given !== '')
            return Config::VERSION . ' ' . $given;
        $head = trim((string)@file_get_contents("$root/.git/HEAD"));
        if ($head === '')
            return '';
        if (str_starts_with($head, 'ref: '))
        {
            $ref = substr($head, 5);
            if (!preg_match('#^refs/[A-Za-z0-9._/-]+$#', $ref) || str_contains($ref, '..'))
                return '';
            $commit = trim((string)@file_get_contents("$root/.git/$ref"));
            if ($commit === '' && preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', (string)@file_get_contents("$root/.git/packed-refs"), $m))
                $commit = $m[1];
        }
        else
            $commit = $head;
        return preg_match('/^[0-9a-f]{40,64}$/', $commit) ? Config::VERSION . ' ' . $commit : '';
    }

    /** The source stamp the last build was made from ('' when unknown). */
    public static function BuiltFrom(Config $config): string
    {
        return trim((string)@file_get_contents($config->Build() . '/source'));
    }

    /** The command line for a command, as shown in the admin. */
    public static function CommandLine(string $name, string $site = ''): string
    {
        return 'php bin/xepress ' . ($site === '' ? '' : "--site=$site ") . $name . match ($name) {
            'schema new' => ' "what it does"',
            'content import' => ' <file> [--dry-run] [--update] [--category=…]',
            'site new' => ' <name> ["Title"]',
            'content export' => ' [file.zip|file.json]',
            'plugin market' => ' <folder> [--name="My plugins"]',
            'storage limit' => ' <10GB|500MB|off>',
            default => '',
        };
    }

    /**
     * Runs a command, writing what happens to $out line by line.
     *
     * @param callable(string): void $out
     * @return int The exit code: 0 = fine.
     */
    public function Run(string $name, array $args, callable $out): int
    {
        try
        {
            return match ($name)
            {
                'build' => $this->Build($out),
                'check' => $this->Check($out),
                'themes' => $this->ThemesList($out),
                'schema status' => $this->SchemaStatus($out),
                'schema upgrade' => $this->SchemaUpgrade($out),
                'schema check' => $this->SchemaCheck($out),
                'schema new' => $this->SchemaNew(implode(' ', $args), $out),
                'schema cut' => $this->SchemaCut($out),
                'content import' => $this->ContentImport($args, $out),
                'content export' => $this->ContentExport($args, $out),
                'plugin market' => $this->PluginMarket($args, $out),
                'update check' => $this->UpdateCheck($out),
                'update apply' => $this->UpdateApply($out),
                'site list' => $this->SiteList($out),
                'site new' => $this->SiteNew($args, $out),
                'media thumbnails' => $this->MediaThumbnails($out),
                'storage' => $this->StorageUse($out),
                'storage limit' => $this->StorageLimit($args, $out),
                default => throw new \InvalidArgumentException("Unknown command \"$name\"."),
            };
        }
        catch (\Throwable $e)
        {
            $out('Error: ' . $e->getMessage());
            return 1;
        }
    }

    // region Commands

    private function SiteList(callable $out): int
    {
        $sites = new \Xepress\Sites\Sites($this->config->Main());
        foreach ($sites->All() as $site)
            $out(str_pad($site['name'], 20) . str_pad($site['url'], 40) . ($site['built'] ? '' : '(not built) ') . $site['folder']);
        if ($sites->All() === [])
            $out('No sub-sites yet. Make one with: php bin/xepress site new <name>' . (($b = $sites->Blocker()) ? "\n($b)" : ''));
        return 0;
    }

    private function SiteNew(array $args, callable $out): int
    {
        if ($this->config->IsSub())
            throw new \InvalidArgumentException('Run it for the main site (without --site).');
        $name = strtolower(trim((string)($args[0] ?? '')));
        if ($name === '')
            throw new \InvalidArgumentException('Usage: php bin/xepress site new <name> ["Title"]');
        $db = Database::Sqlite($this->config->DatabaseFile());
        App::Upgrade($db, $this->config);
        $owner = (new \Xepress\Repository\UserRepository($db))->Find((int)$db->Value("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1"));
        if ($owner === null)
            throw new \RuntimeException('The main site has no owner.');
        $site = (new \Xepress\Sites\Sites($this->config))->Create($name, trim((string)($args[1] ?? '')) ?: ucfirst($name), $owner, true, $out);
        $out("Made {$site['url']} in {$site['folder']}.");
        $out('Next: point the subdomain at that folder (Hostinger: hPanel → Domains → Subdomains, custom folder).');
        return $site['built'] ? 0 : 1;
    }

    private function MediaThumbnails(callable $out): int
    {
        $db = $this->Db();
        $media = new \Xepress\Repository\MediaRepository($db);
        $store = new \Xepress\Content\MediaStore($this->config->Uploads(), 25 * 1024 * 1024, false, new Quota($this->config));
        $made = 0;
        $small = 0;
        foreach ($media->WithoutVariants() as $row)
        {
            $variants = $store->MakeVariants($row['path'], $row['mime']);
            if ($variants === null)
            {
                $small++;
                continue;
            }
            $media->SetVariants((int)$row['id'], $variants);
            $made++;
            $out("  {$row['original_name']}");
        }
        $out($made === 0 ? 'No image needed smaller copies.' : "Made smaller copies of $made image" . ($made === 1 ? '' : 's') . '.');
        if ($small > 0)
            $out("$small image" . ($small === 1 ? ' is' : 's are') . ' small enough already (or animated, or too big for PHP\'s memory limit).');
        return 0;
    }

    private function StorageUse(callable $out): int
    {
        $quota = new Quota($this->config);
        $main = $this->config->Main();
        $sites = $this->config->IsSub() ? [$this->config->SiteName() => $quota->Used(true)] : $quota->AllSites(true);
        foreach ($sites as $name => $bytes)
        {
            $limit = $name === '' ? null : Quota::LimitOf($main->ForSite($main->SitesFolder() . "/$name"));
            $out(str_pad($name === '' ? '(main site)' : $name, 22) . str_pad(Quota::Size($bytes), 12) . ($limit === null ? '' : 'its own limit ' . Quota::Size($limit)));
        }
        $global = Quota::LimitOf($main);
        $out('All the sites:        ' . ($global === null ? 'no limit' : 'limit ' . Quota::Size($global) . (Quota::FromEnvironment() ? ' (XEPRESS_STORAGE_LIMIT)' : '')));
        if (($free = $quota->DiskFree()) !== null)
            $out('Disk:                 ' . Quota::Size($free) . ' free' . (($total = $quota->DiskTotal()) ? ' of ' . Quota::Size($total) : ''));
        if (($room = $quota->Room()) !== null)
            $out('Room for uploads:     ' . Quota::Size($room));
        return 0;
    }

    private function StorageLimit(array $args, callable $out): int
    {
        $text = trim(implode(' ', $args));
        if ($text === '')
            throw new \InvalidArgumentException('Usage: php bin/xepress [--site=<name>] storage limit <10GB|500MB|off>');
        $bytes = in_array(strtolower($text), ['off', 'none', '0'], true) ? null : Quota::ParseBytes($text);
        if ($bytes === null && !in_array(strtolower($text), ['off', 'none', '0'], true))
            throw new \InvalidArgumentException("“{$text}” isn't a size: write it like 500MB, 10GB or 1TB (or off).");
        if (!$this->config->IsSub() && Quota::FromEnvironment())
            $out('Note: XEPRESS_STORAGE_LIMIT is set on this server, and it wins over storage/config.php.');
        Quota::SetLimit($this->config, $bytes);
        $what = $this->config->IsSub() ? 'The sub-site ' . $this->config->SiteName() . '\'s own limit' : 'The limit for all the sites together';
        $out("$what is now " . ($bytes === null ? 'off' : Quota::Size($bytes)) . '.');
        return 0;
    }

    private function UpdateCheck(callable $out): int
    {
        $updater = \Xepress\Update\Updater::For($this->config);
        $check = $updater->Check(true);
        $out('This copy:  xepress ' . $updater->Current());
        if ($check['error'])
        {
            $out('Latest:     unknown (' . $check['error'] . ')');
            return 1;
        }
        $release = $check['release'];
        $out('Latest:     xepress ' . $release['version'] . ($release['published_at'] ? " ({$release['published_at']})" : ''));
        if (!$updater->Newer($release))
            $out('Up to date.');
        else
            $out(($blocker = $updater->Blocker()) ? "Can't update this copy itself: $blocker" : 'Install it with: php bin/xepress update apply');
        return 0;
    }

    private function UpdateApply(callable $out): int
    {
        $updater = \Xepress\Update\Updater::For($this->config);
        $check = $updater->Check(true);
        if ($check['error'])
        {
            $out($check['error']);
            return 1;
        }
        if (!$updater->Newer($check['release']))
        {
            $out('Up to date (xepress ' . $updater->Current() . ').');
            return 0;
        }
        $updater->Apply($check['release'], $out);
        $out('Now run: php bin/xepress build   (the database updates itself on the next visit)');
        return 0;
    }

    private function Build(callable $out): int
    {
        $start = microtime(true);
        $root = $this->config->root;
        $build = $this->config->Build();
        if (!is_dir($build) && !@mkdir($build, 0775, true) || !is_writable($build))
        {
            $out("Can't write to $build. Make it writable by whoever runs the build (see `check`).");
            return 1;
        }
        Themes::Remove("$build/site");   // site pages were compiled here before themes had their own builds
        $compiler = new Compiler(CompilerConfiguration::FromFile("$root/phpxe.json"));
        $built = $compiler->Build("$root/views/pages", $build);
        $out(sprintf('Admin: compiled %d pages and components in %d ms.', count($built), (microtime(true) - $start) * 1000));

        $failed = $failedPlugins = 0;
        foreach ((new Themes($this->config))->BuildAll() as $slug => $result)
        {
            $out("Theme $slug: $result");
            if (!str_starts_with($result, 'built'))
                $failed++;
        }
        $plugins = new \Xepress\Plugin\Plugins($this->config);
        foreach ($plugins->Enabled() as $plugin)
        {
            try
            {
                $out("Plugin $plugin->slug: " . $plugins->BuildAdmin($plugin) . ' admin pages.');
            }
            catch (\Xepress\Plugin\PluginException $e)
            {
                $out("Plugin $plugin->slug: FAILED: " . $e->getMessage());
                $failedPlugins++;
            }
        }
        // Which build this is: a sub-site rebuilds itself on its next visit when the main site's build (made after
        // every update or deploy) is a different one, since they run the same code.
        @file_put_contents("$build/version", $this->config->IsSub()
            ? self::BuildStamp($this->config->Main())
            : Config::VERSION . ' ' . gmdate('Y-m-d\TH:i:s\Z') . ' ' . bin2hex(random_bytes(4)));
        @file_put_contents("$build/source", self::SourceStamp($this->config->root));
        if (function_exists('opcache_reset'))
            @opcache_reset();
        $problems = array_filter([$failed ? "$failed theme(s)" : '', $failedPlugins ? "$failedPlugins plugin(s)' admin pages" : '']);
        $out($problems === [] ? 'Done.' : 'Done, but ' . implode(' and ', $problems) . " didn't build: the site keeps using their last good build.");
        return $problems === [] ? 0 : 1;
    }

    private function Check(callable $out): int
    {
        $c = $this->config;
        $ok = true;
        $line = function (string $label, bool $good, string $text) use ($out, &$ok) {
            $ok = $ok && $good;
            $out(str_pad($label . ':', 14) . ($good ? '' : '✗ ') . $text);
        };
        $themes = new Themes($c);
        $line('Built', is_file($c->Build() . '/admin/dashboard.php') && $themes->IsBuilt(Themes::DEFAULT), is_file($c->Build() . '/admin/dashboard.php') && $themes->IsBuilt(Themes::DEFAULT) ? 'yes' : 'no (run: php bin/xepress build)');
        $line('Installed', true, $c->Installed() ? 'yes (' . $c->DatabaseFile() . ')' : 'no (open the site in a browser to install)');
        foreach (['Storage' => $c->storage, 'Uploads' => $c->Uploads(), 'Build' => $c->Build()] as $label => $dir)
            $line($label, is_dir($dir) && is_writable($dir), is_dir($dir) && is_writable($dir) ? "writable ($dir)" : "NOT writable by " . self::User() . ": $dir");
        $installed = $c->storage . '/themes';
        $line('Themes', !is_dir($installed) || is_writable($installed), (is_dir($installed) ? (is_writable($installed) ? 'writable' : 'NOT writable') : 'created when a theme is installed') . " ($installed)");
        $line('Zip support', extension_loaded('zip'), extension_loaded('zip') ? 'yes (theme uploads and downloads)' : 'no: install php-zip to upload and download themes');
        $line('Max upload', true, ini_get('upload_max_filesize') . ' per file, ' . ini_get('post_max_size') . ' per request (the web server\'s PHP settings may differ; see the Media page)');
        if ($c->Installed())
        {
            $db = Database::Sqlite($c->DatabaseFile());
            $status = Schema::Status($db->Pdo(), $db->Driver());
            $line('Database', $status['todo'] === [] && $status['warnings'] === [],
                $status['todo'] === [] ? "up to date (baseline {$status['files']['baseline']})" : count($status['todo']) . ' step(s) to do: run `schema upgrade`');
        }
        $out('Checked as ' . self::User() . '. The web server usually runs as www-data; Admin → Tools shows what it sees.');
        return $ok ? 0 : 1;
    }

    private function ThemesList(callable $out): int
    {
        $themes = new Themes($this->config);
        foreach ($themes->All() as $slug => $theme)
        {
            if (!$theme instanceof \Xepress\Theme\Theme)
            {
                $out("$slug: broken: " . $theme->getMessage());
                continue;
            }
            $error = $themes->BuildError($slug);
            $out(sprintf('%s: %s %s, %s, %s%s', $slug, $theme->name, $theme->version, $theme->bundled ? 'ships with xepress' : 'installed in storage/themes',
                $themes->IsBuilt($slug) ? 'built' : 'NOT built', $error === null ? '' : ' (last build failed: ' . strtok($error, "\n") . ')'));
        }
        return 0;
    }

    private function SchemaStatus(callable $out): int
    {
        $db = $this->Db();
        $s = Schema::Status($db->Pdo(), $db->Driver());
        $d = $s['database'];
        $out("Schema files: baseline {$s['files']['baseline']}, " . count($s['files']['pending']) . ' pending patch(es).');
        $out('Database (' . $db->Driver() . '): ' . match ($d['state'])
        {
            'tracked' => "baseline {$d['baseline']}, patches applied: " . (implode(', ', array_keys($d['applied'])) ?: 'none'),
            'legacy' => 'made by xepress 0.1 (will be adopted)',
            'empty' => 'empty',
            default => 'unknown tables, no schema record',
        } . '.');
        if ($s['todo'])
        {
            $out('To do:');
            foreach ($s['todo'] as $todo)
                $out("  - $todo");
        }
        else
            $out('Up to date.');
        foreach ($s['warnings'] as $warning)
            $out("Warning: $warning");
        return $s['warnings'] ? 1 : 0;
    }

    private function SchemaUpgrade(callable $out): int
    {
        $db = $this->Db();
        $steps = App::Upgrade($db, $this->config, fn(string $m) => $out("  $m"));
        $out($steps ? 'Done.' : 'Already up to date.');
        return 0;
    }

    private function SchemaCheck(callable $out): int
    {
        $result = SchemaTool::Check();
        foreach ($result['lines'] as $line)
            $out("  $line");
        return $result['ok'] ? 0 : 1;
    }

    private function SchemaNew(string $what, callable $out): int
    {
        $file = SchemaTool::NewPatch($what);
        $out('Created ' . substr($file, strlen($this->config->root) + 1));
        return 0;
    }

    private function SchemaCut(callable $out): int
    {
        foreach (SchemaTool::Cut() as $line)
            $out("  $line");
        return 0;
    }

    /**
     * content import <file|folder|pack> [--dry-run] [--update] [--no-site] [--no-theme] [--no-menu] [--no-pages] [--category=a,b] [--base=/blog]
     * (--base: where the site lives, for links in bodies: "/blog", or "/index.php" without pretty URLs; --category: only
     * the articles in these categories and their sub-categories, "none" = articles without a category)
     */
    private function ContentImport(array $args, callable $out): int
    {
        $flags = array_values(array_filter($args, fn($a) => str_starts_with($a, '--')));
        $paths = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')));
        if (count($paths) !== 1)
        {
            $out('Usage: php bin/xepress content import <file.json|file.zip|folder|pack> [--dry-run] [--update] [--no-site] [--no-theme] [--no-menu] [--no-pages] [--category=slug,…] [--base=/path]');
            $out('Packs that come with xepress: ' . (implode(', ', array_keys(ContentPackage::Bundled($this->config->root))) ?: 'none'));
            return 2;
        }
        $path = $paths[0];
        $packs = ContentPackage::Bundled($this->config->root);
        if (!file_exists($path) && isset($packs[$path]))
            $path = $packs[$path]['path'];
        $base = null;
        foreach ($flags as $flag)
            if (str_starts_with($flag, '--base='))
                $base = rtrim(substr($flag, 7), '/');
        $options = ['update' => in_array('--update', $flags, true), 'site' => !in_array('--no-site', $flags, true),
            'theme' => !in_array('--no-theme', $flags, true), 'menu' => !in_array('--no-menu', $flags, true), 'pages' => !in_array('--no-pages', $flags, true)];
        foreach ($flags as $flag)
            if (str_starts_with($flag, '--category='))
                $options['categories'] = array_map(fn($slug) => $slug === 'none' ? '' : $slug, array_map('trim', explode(',', substr($flag, 11))));

        $db = $this->CurrentDb($out, in_array('--dry-run', $flags, true));
        if ($db === null)
            return 1;
        // Links in bodies need to know where the site lives: --base, else where the site was last opened by a signed-in
        // person (or installed), else the web root.
        $settings = new SettingsRepository($db);
        $unknown = $base === null && !isset($settings->All()['site_base']);
        $assetBase = $base === null ? $settings->Get('site_asset_base') : preg_replace('#/index\.php$#', '', $base);
        $base ??= $settings->Get('site_base');
        if ($unknown)
            $out("Warning: the site hasn't recorded its address yet, so links assume it's at the web root. If it lives in a folder or without pretty addresses, sign in to it once, or pass --base (e.g. --base=/blog or --base=/blog/index.php).");
        else
            $out('Links point to ' . ($base === '' ? '/' : $base) . ($base === '' ? '' : '/…') . ' (--base= to change).');
        $import = new ContentImport($db, $this->config, $base, $assetBase);
        $package = ContentPackage::Open($path);
        $dry = in_array('--dry-run', $flags, true);
        $report = $dry ? $import->Plan($package, $options) : $import->Apply($package, $options, null);
        foreach ($report['items'] as $item)
            $out(sprintf('  %-8s %-9s %s%s', $item['action'], $item['section'], $item['label'], $item['detail'] !== '' ? "  ({$item['detail']})" : ''));
        foreach ($report['warnings'] as $warning)
            $out("Warning: $warning");
        foreach ($report['errors'] as $error)
            $out("Error: $error");
        if ($report['errors'] !== [])
        {
            $out('Nothing was imported: fix the file and try again.');
            return 1;
        }
        $c = $report['counts'];
        $out(($dry ? 'Would import' : 'Imported') . ": {$c['create']} new, {$c['update']} updated, {$c['skip']} left as they were, {$c['same']} already there."
            . ($dry ? ' Nothing was changed (--dry-run).' : ''));
        return 0;
    }

    private function PluginMarket(array $args, callable $out): int
    {
        $name = '';
        $folder = null;
        foreach ($args as $arg)
            if (str_starts_with($arg, '--name='))
                $name = trim(substr($arg, 7));
            else
                $folder ??= $arg;
        if ($folder === null || !is_dir($folder))
            throw new \InvalidArgumentException('Name the folder with the plugin .zips: php bin/xepress plugin market <folder>');
        $file = rtrim($folder, '/') . '/plugins.json';
        $existing = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        if (!is_array($existing))
            throw new \RuntimeException("$file isn't valid JSON: fix or remove it.");
        $built = \Xepress\Plugin\Marketplace::Build($folder, $existing, $name);
        file_put_contents($file, json_encode($built['list'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        foreach ($built['list']['plugins'] as $plugin)
            $out("{$plugin['slug']}: " . implode(', ', array_column($plugin['versions'], 'version')));
        $out($built['added'] === [] ? "Wrote $file (no new versions)." : "Wrote $file. New: " . implode(', ', $built['added']) . '.');
        $out('Upload the folder to an https:// address; people add the address of its plugins.json in Admin → Plugins → Find plugins.');
        return 0;
    }

    private function ContentExport(array $args, callable $out): int
    {
        $target = $args[0] ?? $this->config->storage . '/exports/content-' . gmdate('Y-m-d-His') . '.zip';
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0775, true))
            throw new \RuntimeException("Can't create " . dirname($target) . '.');
        $db = $this->CurrentDb($out, false);
        if ($db === null)
            return 1;
        $export = new ContentExport($db, $this->config);
        if (str_ends_with(strtolower($target), '.json'))
            file_put_contents($target, $export->Json());
        else
            $export->Zip($target);
        $out("Exported to $target (" . \Xepress\Content\MediaStore::Bytes((int)filesize($target)) . ').');
        return 0;
    }

    // endregion

    /**
     * The database, brought up to date first (as the site does on its first request after an update), so commands
     * never run against an older schema. A dry run changes nothing: it only says an upgrade is needed (null).
     */
    private function CurrentDb(callable $out, bool $dryRun): ?Database
    {
        $db = $this->Db();
        if (!Schema::NeedsUpgrade($db->Pdo(), $db->Driver()))
            return $db;
        if ($dryRun)
        {
            $out('The database needs an upgrade first (xepress was updated): run `php bin/xepress schema upgrade`, or run this without --dry-run.');
            return null;
        }
        $out('Upgrading the database first:');
        App::Upgrade($db, $this->config, fn(string $m) => $out("  $m"));
        return $db;
    }

    private function Db(): Database
    {
        if (!$this->config->Installed())
            throw new \RuntimeException('xepress isn\'t installed yet: open the site in a browser to install it.');
        return Database::Sqlite($this->config->DatabaseFile());
    }

    /** Who this process runs as (www-data under Apache, you on the command line). */
    public static function User(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid'))
            return posix_getpwuid(posix_geteuid())['name'] ?? (string)posix_geteuid();
        return get_current_user();
    }
}
