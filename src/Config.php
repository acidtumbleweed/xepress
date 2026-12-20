<?php

namespace Xepress;

/**
 * Paths and the installation's settings (storage/config.php, written by the installer).
 */
final class Config
{
    public const VERSION = '0.3.10';

    /**
     * @param ?string $siteRoot A sub-site's folder (sub/<name>: its own storage/, uploads/ and build/), null = the main site.
     * @param ?Config $main     A sub-site's main site (whose code it runs and whose accounts it shares).
     */
    public function __construct(
        public readonly string $root,
        public readonly ?array $installation = null,
        public readonly string $storage = '',
        public readonly bool $debug = false,
        public readonly ?string $siteRoot = null,
        private readonly ?Config $main = null,
    ) {}

    /** The main site's configuration, or a sub-site's ($siteRoot = its folder, from its front door sub/<name>/index.php). */
    public static function Load(string $root, ?string $siteRoot = null): self
    {
        $root = rtrim($root, '/\\');
        $storage = getenv('XEPRESS_STORAGE') ?: "$root/storage";
        $file = "$storage/config.php";
        $installation = is_file($file) ? require $file : null;

        $main = new self($root, is_array($installation) ? $installation : null, $storage,
            (bool)(getenv('XEPRESS_DEBUG') ?: ($installation['debug'] ?? false)));
        return $siteRoot === null ? $main : $main->ForSite($siteRoot);
    }

    /** The configuration of the sub-site in $siteRoot (its storage/config.php), run by this main site. */
    public function ForSite(string $siteRoot): self
    {
        $siteRoot = rtrim($siteRoot, '/\\');
        $file = "$siteRoot/storage/config.php";
        $installation = is_file($file) ? require $file : null;
        return new self($this->root, is_array($installation) ? $installation : null, "$siteRoot/storage",
            $this->debug || (bool)($installation['debug'] ?? false), $siteRoot, $this);
    }

    /** True on a sub-site (sub/<name>), false on the main site. */
    public function IsSub(): bool
    {
        return $this->siteRoot !== null;
    }

    /** The main site: itself, or a sub-site's main site. */
    public function Main(): self
    {
        return $this->main ?? $this;
    }

    /** A sub-site's name (its folder in sub/), '' on the main site. */
    public function SiteName(): string
    {
        return $this->siteRoot === null ? '' : basename($this->siteRoot);
    }

    /** Where sub-sites live: sub/ next to the code (XEPRESS_SITES elsewhere, for tests). */
    public function SitesFolder(): string
    {
        return getenv('XEPRESS_SITES') ?: $this->root . '/sub';
    }

    /** The site's address from storage/config.php ('url', like https://example.com), '' when not set. */
    public function Url(): string
    {
        return rtrim((string)($this->installation['url'] ?? ''), '/');
    }

    /**
     * The domain the sign-in cookie is shared with ('.example.com': the main site and its sub-sites), from the main
     * site's 'cookie_domain'; '' = this site only (no sub-sites yet).
     */
    public function CookieDomain(): string
    {
        $domain = (string)($this->Main()->installation['cookie_domain'] ?? '');
        return preg_match('/^\.?[a-z0-9-]+(\.[a-z0-9-]+)+$/', $domain) ? $domain : '';
    }

    public function Installed(): bool
    {
        return $this->installation !== null;
    }

    /**
     * Whether theme code (templates, CSS, scripts) can be changed from the admin: editing files and adding themes.
     * On unless storage/config.php says 'theme_code' => false (or XEPRESS_THEME_CODE=0). Deliberately not a setting
     * in the admin: someone who got into the admin can't switch it back on.
     */
    public function ThemeCode(): bool
    {
        $env = getenv('XEPRESS_THEME_CODE');
        if ($env !== false && $env !== '')
            return !in_array(strtolower($env), ['0', 'false', 'off', 'no'], true);
        return (bool)($this->installation['theme_code'] ?? true);
    }

    /**
     * Whether plugins (PHP code) can be installed and switched on from the admin. On unless storage/config.php says
     * 'plugin_code' => false (or XEPRESS_PLUGIN_CODE=0). Like theme_code, deliberately not an admin setting.
     */
    public function PluginCode(): bool
    {
        $env = getenv('XEPRESS_PLUGIN_CODE');
        if ($env !== false && $env !== '')
            return !in_array(strtolower($env), ['0', 'false', 'off', 'no'], true);
        return (bool)($this->installation['plugin_code'] ?? true);
    }

    /**
     * Whether the owner can update xepress from the admin (Admin → Tools → Updates; only signed releases). On unless
     * storage/config.php says 'updates' => false (or XEPRESS_UPDATES=0). Not an admin setting either.
     */
    public function Updates(): bool
    {
        $env = getenv('XEPRESS_UPDATES');
        if ($env !== false && $env !== '')
            return !in_array(strtolower($env), ['0', 'false', 'off', 'no'], true);
        return (bool)($this->installation['updates'] ?? true);
    }

    /** Where updates are looked for: a GitHub "latest release" API address ('update_source' in storage/config.php). */
    public function UpdateSource(): string
    {
        $source = (string)($this->installation['update_source'] ?? '');
        return str_starts_with($source, 'https://') ? $source : \Xepress\Update\Updater::SOURCE;
    }

    /**
     * A GitHub access token for reading releases from a private repository ('update_token' in storage/config.php,
     * set in Admin → Tools → Updates, or XEPRESS_UPDATE_TOKEN), '' when none. Sent only to the release feed's host.
     */
    public function UpdateToken(): string
    {
        $env = getenv('XEPRESS_UPDATE_TOKEN');
        if (is_string($env) && $env !== '')
            return trim($env);
        return trim((string)($this->Main()->installation['update_token'] ?? ''));
    }

    /** True when no plugin loads at all: XEPRESS_SAFE_MODE=1 or 'safe_mode' => true in storage/config.php. */
    public function SafeMode(): bool
    {
        $env = getenv('XEPRESS_SAFE_MODE');
        if ($env !== false && $env !== '')
            return in_array(strtolower($env), ['1', 'true', 'on', 'yes'], true);
        return (bool)($this->installation['safe_mode'] ?? false);
    }

    /**
     * Compiled admin screens and themes: build/ (a sub-site's own, since its themes and plugins are its own), or
     * XEPRESS_BUILD for the main site (when the code's folder isn't writable, e.g. a desktop app).
     */
    public function Build(): string
    {
        if ($this->siteRoot !== null)
            return "$this->siteRoot/build";
        return rtrim((string)getenv('XEPRESS_BUILD'), '/') ?: "$this->root/build";
    }

    /** Where uploaded media is stored: public/uploads, or a sub-site's uploads/ (served directly by the web server). */
    public function Uploads(): string
    {
        if ($this->siteRoot !== null)
            return "$this->siteRoot/uploads";
        return getenv('XEPRESS_UPLOADS') ?: "$this->root/public/uploads";
    }

    public function DatabaseFile(): string
    {
        $file = $this->installation['database'] ?? '';
        return str_starts_with($file, '/') ? $file : "$this->storage/$file";
    }

    /** Writes storage/config.php (only readable by the owner and the web server's group). */
    public function Write(array $installation): self
    {
        $file = "$this->storage/config.php";
        $code = "<?php\n\n// Written by the xepress installer.\n\nreturn " . var_export($installation, true) . ";\n";
        if (file_put_contents($file, $code, LOCK_EX) === false)
            throw new \RuntimeException("Can't write $file.");
        @chmod($file, 0640);
        return new self($this->root, $installation, $this->storage, $this->debug, $this->siteRoot, $this->main);
    }
}
