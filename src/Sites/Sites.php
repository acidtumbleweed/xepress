<?php

namespace Xepress\Sites;

use Xepress\Config;
use Xepress\Console\Commands;
use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Database\Schema;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Roles;

/**
 * Sub-sites (blog.example.com next to example.com): each is a folder sub/<name>/ beside the main site's code, with
 * only what's its own: a front door (index.php + .htaccess, which run the main site's code), storage/ (its database,
 * settings, themes and plugins), uploads/ and build/. Accounts are the main site's (SharedAccounts); content,
 * configuration, themes, plugins and roles are each site's own. The folders are the list: nothing else records them.
 *
 * The web server points each subdomain at its folder (Hostinger: hPanel → Subdomains, "custom folder"
 * public_html/sub/<name>). Updating xepress updates every sub-site: they run the same code, rebuild themselves on
 * their first visit after an update, and upgrade their own databases.
 */
final class Sites
{
    public const NAME_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/';
    /** Names that are usually something else on a domain. */
    public const RESERVED = ['www', 'mail', 'ftp', 'smtp', 'imap', 'pop', 'webmail', 'cpanel', 'admin', 'api', 'sub', 'autodiscover', 'autoconfig', 'ns1', 'ns2'];

    public function __construct(private readonly Config $main) {}

    /**
     * Every sub-site, by name: name, url, folder, created_at, built (its admin and default theme are compiled).
     *
     * @return array<string, array>
     */
    public function All(): array
    {
        $out = [];
        foreach (glob($this->main->SitesFolder() . '/*/storage/config.php') ?: [] as $file)
        {
            $folder = dirname($file, 2);
            $name = basename($folder);
            if (!preg_match(self::NAME_PATTERN, $name))
                continue;
            $site = $this->main->ForSite($folder);
            $out[$name] = [
                'name' => $name,
                'url' => $site->Url(),
                'folder' => $folder,
                'created_at' => (string)($site->installation['installed'] ?? ''),
                'built' => is_file($site->Build() . '/admin/dashboard.php'),
            ];
        }
        ksort($out);
        return $out;
    }

    /** The sub-sites' addresses (for "where to go after signing in"). @return string[] */
    public function Urls(): array
    {
        return array_values(array_filter(array_column($this->All(), 'url')));
    }

    /** Why sub-sites can't be made here, or null. */
    public function Blocker(): ?string
    {
        if ($this->main->IsSub())
            return 'Sub-sites are made on the main site.';
        $host = (string)parse_url($this->main->Url(), PHP_URL_HOST);
        if ($host === '')
            return 'Set the site\'s address first (Settings → Email → Site address, like https://example.com): sub-site addresses are made from it.';
        if (filter_var($host, FILTER_VALIDATE_IP) || !str_contains($host, '.'))
            return "The site's address ($host) has to be a domain name like example.com: sub-sites are its subdomains.";
        $folder = $this->main->SitesFolder();
        if (!is_dir($folder) && !@mkdir($folder, 0775, true))
            return "Can't create $folder. Make the folder that holds xepress writable by the web server, or create sub/ there and make it writable.";
        if (!is_writable($folder))
            return "Make $folder writable by the web server.";
        return null;
    }

