<?php

namespace Xepress\Content;

/**
 * A content file to import (docs/CONTENT.md), whichever shape it comes in:
 *
 *   - content.json on its own (media inline as base64 "data")
 *   - a .zip with content.json at the top (or in one folder) and the files it names beside it
 *   - a folder with content.json (the packs in content/, offered by the installer)
 *
 * Files are read one at a time, only when content.json names them, by a clean relative path (no "..", no absolute
 * paths), and never bigger than MAX_FILE. Nothing in a package is ever run.
 */
final class ContentPackage
{
    public const FORMAT = 'xepress-content';
    public const VERSION = 1;
    public const MAX_JSON = 20 * 1024 * 1024;
    public const MAX_FILE = 25 * 1024 * 1024;

    /** @param array<string, mixed> $data what content.json holds */
    private function __construct(
        public readonly array $data,
        public readonly string $name,
        private readonly ?string $directory = null,
        private readonly ?\ZipArchive $zip = null,
        private readonly string $zipPrefix = '',
    ) {}

    /**
     * @param string $path         A .json file, a .zip file or a folder.
     * @param string $originalName The name it was uploaded as (for messages), when it differs from $path.
     * @throws ContentException with a message for the person importing
     */
    public static function Open(string $path, string $originalName = ''): self
    {
        $name = $originalName !== '' ? basename($originalName) : basename($path);
        if (is_dir($path))
        {
            $file = rtrim($path, '/') . '/content.json';
            if (!is_file($file))
                throw new ContentException("“{$name}” has no content.json.");
            return new self(self::Decode((string)file_get_contents($file, false, null, 0, self::MAX_JSON + 1), $name), $name, \Xepress\Support\Files::Real($path) ?: $path);
        }
        if (!is_file($path) || !is_readable($path))
            throw new ContentException("Can't read “{$name}”.");

        $head = (string)file_get_contents($path, false, null, 0, 4);
        if ($head === "PK\x03\x04")
            return self::OpenZip($path, $name);
        if (filesize($path) > self::MAX_JSON)
            throw new ContentException("“{$name}” is bigger than " . MediaStore::Bytes(self::MAX_JSON) . '. Put the media files beside it in a .zip instead of inside it.');
        return new self(self::Decode((string)file_get_contents($path), $name), $name);
    }

