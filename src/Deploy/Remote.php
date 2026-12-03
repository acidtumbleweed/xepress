<?php

namespace Xepress\Deploy;

/**
 * Where a deploy writes: an FTP account (FtpRemote) or a folder (FolderRemote, for tests or a mounted drive). Paths are
 * relative to the target's base folder, with forward slashes ("public/index.php").
 */
interface Remote
{
    /** A file's contents, or null when it isn't there. */
    public function Get(string $path): ?string;

    /** Upload a local file to $path (its folder must exist: MakeDirs). */
    public function Put(string $path, string $local): void;

    /** Replace $to with $from (an existing $to is overwritten). */
    public function Rename(string $from, string $to): void;

    public function Delete(string $path): void;

    /** Create $dir and its parents when missing. */
    public function MakeDirs(string $dir): void;

    /** Remove $dir if it's empty; false when it couldn't (not empty, not there). */
    public function RemoveDir(string $dir): bool;

    /** The names directly inside $dir ('' = the base folder), without . and ..; [] when it's missing. */
    public function List(string $dir): array;

    /** Where this points, for messages ("ftp://user@host/public_html"). */
    public function Describe(): string;

    public function Close(): void;
}
