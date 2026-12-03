<?php

namespace Xepress\Content;

/**
 * Stores uploaded files under public/uploads/YYYY/MM/. A file's type is decided by its content (fileinfo), never by
 * the name or what the browser claims, and only allow-listed types are accepted, each saved with the extension that
 * belongs to its type. So nothing uploaded can ever be run as code. SVG is refused because it can carry scripts.
 */
final class MediaStore
{
    /** Allowed MIME types => the extension files of that type are stored with. */
    public const TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif',
        'application/pdf' => 'pdf', 'application/zip' => 'zip', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
        'video/mp4' => 'mp4', 'video/webm' => 'webm',
        'application/msword' => 'doc', 'application/vnd.ms-excel' => 'xls', 'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.text' => 'odt', 'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
    ];

    /**
     * @param string $directory   Absolute path of the uploads folder (public/uploads).
     * @param bool   $fromRequest True for real uploads (verified with move_uploaded_file); false lets tests store files.
     */
    public function __construct(
        private readonly string $directory,
        private readonly int $maxBytes = 25 * 1024 * 1024,
        private readonly bool $fromRequest = true,
        private readonly ?\Xepress\Storage\Quota $quota = null,
    ) {}

    /** The storage limits it checks (null when none are checked, as in some tests). */
    public function Quota(): ?\Xepress\Storage\Quota
    {
        return $this->quota;
    }

    /** The largest file it takes: its own limit, and for real uploads also PHP's upload limits. */
    public function MaxBytes(): int
    {
        if (!$this->fromRequest)
            return $this->maxBytes;
        return min($this->maxBytes, self::IniBytes(ini_get('upload_max_filesize')) ?: PHP_INT_MAX, self::IniBytes(ini_get('post_max_size')) ?: PHP_INT_MAX);
    }

    /**
     * Saves one uploaded file ($_FILES-style array).
     *
     * @return array{path: string, name: string, mime: string, size: int, width: ?int, height: ?int}
     * @throws \RuntimeException with a message fit for the user.
     */
    public function Store(array $file): array
    {
        $name = basename((string)($file['name'] ?? 'file'));
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > $this->MaxBytes())
            throw new \RuntimeException("“{$name}” is too large. The limit is " . self::Bytes($this->MaxBytes()) . '.');
        if ($error !== UPLOAD_ERR_OK)
            throw new \RuntimeException("“{$name}” didn't upload completely. Please try again.");

        $tmp = (string)$file['tmp_name'];
        if ($this->fromRequest && !is_uploaded_file($tmp))
            throw new \RuntimeException("“{$name}” isn't a valid upload.");

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream';
        $extension = self::TYPES[$mime] ?? null;
        if ($extension === null)
            throw new \RuntimeException("“{$name}” is a type of file that can't be uploaded ($mime). Images, PDFs, office documents, audio, video, ZIP and text files are allowed.");

        // Room for it: the site's (and all the sites') storage limit, and the disk.
        $this->quota?->Check((int)filesize($tmp), $name);

        [$width, $height] = str_starts_with($mime, 'image/') ? (@getimagesize($tmp) ?: [null, null]) : [null, null];

        $folder = gmdate('Y/m');
        $base = Slug::From(pathinfo($name, PATHINFO_FILENAME));
        $relative = "$folder/$base-" . bin2hex(random_bytes(3)) . ".$extension";
        $target = "$this->directory/$relative";
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true) && !is_dir(dirname($target)))
            throw new \RuntimeException('The uploads folder isn\'t writable. Make public/uploads writable by the web server.');

        $moved = $this->fromRequest ? move_uploaded_file($tmp, $target) : rename($tmp, $target);
        if (!$moved)
            throw new \RuntimeException("“{$name}” couldn't be saved. Make public/uploads writable by the web server.");
        @chmod($target, 0644);
        $this->quota?->Added((int)filesize($target));

        return ['path' => $relative, 'name' => $name, 'mime' => $mime, 'size' => filesize($target), 'width' => $width ? (int)$width : null, 'height' => $height ? (int)$height : null];
    }

    public function Remove(string $path): void
    {
        $file = realpath("$this->directory/$path");
        if ($file !== false && str_starts_with($file, realpath($this->directory) . DIRECTORY_SEPARATOR))
        {
            $bytes = (int)@filesize($file);
            if (@unlink($file))
                $this->quota?->Removed($bytes);
        }
    }

    /** "1.4 MB" */
    public static function Bytes(int $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit)
            if ($bytes < 1024 ** ($i + 1) || $unit === 'GB')
                return ($i === 0 ? $bytes : round($bytes / 1024 ** $i, 1)) . " $unit";
        return "$bytes B";
    }

    private static function IniBytes(string|false $value): int
    {
        if ($value === false || $value === '')
            return 0;
        $number = (int)$value;
        return match (strtolower(substr(trim($value), -1))) { 'g' => $number * 1024 ** 3, 'm' => $number * 1024 ** 2, 'k' => $number * 1024, default => $number };
    }
}
