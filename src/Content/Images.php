<?php

namespace Xepress\Content;

/**
 * Smaller copies of large images and optimising them, with PHP's GD (no other software needed).
 *
 * - Variants: a "thumb" (fits 480 × 480: the media library, pickers) and a "medium" (fits 1600 × 1600: pages,
 *   through srcset), saved next to the original as "<name>-thumb.webp" / "<name>-medium.webp" (WebP when GD can write
 *   it, else the original's format). Only made when the original is bigger than the box.
 * - Optimise: re-save an image as JPEG, WebP or PNG at a quality, optionally no wider than a width.
 *
 * JPEG, PNG, WebP and still GIFs; animated GIFs and WebPs are left alone (GD would keep only the first frame). Images
 * too big for PHP's memory_limit are left alone too. JPEGs are turned the right way up from their EXIF orientation.
 */
final class Images
{
    /** name => the box it fits in */
    public const SIZES = ['thumb' => 480, 'medium' => 1600];
    public const QUALITY = 82;
    /** Formats Optimise can write: name => [mime, extension]. */
    public const FORMATS = ['jpeg' => ['image/jpeg', 'jpg'], 'webp' => ['image/webp', 'webp'], 'png' => ['image/png', 'png']];

    /** True when GD can read this kind of image (and so make variants or optimise it). */
    public static function CanRead(string $mime): bool
    {
        return match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg'),
            'image/png' => function_exists('imagecreatefrompng'),
            'image/webp' => function_exists('imagecreatefromwebp'),
            'image/gif' => function_exists('imagecreatefromgif'),
            default => false,
        };
    }

    /** True when GD can write this format ('jpeg' | 'webp' | 'png'). */
    public static function CanWrite(string $format): bool
    {
        return isset(self::FORMATS[$format]) && function_exists('image' . $format);
    }

    /** The format variants are saved in: WebP when possible. */
    public static function VariantFormat(string $mime): string
    {
        if (self::CanWrite('webp'))
            return 'webp';
        return $mime === 'image/jpeg' ? 'jpeg' : 'png';
    }

    /** An animated GIF or WebP (several frames). */
    public static function Animated(string $file, string $mime): bool
    {
        $data = (string)@file_get_contents($file, false, null, 0, 4 * 1024 * 1024);
        if ($mime === 'image/gif')
            return preg_match_all('/\x00\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $data) > 1;
        if ($mime === 'image/webp')
            return str_contains(substr($data, 0, 64), 'ANIM') || str_contains($data, 'ANMF');
        return false;
    }

    // region Variants

    /**
     * Makes the variants an image needs (none when it's small, not an image GD reads, animated or too big for memory).
     * $fits(int $bytes, string $file): bool is asked before each one is kept (the storage limit); a refused one is
     * removed again.
     *
     * @return array<string, array{path: string, width: int, height: int, size: int}>
     */
    public static function Variants(string $uploads, string $path, string $mime, ?callable $fits = null): array
    {
        $file = "$uploads/$path";
        if (!self::CanRead($mime) || !is_file($file) || self::Animated($file, $mime))
            return [];
        [$width, $height] = @getimagesize($file) ?: [0, 0];
        if (!$width || !$height || max($width, $height) <= min(self::SIZES) || !self::FitsMemory($width, $height))
            return [];
        $image = self::Load($file, $mime);
        if ($image === null)
            return [];

        $format = self::VariantFormat($mime);
        $out = [];
        try
        {
            foreach (self::SIZES as $name => $box)
            {
                if (max(imagesx($image), imagesy($image)) <= $box)
                    continue;
                $small = self::Fit($image, $box, $box);
                $relative = self::Stem($path) . "-$name." . self::FORMATS[$format][1];
                $target = "$uploads/$relative";
                $saved = self::Save($small, $target, $format, self::QUALITY);
                $size = $saved ? (int)filesize($target) : 0;
                // Only worth keeping when it's lighter than the original (a simple graphic can be smaller as a PNG).
                if ($saved && $size >= (int)filesize($file))
                    $saved = !@unlink($target) && false;
                if ($saved && ($fits === null || $fits($size, $target)))
                    $out[$name] = ['path' => $relative, 'width' => imagesx($small), 'height' => imagesy($small), 'size' => $size];
                elseif ($saved)
                    @unlink($target);
            }
        }
        catch (\Throwable)
        {
            // A broken file, or GD giving up: the image simply has no smaller copies.
        }
        return $out;
    }

    /** The variants' files (from the media row's `variants` JSON). @return string[] */
    public static function Paths(?string $variants): array
    {
        $list = json_decode((string)$variants, true);
        return is_array($list) ? array_values(array_filter(array_map(fn($v) => is_array($v) ? ($v['path'] ?? null) : null, $list), 'is_string')) : [];
    }

    // endregion

    // region Optimise

    /**
     * Re-saves an image: as $format ('keep' | 'jpeg' | 'webp' | 'png') at $quality (JPEG/WebP, 40–95), no wider than
     * $maxWidth (0 = as it is). The new file goes next to the old one (a new name when the format changes; the caller
     * swaps them). Returns null when it can't (not an image GD reads, animated, too big) and 'smaller' false when the
     * result wouldn't be smaller in the same format and size (then nothing is written).
     *
     * @return array{path: string, mime: string, size: int, width: int, height: int, smaller: bool}|null
     */
    public static function Optimise(string $uploads, string $path, string $mime, string $format, int $quality, int $maxWidth): ?array
    {
        $file = "$uploads/$path";
        if (!self::CanRead($mime) || !is_file($file) || self::Animated($file, $mime))
            return null;
        if ($format === 'keep')
            $format = match ($mime) { 'image/jpeg' => 'jpeg', 'image/webp' => 'webp', default => 'png' };
        if (!self::CanWrite($format))
            return null;
        [$width, $height] = @getimagesize($file) ?: [0, 0];
        if (!$width || !self::FitsMemory($width, $height))
            return null;
        $image = self::Load($file, $mime);
        if ($image === null)
            return null;
        $quality = max(40, min(95, $quality));
        $resized = $maxWidth > 0 && imagesx($image) > $maxWidth;
        if ($resized)
            $image = self::Fit($image, $maxWidth, PHP_INT_MAX);

        [$newMime, $extension] = self::FORMATS[$format];
        $sameName = $newMime === $mime;
        $relative = $sameName ? $path : self::Free($uploads, self::Stem($path) . ".$extension");
        $temp = "$uploads/" . self::Stem($path) . '.optimising-' . bin2hex(random_bytes(3)) . ".$extension";
        if (!self::Save($image, $temp, $format, $quality))
        {
            @unlink($temp);
            return null;
        }
        $size = (int)filesize($temp);
        if ($sameName && !$resized && $size >= (int)filesize($file) && !self::Rotated($file, $mime))
        {
            @unlink($temp);
            return ['path' => $path, 'mime' => $mime, 'size' => (int)filesize($file), 'width' => imagesx($image), 'height' => imagesy($image), 'smaller' => false];
        }
        if (!rename($temp, "$uploads/$relative"))
        {
            @unlink($temp);
            return null;
        }
        @chmod("$uploads/$relative", 0644);
        return ['path' => $relative, 'mime' => $newMime, 'size' => $size, 'width' => imagesx($image), 'height' => imagesy($image), 'smaller' => true];
    }

    /** Cleans what a form sends: format, quality, max width. */
    public static function Options(array $input): array
    {
        $format = (string)($input['format'] ?? 'keep');
        return [
            'format' => $format === 'keep' || self::CanWrite($format) ? $format : 'keep',
            'quality' => max(40, min(95, (int)($input['quality'] ?? self::QUALITY) ?: self::QUALITY)),
            'max' => in_array((int)($input['max'] ?? 0), [0, 800, 1280, 1600, 1920, 2560, 3840], true) ? (int)($input['max'] ?? 0) : 0,
        ];
    }

    // endregion

    // region GD

    /** Enough memory to open it (GD keeps 4 bytes a pixel, plus copies while resizing)? */
    public static function FitsMemory(int $width, int $height): bool
    {
        $limit = trim((string)ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1')
            return $width * $height <= 100_000_000;
        $bytes = (int)$limit * match (strtolower(substr($limit, -1))) { 'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1 };
        return memory_get_usage() + $width * $height * 4 * 2.2 + 8 * 1024 ** 2 < $bytes;
    }

    private static function Load(string $file, string $mime): ?\GdImage
    {
        $image = @match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($file),
            'image/png' => imagecreatefrompng($file),
            'image/webp' => imagecreatefromwebp($file),
            'image/gif' => imagecreatefromgif($file),
            default => false,
        };
        if (!$image instanceof \GdImage)
            return null;
        if (!imageistruecolor($image))
            imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        return $mime === 'image/jpeg' ? self::Upright($image, $file) : $image;
    }

    /** EXIF orientation 2–8: turned and flipped so it looks the way the camera meant. */
    private static function Upright(\GdImage $image, string $file): \GdImage
    {
        $orientation = self::Orientation($file);
        if ($orientation < 2)
            return $image;
        if (in_array($orientation, [2, 4, 5, 7], true))
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        $angle = match ($orientation) { 3, 4 => 180, 5, 6 => -90, 7, 8 => 90, default => 0 };
        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }

    private static function Rotated(string $file, string $mime): bool
    {
        return $mime === 'image/jpeg' && self::Orientation($file) >= 2;
    }

    private static function Orientation(string $file): int
    {
        if (!function_exists('exif_read_data'))
            return 1;
        $exif = @exif_read_data($file);
        return is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
    }

    /** A copy that fits $maxWidth × $maxHeight (alpha kept). */
    private static function Fit(\GdImage $image, int $maxWidth, int $maxHeight): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $maxWidth / $width, $maxHeight / $height);
        $newWidth = max(1, (int)round($width * $scale));
        $newHeight = max(1, (int)round($height * $scale));
        $copy = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagefill($copy, 0, 0, imagecolorallocatealpha($copy, 0, 0, 0, 127));
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        return $copy;
    }

    private static function Save(\GdImage $image, string $file, string $format, int $quality): bool
    {
        if (!is_dir(dirname($file)))
            return false;
        return match ($format) {
            'jpeg' => imagejpeg(self::OnWhite($image), $file, $quality),
            'webp' => imagewebp($image, $file, $quality),
            'png' => imagepng($image, $file, 9),
            default => false,
        };
    }

    /** JPEG has no transparency: transparent parts become white, not black. */
    private static function OnWhite(\GdImage $image): \GdImage
    {
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagealphablending($flat, true);
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        imageinterlace($flat, true);   // progressive: shows while it loads
        return $flat;
    }

    // endregion

    /** "2026/12/photo-ab12cd.jpg" → "2026/12/photo-ab12cd" */
    private static function Stem(string $path): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        return $extension === '' ? $path : substr($path, 0, -strlen($extension) - 1);
    }

    /** $relative, or "<stem>-2.<ext>"… when that name is taken. */
    private static function Free(string $uploads, string $relative): string
    {
        $stem = self::Stem($relative);
        $extension = pathinfo($relative, PATHINFO_EXTENSION);
        for ($n = 2; is_file("$uploads/$relative"); $n++)
            $relative = "$stem-$n.$extension";
        return $relative;
    }
}
