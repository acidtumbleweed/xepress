<?php

namespace Xepress\Storage;

use Xepress\Config;
use Xepress\Content\MediaStore;
use Xepress\Sites\Sites;

/**
 * How much room uploaded files may take, so a site (or a server full of sub-sites) fits its disk.
 *
 * - The main site's limit ('storage_limit' in storage/config.php, or XEPRESS_STORAGE_LIMIT) is GLOBAL: the main
 *   site's uploads plus every sub-site's count against it.
 * - A sub-site may also have its own, smaller limit ('storage_limit' in its own storage/config.php, set from the main
 *   site's Admin → Tools → Storage).
 * - Whatever the limits, a file is refused when it would leave the disk with less than RESERVE free.
 *
 * What counts is everything in a site's uploads folder: the media library, the bin (its files stay until it's
 * emptied) and profile pictures. Each site's total is counted from the disk and kept in storage/storage-usage.json,
 * adjusted on every store and removal, and counted again after RECOUNT seconds.
 */
final class Quota
{
    /** Room always left free on the disk. */
    public const RESERVE = 64 * 1024 * 1024;
    /** How old a count may get before the folder is walked again. */
    public const RECOUNT = 3600;
    /** From this share of a limit on, the admin warns. */
    public const WARN = 0.9;
    private const FILE = 'storage-usage.json';

    public function __construct(private readonly Config $config) {}

    // region Limits and sizes

    /** "10G", "500 MB", "2.5 GB", 1073741824 → bytes; "", "0", "off", "none" or nonsense → null (no limit). */
    public static function ParseBytes(mixed $value): ?int
    {
        if (is_int($value))
            return $value > 0 ? $value : null;
        if (!is_string($value) || !preg_match('/^\s*(\d+(?:\.\d+)?)\s*([kmgt]?)i?b?\s*$/i', $value, $m))
            return null;
        $bytes = (int)round((float)$m[1] * 1024 ** match (strtolower($m[2])) { 'k' => 1, 'm' => 2, 'g' => 3, 't' => 4, default => 0 });
        return $bytes > 0 ? $bytes : null;
    }

    /** "1.4 MB", "2 GB", "1.5 TB". */
    public static function Size(int $bytes): string
    {
        return $bytes >= 1024 ** 4 ? round($bytes / 1024 ** 4, 1) . ' TB' : MediaStore::Bytes($bytes);
    }

    /** The limit stored for $config's site (its own; on the main site that's the global one). Null = none. */
    public static function LimitOf(Config $config): ?int
    {
        if (!$config->IsSub())
        {
            $env = getenv('XEPRESS_STORAGE_LIMIT');
            if (is_string($env) && trim($env) !== '')
                return self::ParseBytes($env);
        }
        return self::ParseBytes($config->installation['storage_limit'] ?? null);
    }

    /** True when the main site's limit comes from XEPRESS_STORAGE_LIMIT (then it can't be changed in the admin). */
    public static function FromEnvironment(): bool
    {
        $env = getenv('XEPRESS_STORAGE_LIMIT');
        return is_string($env) && trim($env) !== '';
    }

    /** Saves a site's limit in its storage/config.php (null removes it). Returns the new Config. */
    public static function SetLimit(Config $config, ?int $bytes): Config
    {
        $installation = $config->installation ?? [];
        if ($bytes === null)
            unset($installation['storage_limit']);
        else
            $installation['storage_limit'] = $bytes;
        return $config->Write($installation);
    }

    // endregion

    // region Usage

    /** Bytes in $config's uploads folder (counted again when the count is older than RECOUNT, or $fresh). */
    public static function UsedBy(Config $config, bool $fresh = false): int
    {
        $file = $config->storage . '/' . self::FILE;
        $saved = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        if (!$fresh && is_array($saved) && is_int($saved['bytes'] ?? null) && time() - (int)($saved['counted_at'] ?? 0) < self::RECOUNT)
            return max(0, $saved['bytes']);
        $bytes = self::Count($config->Uploads());
        self::Save($config, $bytes);
        return $bytes;
    }

