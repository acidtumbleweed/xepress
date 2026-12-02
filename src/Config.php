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
