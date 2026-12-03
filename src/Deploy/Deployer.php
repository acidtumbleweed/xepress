<?php

namespace Xepress\Deploy;

/**
 * Brings a server up to date with a package, uploading only what changed. What was uploaded last time is kept on the
 * server in MANIFEST (path => sha1), so a deploy knows what changed and which files it may delete: only files it put
 * there itself. Everything the site makes (storage/: database, config, themes, backups; public/uploads/; builds of
 * themes and plugins added on the site) is never uploaded, overwritten or deleted.
 */
final class Deployer
{
    public const MANIFEST = 'storage/deploy-manifest.json';

    /** What a new hosting account's web folder may already hold: removed by the first deploy. */
    public const PLACEHOLDERS = ['default.php', 'index.html', 'index.htm'];

    /** Uploaded last, so a visitor never reaches new entry points before the code behind them. */
    public const LAST = ['public/index.php', '.htaccess'];

    private const SAVE_EVERY = 100;

    /** @param callable(string):void $log */
    public function __construct(private Remote $remote, private $log = null)
    {
        $this->log ??= fn(string $line) => null;
    }

    /** Files that belong to the server, not the package (relative paths): never uploaded over, never deleted. */
    public static function ServerOwned(string $path): bool
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if ($path === 'storage/.htaccess' || $path === 'storage/README.md' || $path === 'public/uploads/.htaccess')
            return false;
        // sub/: the sub-sites (Admin → Sites), each with its own storage and uploads.
        return str_starts_with($path, 'storage/') || str_starts_with($path, 'public/uploads/') || str_starts_with($path, 'sub/');
    }

    /** path => sha1 for every file of the package in $dir. */
    public static function Hashes(string $dir): array
    {
        $files = [];
        foreach (Package::Walk($dir) as $path)
            if (!self::ServerOwned($path))
                $files[$path] = sha1_file("$dir/$path");
        return $files;
    }

    /**
     * What a deploy of $files would do; changes nothing. Returns upload (paths), delete (paths), unchanged (count),
     * placeholders (to remove), first (no earlier deploy found), blockers (reasons not to go ahead).
     */
    public function Plan(array $files, bool $fresh = false, bool $force = false): array
    {
        $previous = $this->Manifest();
        $before = $previous['files'] ?? [];
        $plan = ['upload' => [], 'delete' => [], 'unchanged' => 0, 'placeholders' => [], 'first' => $previous === null,
            'previous' => $previous, 'blockers' => []];

        foreach ($files as $path => $hash)
        {
            if (!$fresh && ($before[$path] ?? null) === $hash)
                $plan['unchanged']++;
            else
                $plan['upload'][] = $path;
        }
        foreach (array_keys($before) as $path)
            if (!isset($files[$path]) && !self::ServerOwned($path))
                $plan['delete'][] = $path;

        usort($plan['upload'], fn($a, $b) => [array_search($a, self::LAST) !== false ? 1 + array_search($a, self::LAST) : 0, $a]
            <=> [array_search($b, self::LAST) !== false ? 1 + array_search($b, self::LAST) : 0, $b]);

        if ($previous === null)
        {
            $other = [];
            foreach ($this->remote->List('') as $name)
            {
                if (in_array(strtolower($name), self::PLACEHOLDERS, true) && !isset($files[$name]))
                    $plan['placeholders'][] = $name;
                else
                    $other[] = $name;
            }
            if ($other && !$force)
                $plan['blockers'][] = 'The folder isn\'t empty and xepress was never deployed there (found: '
                    . implode(', ', array_slice($other, 0, 8)) . (count($other) > 8 ? ', …' : '') . '). '
                    . 'Deploy into an empty folder, or pass --force to upload over what is there (nothing is deleted).';
        }
        return $plan;
    }

    /** Carry out Plan()'s result with the package in $dir. Returns the new manifest. */
    public function Apply(array $plan, string $dir, array $files, array $about = []): array
    {
        if ($plan['blockers'])
            throw new \RuntimeException(implode("\n", $plan['blockers']));

        // The manifest grows as files go up, so a deploy cut short is picked up where it stopped.
        $known = $plan['previous']['files'] ?? [];
        $manifest = function () use (&$known, $about): array
        {
            return ['format' => 1, 'deployed_at' => gmdate('Y-m-d H:i:s')] + $about + ['files' => $known];
        };
        $live = !$plan['first'];
        $total = count($plan['upload']);
        $done = 0;
        $made = [];
        $this->remote->MakeDirs('storage');
        foreach ($plan['upload'] as $path)
        {
            $folder = dirname($path);
            if ($folder !== '.' && !isset($made[$folder]))
            {
                $this->remote->MakeDirs($folder);
                $made[$folder] = true;
            }
            if ($live)
            {
                // A live site keeps serving the old file until the new one is complete.
                $temp = ($folder === '.' ? '' : "$folder/") . '.' . basename($path) . '.xpdeploy';
                $this->remote->Put($temp, "$dir/$path");
                $this->remote->Rename($temp, $path);
            }
            else
                $this->remote->Put($path, "$dir/$path");
            $known[$path] = $files[$path];
            $done++;
            if ($done % self::SAVE_EVERY === 0)
            {
                $this->Save($manifest());
                ($this->log)("  $done / $total uploaded");
            }
        }
        if ($total)
            $this->Save($manifest());

        $folders = [];
        foreach ($plan['delete'] as $path)
        {
            $this->remote->Delete($path);
            unset($known[$path]);
            ($this->log)("  deleted $path");
            for ($f = dirname($path); $f !== '.' && $f !== ''; $f = dirname($f))
                $folders[$f] = true;
        }
        // Folders the deleted files leave empty (the deepest first; one that still holds anything stays).
        $folders = array_keys($folders);
        usort($folders, fn($a, $b) => substr_count($b, '/') <=> substr_count($a, '/'));
        foreach ($folders as $folder)
            if (!self::ServerOwned("$folder/x") && $folder !== 'storage' && $folder !== 'public/uploads')
                $this->remote->RemoveDir($folder);

        foreach ($plan['placeholders'] as $name)
        {
            $this->remote->Delete($name);
            ($this->log)("  removed the host's placeholder $name");
        }

        $final = $manifest();
        $this->Save($final);
        return $final;
    }

    /** The manifest of the last deploy, or null when there is none. */
    public function Manifest(): ?array
    {
        $json = $this->remote->Get(self::MANIFEST);
        if ($json === null)
            return null;
        $data = json_decode($json, true);
        return is_array($data) && is_array($data['files'] ?? null) ? $data : null;
    }

    private function Save(array $manifest): void
    {
        $temp = tempnam(sys_get_temp_dir(), 'xpm');
        file_put_contents($temp, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        try
        {
            $this->remote->MakeDirs('storage');
            $this->remote->Put(self::MANIFEST . '.xpdeploy', $temp);
            $this->remote->Rename(self::MANIFEST . '.xpdeploy', self::MANIFEST);
        }
        finally
        {
            @unlink($temp);
        }
    }
}