    /** Walks a folder and adds up its files. */
    public static function Count(string $folder): int
    {
        if (!is_dir($folder))
            return 0;
        $bytes = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file)
            if ($file->isFile() && !$file->isLink())
                $bytes += $file->getSize();
        return $bytes;
    }

    private static function Save(Config $config, int $bytes): void
    {
        if (is_dir($config->storage))
            @file_put_contents($config->storage . '/' . self::FILE, json_encode(['bytes' => max(0, $bytes), 'counted_at' => time()]), LOCK_EX);
    }

    /** This site's uploads. */
    public function Used(bool $fresh = false): int
    {
        return self::UsedBy($this->config, $fresh);
    }

    /** Every site's uploads, by name ('' = the main site). @return array<string, int> */
    public function AllSites(bool $fresh = false): array
    {
        $main = $this->config->Main();
        $out = ['' => self::UsedBy($main, $fresh)];
        foreach ((new Sites($main))->All() as $name => $site)
            $out[$name] = self::UsedBy($main->ForSite($site['folder']), $fresh);
        return $out;
    }

    /** A file of $bytes was stored / removed: the count follows without walking the folder (or is made, from the disk). */
    public function Added(int $bytes): void
    {
        $this->Adjust($bytes);
    }

    public function Removed(int $bytes): void
    {
        $this->Adjust(-$bytes);
    }

    private function Adjust(int $bytes): void
    {
        $file = $this->config->storage . '/' . self::FILE;
        $saved = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        if (is_array($saved) && is_int($saved['bytes'] ?? null) && time() - (int)($saved['counted_at'] ?? 0) < self::RECOUNT)
            @file_put_contents($file, json_encode(['bytes' => max(0, $saved['bytes'] + $bytes), 'counted_at' => (int)$saved['counted_at']]), LOCK_EX);
        else
            self::UsedBy($this->config, true);   // the file is already there (or gone): counting includes it
    }

    /** Free space on the disk the uploads are on (null when PHP can't tell). */
    public function DiskFree(): ?int
    {
        $folder = $this->config->Uploads();
        while (!is_dir($folder) && dirname($folder) !== $folder)
            $folder = dirname($folder);
        $free = @disk_free_space($folder);
        return $free === false ? null : (int)$free;
    }

    public function DiskTotal(): ?int
    {
        $folder = $this->config->Uploads();
        while (!is_dir($folder) && dirname($folder) !== $folder)
            $folder = dirname($folder);
        $total = @disk_total_space($folder);
        return $total === false ? null : (int)$total;
    }

    // endregion

    // region Room

    /**
     * Every limit that applies here: kind ('site' | 'global' | 'disk'), limit, used, room (bytes left; never below 0).
     *
     * @return list<array{kind: string, limit: int, used: int, room: int}>
     */
    public function Limits(): array
    {
        $out = [];
        if ($this->config->IsSub() && ($own = self::LimitOf($this->config)) !== null)
            $out[] = ['kind' => 'site', 'limit' => $own, 'used' => $used = $this->Used(), 'room' => max(0, $own - $used)];
        if (($global = self::LimitOf($this->config->Main())) !== null)
        {
            $used = array_sum($this->AllSites());
            $out[] = ['kind' => 'global', 'limit' => $global, 'used' => $used, 'room' => max(0, $global - $used)];
        }
        if (($free = $this->DiskFree()) !== null)
            $out[] = ['kind' => 'disk', 'limit' => $free, 'used' => 0, 'room' => max(0, $free - self::RESERVE)];
        return $out;
    }

    /** Bytes that can still be stored (null = no limit applies and the disk can't be measured). */
    public function Room(): ?int
    {
        $rooms = array_column($this->Limits(), 'room');
        return $rooms === [] ? null : min($rooms);
    }

    /**
     * Throws (a message for the person uploading) when a file of $bytes doesn't fit.
     *
     * @throws \RuntimeException
     */
    public function Check(int $bytes, string $name): void
    {
        foreach ($this->Limits() as $limit)
        {
            if ($bytes <= $limit['room'])
                continue;
            $what = "“{$name}” (" . self::Size($bytes) . ') doesn\'t fit: ';
            throw new \RuntimeException($what . match ($limit['kind']) {
                'site' => 'this site\'s files take ' . self::Size($limit['used']) . ' of its ' . self::Size($limit['limit']) . '.',
                'global' => ($this->config->IsSub() || count($this->AllSites()) > 1 ? 'the sites\' files take ' : 'the site\'s files take ')
                    . self::Size($limit['used']) . ' of the ' . self::Size($limit['limit']) . ' allowed.',
                default => 'the server\'s disk is nearly full (' . self::Size($limit['limit']) . ' free).',
            } . ($limit['kind'] === 'disk' ? ' Ask whoever runs the server for more room.' : ' Empty the bin or delete files you don\'t need to make room.'));
        }
    }

    /**
     * For the admin: the tightest limit here as a meter (null when no limit is set): used, limit, percent, level
     * (ok | warn | full), and texts.
     */
    public function Meter(): ?array
    {
        $tightest = null;
        foreach ($this->Limits() as $limit)
            if ($limit['kind'] !== 'disk' && ($tightest === null || $limit['room'] < $tightest['room']))
                $tightest = $limit;
        if ($tightest === null)
            return null;
        $share = $tightest['limit'] > 0 ? $tightest['used'] / $tightest['limit'] : 1;
        return [
            'kind' => $tightest['kind'],
            'used' => $tightest['used'], 'limit' => $tightest['limit'], 'room' => $tightest['room'],
            'usedText' => self::Size($tightest['used']), 'limitText' => self::Size($tightest['limit']), 'roomText' => self::Size($tightest['room']),
            'percent' => (int)min(100, floor($share * 100)),
            'level' => $tightest['room'] <= 0 ? 'full' : ($share >= self::WARN ? 'warn' : 'ok'),
            'color' => $tightest['room'] <= 0 ? 'is-danger' : ($share >= self::WARN ? 'is-warning' : 'is-success'),
            'shared' => $tightest['kind'] === 'global' && ($this->config->IsSub() || count($this->AllSites()) > 1),
        ];
    }

    // endregion
}
