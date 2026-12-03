<?php

namespace Xepress\Deploy;

/** A deploy target that is a local folder: tests, or a copy on a mounted drive. */
class FolderRemote implements Remote
{
    public function __construct(private string $base)
    {
        $this->base = rtrim($base, '/\\');
        if (!is_dir($this->base) && !@mkdir($this->base, 0775, true))
            throw new \RuntimeException("Can't create $this->base.");
    }

    private function Path(string $path): string
    {
        return $path === '' ? $this->base : $this->base . '/' . ltrim($path, '/');
    }

    public function Get(string $path): ?string
    {
        $file = $this->Path($path);
        return is_file($file) ? (string)file_get_contents($file) : null;
    }

    public function Put(string $path, string $local): void
    {
        if (!@copy($local, $this->Path($path)))
            throw new \RuntimeException("Can't write $path.");
    }

    public function Rename(string $from, string $to): void
    {
        if (!@rename($this->Path($from), $this->Path($to)))
            throw new \RuntimeException("Can't rename $from to $to.");
    }

    public function Delete(string $path): void
    {
        $file = $this->Path($path);
        if (is_file($file) && !@unlink($file))
            throw new \RuntimeException("Can't delete $path.");
    }

    public function MakeDirs(string $dir): void
    {
        $full = $this->Path($dir);
        if (!is_dir($full) && !@mkdir($full, 0775, true))
            throw new \RuntimeException("Can't create $dir.");
    }

    public function RemoveDir(string $dir): bool
    {
        return @rmdir($this->Path($dir));
    }

    public function List(string $dir): array
    {
        $full = $this->Path($dir);
        return is_dir($full) ? array_values(array_diff(scandir($full) ?: [], ['.', '..'])) : [];
    }

    public function Describe(): string
    {
        return $this->base;
    }

    public function Close(): void
    {
    }
}
