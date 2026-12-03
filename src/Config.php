<?php

namespace Xepress;

/**
 * Paths and the installation's settings (storage/config.php, written by the installer).
 */
final class Config
{
    public const VERSION = '0.1.0';

    public function __construct(
        public readonly string $root,
        public readonly ?array $installation = null,
        public readonly string $storage = '',
        public readonly bool $debug = false,
    ) {}

    public static function Load(string $root): self
    {
        $root = rtrim($root, '/\\');
        $storage = getenv('XEPRESS_STORAGE') ?: "$root/storage";
        $file = "$storage/config.php";
        $installation = is_file($file) ? require $file : null;

        return new self($root, is_array($installation) ? $installation : null, $storage,
            (bool)(getenv('XEPRESS_DEBUG') ?: ($installation['debug'] ?? false)));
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

    /** True when no plugin loads at all: XEPRESS_SAFE_MODE=1 or 'safe_mode' => true in storage/config.php. */
    public function SafeMode(): bool
    {
        $env = getenv('XEPRESS_SAFE_MODE');
        if ($env !== false && $env !== '')
            return in_array(strtolower($env), ['1', 'true', 'on', 'yes'], true);
        return (bool)($this->installation['safe_mode'] ?? false);
    }

    public function Build(): string
    {
        return "$this->root/build";
    }

    /** Where uploaded media is stored: public/uploads (served directly by the web server). */
    public function Uploads(): string
    {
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
        return new self($this->root, $installation, $this->storage, $this->debug);
    }
}