    /** The domain the main site and its sub-sites share: example.com for https://www.example.com. */
    public function ParentDomain(): string
    {
        $host = strtolower((string)parse_url($this->main->Url(), PHP_URL_HOST));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** The address a sub-site called $name gets: https://<name>.example.com (same scheme and port as the main site). */
    public function AddressFor(string $name): string
    {
        $url = parse_url($this->main->Url());
        return ($url['scheme'] ?? 'https') . '://' . $name . '.' . $this->ParentDomain() . (isset($url['port']) ? ':' . $url['port'] : '');
    }

    /** What's wrong with $name as a new sub-site's name, or null. */
    public function CheckName(string $name): ?string
    {
        if (!preg_match(self::NAME_PATTERN, $name))
            return 'Use lowercase letters, digits and dashes (up to 40), like "blog" or "my-shop": it becomes the subdomain.';
        if (in_array($name, self::RESERVED, true))
            return "\"$name\" is usually used for something else on a domain. Choose another name.";
        if (file_exists($this->main->SitesFolder() . "/$name"))
            return "There's already a folder sub/$name. Choose another name (or remove that folder).";
        return null;
    }

    /**
     * Makes the sub-site $name, owned by the main site's owner ($owner: their users row on the main site), with the
     * title $title. Builds it ($build) and switches on the shared sign-in. Returns the new site (as All() lists it)
     * plus build (what the build said) and built.
     *
     * @param callable(string): void|null $log
     */
    public function Create(string $name, string $title, array $owner, bool $build = true, ?callable $log = null): array
    {
        $log ??= fn(string $line) => null;
        if (($problem = $this->Blocker() ?? $this->CheckName($name)) !== null)
            throw new \InvalidArgumentException($problem);

        $folder = $this->main->SitesFolder() . "/$name";
        try
        {
            foreach (['', '/storage', '/storage/backups', '/uploads', '/build'] as $dir)
                if (!is_dir("$folder$dir") && !@mkdir("$folder$dir", 0775, true))
                    throw new \RuntimeException("Can't create $folder$dir.");
            $this->WriteFrontDoor($folder, $name);
            $log("Made sub/$name/ with its front door, storage/, uploads/ and build/.");

            // Its own database, with the main site's owner as its owner.
            $database = 'xepress-' . bin2hex(random_bytes(8)) . '.sqlite';
            $db = Database::Sqlite("$folder/storage/$database");
            Schema::Upgrade($db->Pdo(), $db->Driver());
            $site = $this->main->ForSite($folder)->Write([
                'database' => $database,
                'installed' => Clock::Now(),
                'version' => Config::VERSION,
                'site' => $name,
                'url' => $this->AddressFor($name),
            ]);
            $users = new UserRepository($db);
            $mainDb = Database::Sqlite($this->main->DatabaseFile());
            $mainAssets = (string)($mainDb->Value("SELECT value FROM settings WHERE name = 'site_asset_base'") ?? '');
            $users->Mirror($owner, Roles::OWNER, true, $this->main->Url() . $mainAssets . '/uploads');
            (new SettingsRepository($db))->Save(['title' => $title, 'site_base' => '', 'site_asset_base' => '']);
            unset($db, $mainDb);
            $log("Made its database, with {$owner['name']} as its owner.");

            $this->ShareSignIn();
        }
        catch (\Throwable $e)
        {
            self::RemoveTree($folder);
            throw $e;
        }

        $output = [];
        $built = false;
        if ($build)
        {
            $built = (new Commands($site))->Run('build', [], function (string $line) use (&$output) { $output[] = $line; }) === 0;
            $log($built ? 'Built its admin screens and themes.' : 'The build had problems: ' . implode(' ', array_slice($output, -3)));
        }
        return $this->All()[$name] + ['build' => $output, 'built' => $built];
    }

    /**
     * Takes sub-site $name off the server: its folder moves to the main site's storage/removed-sites/ (content,
     * uploads and all), so it can be put back by moving it again. Returns where it went.
     */
    public function Remove(string $name): string
    {
        $folder = $this->main->SitesFolder() . "/$name";
        if (!preg_match(self::NAME_PATTERN, $name) || !is_dir($folder))
            throw new \InvalidArgumentException("There's no sub-site called \"$name\".");
        $bin = $this->main->storage . '/removed-sites';
        if (!is_dir($bin) && !@mkdir($bin, 0775, true))
            throw new \RuntimeException("Can't create $bin.");
        $target = "$bin/$name-" . gmdate('Y-m-d-His');
        if (!@rename($folder, $target))
            throw new \RuntimeException("Couldn't move $folder to $target.");
        return $target;
    }

    /**
     * The main site shares its sign-in cookie with its subdomains ('cookie_domain' in storage/config.php). Done once,
     * with the first sub-site; everyone signs in again then (the cookie changes).
     */
    public function ShareSignIn(): void
    {
        $domain = '.' . $this->ParentDomain();
        if (($this->main->installation['cookie_domain'] ?? '') === $domain)
            return;
        $this->main->Write(['cookie_domain' => $domain] + ($this->main->installation ?? []));
    }

    /** Writes sub/<name>/index.php, .htaccess and the files that keep storage/ private and uploads/ inert. */
    private function WriteFrontDoor(string $folder, string $name): void
    {
        $code = $this->main->root;
        $relative = self::Relative($folder, $code);
        $files = [
            'index.php' => "<?php\n\n// The front door of the xepress sub-site \"$name\" (made in Admin → Sites on the main site). It runs the main\n"
                . "// site's code with this folder's storage/, uploads/ and build/. Leave it as it is.\n\n"
                . "define('XEPRESS_SITE', __DIR__);\nreturn require " . ($relative === null ? var_export("$code/public/index.php", true) : "__DIR__ . " . var_export("/$relative/public/index.php", true)) . ";\n",
            '.htaccess' => self::HTACCESS,
            'storage/.htaccess' => "Require all denied\n",
            'build/.htaccess' => "Require all denied\n",
            'uploads/.htaccess' => (string)@file_get_contents("$code/public/uploads/.htaccess"),
        ];
        foreach ($files as $file => $contents)
            if (file_put_contents("$folder/$file", $contents) === false)
                throw new \RuntimeException("Can't write $folder/$file.");
        // The admin's styles and scripts are the main site's: linked where the server allows it, otherwise
        // index.php serves them (App).
        foreach (['assets', 'plugins'] as $dir)
            if (!file_exists("$folder/$dir") && is_dir("$code/public/$dir"))
                @symlink($relative === null ? "$code/public/$dir" : "$relative/public/$dir", "$folder/$dir");
    }

    /** The path from $from to $to ("../.."), or null when they don't share a parent. */
    private static function Relative(string $from, string $to): ?string
    {
        $a = explode('/', trim((string)realpath($from), '/'));
        $b = explode('/', trim((string)realpath($to), '/'));
        $i = 0;
        while ($i < count($a) && $i < count($b) && $a[$i] === $b[$i])
            $i++;
        if ($i === 0)
            return null;
        return implode('/', [...array_fill(0, count($a) - $i, '..'), ...array_slice($b, $i)]) ?: '.';
    }

    public static function RemoveTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir))
        {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir))
            return;
        foreach (scandir($dir) ?: [] as $entry)
            if ($entry !== '.' && $entry !== '..')
                self::RemoveTree("$dir/$entry");
        @rmdir($dir);
    }

    private const HTACCESS = <<<'HT'
# xepress sub-site: everything goes to index.php, except uploaded files and the admin's styles and scripts.
# storage/ (its database and settings) and build/ are never served.
<IfModule mod_rewrite.c>
    <IfModule mod_env.c>
        SetEnv XEPRESS_REWRITE 1
    </IfModule>
    RewriteEngine On
    RewriteRule ^(storage|build)(/|$) - [F,L]
    RewriteCond %{REQUEST_FILENAME} -f
    RewriteRule ^(uploads|assets|plugins)/ - [L]
    RewriteRule ^ index.php [L,QSA]
</IfModule>
<IfModule !mod_rewrite.c>
    Require all denied
</IfModule>
<IfModule mod_php.c>
    php_value upload_max_filesize 32M
    php_value post_max_size 64M
    php_value max_file_uploads 50
</IfModule>

HT;
}
