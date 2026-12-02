<?php

namespace Xepress\Console;

use Acidtumbleweed\Phpxe\Compiler\Compiler;
use Acidtumbleweed\Phpxe\Compiler\CompilerConfiguration;
use Xepress\App;
use Xepress\Config;
use Xepress\Database\Database;
use Xepress\Database\Schema;
use Xepress\Database\SchemaTool;
use Xepress\Theme\Themes;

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
        ];
    }

    /** The command line for a command, as shown in the admin. */
    public static function CommandLine(string $name): string
    {
        return 'php bin/xepress ' . $name . ($name === 'schema new' ? ' "what it does"' : '');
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

        $failed = 0;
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
                $failed++;
            }
        }
        if (function_exists('opcache_reset'))
            @opcache_reset();
        $out($failed === 0 ? 'Done.' : "Done, but $failed theme(s) didn't build: the site keeps using their last good build.");
        return $failed === 0 ? 0 : 1;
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

    // endregion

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
