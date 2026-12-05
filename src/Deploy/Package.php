<?php

namespace Xepress\Deploy;

/**
 * The copy of xepress that goes on a server: a commit of this repository (never uncommitted changes, never local
 * files such as storage/config.php or the database), with Composer's production install (vendor/ without dev tools,
 * which also compiles build/ and copies public/plugins/), minus what a server doesn't need.
 */
final class Package
{
    /** Left out of the upload (paths from the top; a folder takes everything in it). */
    public const EXCLUDE = ['.git', '.github', '.gitignore', '.gitattributes', '.editorconfig', 'tests', '.phpunit.cache',
        'phpunit.xml.dist', 'phpunit.xml', 'CLAUDE.md', 'composer.local.json', 'composer.local.lock', 'deploy.json', 'marketplace'];

    /** @param callable(string):void $log */
    public function __construct(private string $root, private $log = null)
    {
        $this->log ??= fn(string $line) => null;
    }

    /** The commit $ref names (a branch, tag or hash). */
    public function Commit(string $ref = 'HEAD'): string
    {
        [$code, $out] = self::Run(['git', '-C', $this->root, 'rev-parse', '--verify', '--quiet', "$ref^{commit}"]);
        if ($code !== 0 || !preg_match('/^[0-9a-f]{40,64}$/', trim($out)))
            throw new \RuntimeException("git doesn't know $ref here.");
        return trim($out);
    }

    /** Files changed but not committed: they are NOT deployed. */
    public function Uncommitted(): array
    {
        [$code, $out] = self::Run(['git', '-C', $this->root, 'status', '--porcelain', '--untracked-files=no']);
        return $code === 0 ? array_values(array_filter(array_map('trim', explode("\n", $out)))) : [];
    }

    /**
     * A ready-to-upload folder for $commit in $dir (made once per commit and reused: delete it, or pass $rebuild, to
     * make it again). Returns the folder.
     */
    public function Build(string $commit, string $dir, string $composer = 'composer', bool $rebuild = false): string
    {
        $done = "$dir/.xepress-package";
        if (!$rebuild && is_file($done) && trim((string)file_get_contents($done)) === $commit)
        {
            ($this->log)("Using the package already made for " . substr($commit, 0, 10) . " in $dir");
            return $dir;
        }
        if (is_dir($dir))
            self::RemoveTree($dir);
        @mkdir(dirname($dir), 0775, true);

        ($this->log)('Copying commit ' . substr($commit, 0, 10) . ' …');
        // A local clone (no hard links, no line-ending conversion), then that commit, then without .git.
        $this->Must(['git', '-c', 'core.autocrlf=false', 'clone', '--quiet', '--no-hardlinks', '--no-checkout', $this->root, $dir], 'git clone');
        $this->Must(['git', '-C', $dir, '-c', 'core.autocrlf=false', 'checkout', '--quiet', '--detach', $commit], 'git checkout');
        self::RemoveTree("$dir/.git");

        ($this->log)('composer install --no-dev (this also builds the admin and the themes) …');
        $cmd = str_ends_with($composer, '.phar') ? [PHP_BINARY, $composer] : [$composer];
        $this->Must(array_merge($cmd, ['install', '--no-dev', '--prefer-dist', '--optimize-autoloader',
            '--no-interaction', '--no-progress', '--working-dir=' . $dir]), 'composer install');

        foreach (self::EXCLUDE as $path)
        {
            $full = "$dir/$path";
            if (is_dir($full))
                self::RemoveTree($full);
            elseif (is_file($full))
                unlink($full);
        }
        // Packages Composer had to clone keep their .git: not for a server.
        $gits = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$dir/vendor", \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST) as $file)
            if ($file->isDir() && $file->getFilename() === '.git')
                $gits[] = $file->getPathname();
        foreach ($gits as $git)
            self::RemoveTree($git);
        // Whatever the build left in storage/ or public/uploads/ is server data, never uploaded.
        foreach (self::Walk($dir) as $path)
            if (Deployer::ServerOwned($path))
                unlink("$dir/$path");
        file_put_contents($done, $commit);
        return $dir;
    }

    /** Every file under $dir as a relative path with forward slashes, sorted (the package marker left out). */
    public static function Walk(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file)
        {
            if (!$file->isFile())
                continue;
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            if ($path !== '.xepress-package')
                $files[] = $path;
        }
        sort($files, SORT_STRING);
        return $files;
    }

    /** Write the package as a .zip, everything at the top level (for hPanel's File Manager: upload, extract). */
    public static function Zip(string $dir, string $zipFile): int
    {
        if (!class_exists(\ZipArchive::class))
            throw new \RuntimeException("PHP's zip extension isn't installed.");
        @unlink($zipFile);
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::CREATE) !== true)
            throw new \RuntimeException("Can't write $zipFile.");
        $files = self::Walk($dir);
        foreach ($files as $path)
            $zip->addFile("$dir/$path", $path);
        // Empty folders a server needs.
        foreach (['storage', 'public/uploads'] as $folder)
            $zip->addEmptyDir($folder);
        if (!$zip->close())
            throw new \RuntimeException("Can't write $zipFile.");
        return count($files);
    }

    public static function RemoveTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir))
        {
            @unlink($dir);
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file)
        {
            if ($file->isDir() && !$file->isLink())
                @rmdir($file->getPathname());
            else
            {
                @chmod($file->getPathname(), 0666);   // git's pack files are read-only (Windows won't delete them otherwise)
                @unlink($file->getPathname());
            }
        }
        @rmdir($dir);
    }

    private function Must(array $cmd, string $what): void
    {
        [$code, $out] = self::Run($cmd, true);
        if ($code !== 0)
            throw new \RuntimeException("$what failed:\n" . trim($out));
    }

    /** Run a program without a shell; returns [exit code, output]. */
    public static function Run(array $cmd, bool $withErrors = false): array
    {
        // On Windows a command line is always parsed by its own rules; quote every part.
        $line = PHP_OS_FAMILY === 'Windows' ? implode(' ', array_map('escapeshellarg', $cmd)) : $cmd;
        $proc = @proc_open($line, [1 => ['pipe', 'w'], 2 => $withErrors ? ['redirect', 1] : ['pipe', 'w']], $pipes);
        if (!is_resource($proc))
            return [127, "Can't run $cmd[0]."];
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (isset($pipes[2]))
        {
            stream_get_contents($pipes[2]);
            fclose($pipes[2]);
        }
        return [proc_close($proc), (string)$out];
    }
}