    private static function OpenZip(string $path, string $name): self
    {
        if (!class_exists(\ZipArchive::class))
            throw new ContentException('Importing a .zip needs PHP\'s zip extension (php-zip). A single .json file works without it.');
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true)
            throw new ContentException("“{$name}” isn't a readable .zip file.");
        // content.json at the top, or inside the one folder the zip was made from.
        $prefix = null;
        for ($i = 0; $i < $zip->numFiles; $i++)
        {
            $entry = (string)$zip->getNameIndex($i);
            if ($entry === 'content.json' || preg_match('#^[^/]+/content\.json$#', $entry))
            {
                $candidate = substr($entry, 0, -strlen('content.json'));
                if ($prefix === null || strlen($candidate) < strlen($prefix))
                    $prefix = $candidate;
            }
        }
        if ($prefix === null)
            throw new ContentException("“{$name}” has no content.json at the top.");
        $stat = $zip->statName($prefix . 'content.json');
        if ($stat === false || $stat['size'] > self::MAX_JSON)
            throw new ContentException("content.json in “{$name}” is too big.");
        return new self(self::Decode((string)$zip->getFromName($prefix . 'content.json'), $name), $name, null, $zip, $prefix);
    }

    private static function Decode(string $json, string $name): array
    {
        if (strlen($json) > self::MAX_JSON)
            throw new ContentException("“{$name}” is too big.");
        try
        {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        }
        catch (\JsonException $e)
        {
            throw new ContentException("“{$name}” isn't valid JSON: " . $e->getMessage() . '.');
        }
        if (!is_array($data) || array_is_list($data))
            throw new ContentException("“{$name}” should hold one JSON object, starting with {\"format\": \"" . self::FORMAT . '", "version": 1}.');
        if (($data['format'] ?? null) !== self::FORMAT)
            throw new ContentException("“{$name}” isn't an xepress content file: it needs \"format\": \"" . self::FORMAT . '".');
        $version = $data['version'] ?? null;
        if (!is_int($version) || $version < 1)
            throw new ContentException("“{$name}” needs \"version\": 1.");
        if ($version > self::VERSION)
            throw new ContentException("“{$name}” is format version $version; this xepress reads up to version " . self::VERSION . '. Update xepress first.');
        return $data;
    }

    /** True when files can be read from the package (a .zip or a folder). */
    public function HasFiles(): bool
    {
        return $this->directory !== null || $this->zip !== null;
    }

    /** A clean relative path, or null when it tries to leave the package. */
    public static function CleanPath(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)|[\x00-\x1f:]#', $path) || strlen($path) > 255)
            return null;
        return $path;
    }

    /**
     * The contents of a file in the package.
     *
     * @throws ContentException when it's missing, too big or outside the package
     */
    public function Read(string $path): string
    {
        $clean = self::CleanPath($path) ?? throw new ContentException("“{$path}” isn't a file path inside the package.");
        if ($this->zip !== null)
        {
            $stat = $this->zip->statName($this->zipPrefix . $clean);
            if ($stat === false)
                throw new ContentException("“{$clean}” isn't in the .zip.");
            if ($stat['size'] > self::MAX_FILE)
                throw new ContentException("“{$clean}” is bigger than " . MediaStore::Bytes(self::MAX_FILE) . '.');
            $contents = $this->zip->getFromName($this->zipPrefix . $clean);
            if ($contents === false || strlen($contents) > self::MAX_FILE)
                throw new ContentException("“{$clean}” couldn't be read from the .zip.");
            return $contents;
        }
        if ($this->directory !== null)
        {
            $file = \Xepress\Support\Files::Real($this->directory . '/' . $clean);
            if ($file === false || !is_file($file) || !str_starts_with($file, $this->directory . DIRECTORY_SEPARATOR))
                throw new ContentException("“{$clean}” isn't in the package.");
            if (filesize($file) > self::MAX_FILE)
                throw new ContentException("“{$clean}” is bigger than " . MediaStore::Bytes(self::MAX_FILE) . '.');
            return (string)file_get_contents($file);
        }
        throw new ContentException("“{$clean}” is named as a file, but a single .json has no files beside it: zip them together, or put the file in \"data\" (base64).");
    }

    /** True when the package has that file. */
    public function Exists(string $path): bool
    {
        $clean = self::CleanPath($path);
        if ($clean === null)
            return false;
        if ($this->zip !== null)
            return $this->zip->statName($this->zipPrefix . $clean) !== false;
        if ($this->directory !== null)
        {
            $file = \Xepress\Support\Files::Real($this->directory . '/' . $clean);
            return $file !== false && is_file($file) && str_starts_with($file, $this->directory . DIRECTORY_SEPARATOR);
        }
        return false;
    }

    /**
     * The content packs that come with xepress (content/<name>/content.json), for the installer.
     *
     * @return array<string, array{name: string, title: string, summary: string, path: string}> by folder name
     */
    public static function Bundled(string $root): array
    {
        $packs = [];
        foreach (\Xepress\Support\Files::Glob("$root/content/*/content.json") ?: [] as $file)
        {
            $slug = basename(dirname($file));
            if (!preg_match('/^[a-z0-9-]+$/', $slug))
                continue;
            $data = json_decode((string)file_get_contents($file, false, null, 0, self::MAX_JSON), true);
            if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT)
                continue;
            $packs[$slug] = [
                'name' => $slug,
                'title' => is_string($data['title'] ?? null) ? $data['title'] : $slug,
                'summary' => is_string($data['summary'] ?? null) ? $data['summary'] : '',
                'path' => dirname($file),
            ];
        }
        ksort($packs);
        return $packs;
    }
}
