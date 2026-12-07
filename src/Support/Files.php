<?php

namespace Xepress\Support;

/**
 * Folder listings and resolved paths that also work inside a phar (phpxe-desktop's packed apps run from
 * phar://…/app.phar, where glob() finds nothing and realpath() answers false).
 */
final class Files
{
    /**
     * glob() for the simple patterns xepress uses: wildcards (* ? [..]) in any segment, GLOB_ONLYDIR. Sorted like glob().
     *
     * @return list<string>
     */
    public static function Glob(string $pattern, int $flags = 0): array
    {
        if (!str_starts_with($pattern, 'phar://'))
            return glob($pattern, $flags) ?: [];
        $onlyDirs = ($flags & GLOB_ONLYDIR) !== 0;
        // The part before the first wildcard is a plain folder; the rest is matched segment by segment.
        $segments = explode('/', substr($pattern, 7));
        $base = 'phar://';
        $i = 0;
        for (; $i < count($segments) && strpbrk($segments[$i], '*?[') === false; $i++)
            $base .= ($i === 0 ? '' : '/') . $segments[$i];
        if ($i === count($segments))
            return file_exists($base) && (!$onlyDirs || is_dir($base)) ? [$base] : [];
        $found = [rtrim($base, '/')];
        for (; $i < count($segments); $i++)
        {
            $next = [];
            $last = $i === count($segments) - 1;
            foreach ($found as $folder)
            {
                if (!is_dir($folder))
                    continue;
                $names = scandir($folder) ?: [];
                sort($names, SORT_STRING);
                foreach ($names as $name)
                    if ($name !== '.' && $name !== '..' && fnmatch($segments[$i], $name, FNM_PERIOD))
                    {
                        $path = "$folder/$name";
                        if (!$last && !is_dir($path))
                            continue;
                        if ($last && $onlyDirs && !is_dir($path))
                            continue;
                        $next[] = $path;
                    }
            }
            $found = $next;
        }
        return $found;
    }

    /** realpath(), or inside a phar the path with . and .. worked out (false when it doesn't exist). */
    public static function Real(string $path): string|false
    {
        if (!str_starts_with($path, 'phar://'))
            return realpath($path);
        $parts = [];
        foreach (explode('/', substr($path, 7)) as $i => $part)
        {
            if ($part === '.' || ($part === '' && $i > 0))
                continue;
            if ($part === '..')
            {
                if (count($parts) <= 1)
                    return false;
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $clean = 'phar://' . implode('/', $parts);
        return file_exists($clean) ? $clean : false;
    }
}
