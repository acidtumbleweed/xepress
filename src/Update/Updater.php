<?php

namespace Xepress\Update;

use Xepress\Config;
use Xepress\Deploy\Deployer;
use Xepress\Deploy\FolderRemote;
use Xepress\Deploy\Package;
use Xepress\Plugin\Http;

/**
 * A site updating itself to a newer xepress release: asks the release feed (GitHub's latest release) what's out,
 * downloads the release's .zip and its signature, checks it against ReleaseKeys, and writes it over the site's own
 * files with the same Deployer bin/deploy uses (so storage/ and public/uploads/ are never touched, and files that left
 * xepress are removed). The files it replaces go into a .zip in storage/backups first. The database updates itself on
 * the next request; Finish() rebuilds what was compiled on the site.
 *
 * It only runs where PHP may write xepress's own files (shared hosting, where PHP runs as your account) and the
 * site isn't a git checkout; 'updates' => false in storage/config.php switches it off.
 */
final class Updater
{
    public const SOURCE = 'https://api.github.com/repos/acidtumbleweed/xepress/releases/latest';
    /** The last check, in storage/ (also read by the admin menu, which never calls out itself). */
    public const CHECK_FILE = 'update-check.json';
    /** Written after an update, read (and removed) by Finish(). */
    public const DONE_FILE = 'update-done.json';
    public const CHECK_EVERY = 12 * 3600;
    public const MAX_UNPACKED = 300 * 1024 * 1024;
    /** Folders an update writes; each must be writable by PHP. */
    public const CODE_FOLDERS = ['src', 'vendor', 'views', 'public', 'build', 'themes', 'bin', 'database', 'content', 'plugins'];

    /** For tests: the trusted keys instead of ReleaseKeys::KEYS. */
    public static ?array $keys = null;

    public function __construct(
        private readonly string $root,
        private readonly string $storage,
        private readonly Http $http,
        private readonly string $current = Config::VERSION,
        private readonly string $source = self::SOURCE,
        private readonly bool $enabled = true,
    ) {}

    public static function For(Config $config): self
    {
        return new self($config->root, $config->storage,
            new Http($config->storage . '/cache/http', 'xepress/' . Config::VERSION . ' (updates)'),
            Config::VERSION, $config->UpdateSource(), $config->Updates());
    }

    public function Current(): string
    {
        return $this->current;
    }

    private static function Keys(): array
    {
        return self::$keys ?? ReleaseKeys::KEYS;
    }

    /** Why this site can't update itself from the admin, or null when it can. */
    public function Blocker(): ?string
    {
        if (!$this->enabled)
            return 'Updating from the admin is switched off on this server (\'updates\' => false in storage/config.php).';
        if (is_dir("$this->root/.git"))
            return 'This site is a git checkout: update it with git pull and composer install (README: Updating), so git keeps track of its files.';
        if (!class_exists(\ZipArchive::class))
            return 'PHP\'s zip extension isn\'t installed here.';
        if (!function_exists('sodium_crypto_sign_verify_detached'))
            return 'PHP\'s sodium extension isn\'t installed here, so a release\'s signature can\'t be checked.';
        if (self::Keys() === [])
            return 'This copy of xepress has no release key yet, so it can\'t check that an update is genuine.';
        $notWritable = [];
        foreach (['.', ...self::CODE_FOLDERS] as $folder)
            if (is_dir("$this->root/$folder") && !is_writable("$this->root/$folder"))
                $notWritable[] = $folder === '.' ? 'the site\'s folder' : "$folder/";
        if (is_file("$this->root/src/Config.php") && !is_writable("$this->root/src/Config.php"))
            $notWritable[] = 'src/Config.php';
        if ($notWritable)
            return 'PHP can\'t write xepress\'s own files here (' . implode(', ', array_slice($notWritable, 0, 4)) . '). That\'s normal on a server set up as in the README, where your account owns the code: update over SSH (git pull, composer install) or with bin/deploy.';
        return null;
    }

    /** The last check's result (no network): ['checked_at', 'release' => ?array, 'error' => ?string], or null. */
    public function Known(): ?array
    {
        $data = json_decode((string)@file_get_contents("$this->storage/" . self::CHECK_FILE), true);
        return is_array($data) ? $data : null;
    }

    /** True when the last check found a release newer than this one (for a badge; never calls out). */
    public function Available(): bool
    {
        $release = $this->Known()['release'] ?? null;
        return is_array($release) && $this->Newer($release);
    }

    public function Newer(array $release): bool
    {
        return version_compare((string)$release['version'], $this->current, '>');
    }

    /**
     * The latest release (asking the feed when the last check is older than CHECK_EVERY, or $refresh):
     * ['checked_at', 'release' => {version, name, notes, url, published_at, zip, sig} | null, 'error' => ?string].
     */
    public function Check(bool $refresh = false): array
    {
        $known = $this->Known();
        if (!$refresh && $known !== null && strtotime($known['checked_at'] ?? '') > time() - self::CHECK_EVERY)
            return $known;

        $result = ['checked_at' => gmdate('Y-m-d H:i:s'), 'release' => null, 'error' => null];
        $answer = $this->http->Get($this->source, ['headers' => ['Accept' => 'application/vnd.github+json'], 'timeout' => 10]);
        if (!$answer['ok'] || !is_array($answer['json']))
            $result['error'] = $answer['status'] === 404 ? 'No release has been published yet.' : 'Couldn\'t reach the release feed (' . ($answer['error'] ?? 'no answer') . ').';
        else
        {
            $release = self::ParseRelease($answer['json']);
            if (is_string($release))
                $result['error'] = $release;
            else
                $result['release'] = $release;
        }
        @mkdir($this->storage, 0775, true);
        @file_put_contents("$this->storage/" . self::CHECK_FILE, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        return $result;
    }

    /** A GitHub release → what we need, or why it can't be used. */
    public static function ParseRelease(array $json): array|string
    {
        $version = ltrim((string)($json['tag_name'] ?? ''), 'vV');
        if (!preg_match(Release::VERSION_PATTERN, $version))
            return 'The latest release has no version number xepress understands.';
        $assets = [];
        foreach ((array)($json['assets'] ?? []) as $asset)
            if (is_array($asset) && is_string($asset['name'] ?? null) && is_string($asset['browser_download_url'] ?? null))
                $assets[$asset['name']] = $asset['browser_download_url'];
        $zip = $assets["xepress-$version.zip"] ?? null;
        $sig = $assets["xepress-$version.zip.sig"] ?? null;
        if (!$zip || !$sig || !str_starts_with($zip, 'https://') || !str_starts_with($sig, 'https://'))
            return "Release $version has no signed package (xepress-$version.zip and .zip.sig).";
        return [
            'version' => $version,
            'name' => mb_substr((string)($json['name'] ?? ''), 0, 200) ?: "xepress $version",
            'notes' => mb_substr((string)($json['body'] ?? ''), 0, 20000),
            'url' => is_string($json['html_url'] ?? null) && str_starts_with($json['html_url'], 'https://') ? $json['html_url'] : '',
            'published_at' => substr((string)($json['published_at'] ?? ''), 0, 10),
            'zip' => $zip,
            'sig' => $sig,
        ];
    }

    /**
     * Download, check and install $release. Returns ['from', 'to', 'uploaded', 'deleted', 'backup'].
     *
     * @param callable(string):void|null $log
     */
    public function Apply(array $release, ?callable $log = null): array
    {
        $log ??= fn(string $line) => null;
        if ($blocker = $this->Blocker())
            throw new \RuntimeException($blocker);
        $version = (string)($release['version'] ?? '');
        if (!preg_match(Release::VERSION_PATTERN, $version))
            throw new \RuntimeException('That isn\'t a release.');
        if (!$this->Newer($release))
            throw new \RuntimeException("This site already runs $this->current.");

        // Everything this request needs from here on is loaded now: the files are about to change under it.
        foreach ([Deployer::class, FolderRemote::class, Package::class, \Xepress\Deploy\Remote::class, Release::class] as $class)
            class_exists($class) || interface_exists($class);

        $lock = @fopen("$this->storage/update.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB))
            throw new \RuntimeException('An update is already running.');
        $work = "$this->storage/updates";
        try
        {
            Package::RemoveTree($work);
            if (!@mkdir("$work/package", 0775, true))
                throw new \RuntimeException("Can't create $work.");

            $log("Downloading xepress $version …");
            $zipFile = "$work/xepress-$version.zip";
            $this->Download($release['zip'], $zipFile);
            $sig = $this->http->Get($release['sig'], ['timeout' => 30]);
            if (!$sig['ok'])
                throw new \RuntimeException('Couldn\'t download the signature (' . ($sig['error'] ?? 'no answer') . ').');
            if ($problem = Release::Verify($zipFile, $sig['body'], $version, self::Keys()))
                throw new \RuntimeException("Not installed: $problem");
            $log('Signature checked.');

            $this->Unpack($zipFile, "$work/package");
            $config = (string)@file_get_contents("$work/package/src/Config.php");
            if (!preg_match("/const VERSION = '" . preg_quote($version, '/') . "'/", $config) || !is_file("$work/package/public/index.php"))
                throw new \RuntimeException('The package isn\'t xepress ' . $version . '.');

            $files = Deployer::Hashes("$work/package");
            $deployer = new Deployer(new FolderRemote($this->root), $log);
            // A site installed by hand (zip, clone) has no manifest yet: write over it, delete nothing.
            $plan = $deployer->Plan($files, false, true);
            $backup = $this->Backup($plan, $files);
            $log(sprintf('%d files to replace, %d to remove. Earlier files saved in %s.', count($plan['upload']), count($plan['delete']), basename($backup)));
            $deployer->Apply($plan, "$work/package", $files, ['commit' => "release $version", 'version' => $version]);
            if (function_exists('opcache_reset'))
                @opcache_reset();
            file_put_contents("$this->storage/" . self::DONE_FILE, json_encode(['from' => $this->current, 'to' => $version, 'at' => gmdate('Y-m-d H:i:s')]));
            @unlink("$this->storage/" . self::CHECK_FILE);
            $log("Installed xepress $version.");
            return ['from' => $this->current, 'to' => $version, 'uploaded' => count($plan['upload']), 'deleted' => count($plan['delete']), 'backup' => $backup];
        }
        finally
        {
            Package::RemoveTree($work);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The update that was just installed and still needs Finish(), or null. */
    public function Pending(): ?array
    {
        $data = json_decode((string)@file_get_contents("$this->storage/" . self::DONE_FILE), true);
        return is_array($data) ? $data : null;
    }

    /** After an update, in a new request (new code): forget the pending marker. The caller rebuilds. */
    public function Finished(): void
    {
        @unlink("$this->storage/" . self::DONE_FILE);
    }

    private function Download(string $url, string $file): void
    {
        if (!str_starts_with($url, 'https://'))
            throw new \RuntimeException('Releases are only downloaded over https.');
        $answer = $this->http->Get($url, ['headers' => ['Accept' => 'application/octet-stream'], 'timeout' => 120]);
        if (!$answer['ok'] || $answer['body'] === '')
            throw new \RuntimeException('Couldn\'t download the release (' . ($answer['error'] ?? 'no answer') . ').');
        file_put_contents($file, $answer['body']);
    }

    /** Unpack entry by entry: only clean relative paths, never anything the server owns. */
    private function Unpack(string $zipFile, string $to): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true)
            throw new \RuntimeException('The release isn\'t a readable .zip.');
        $total = 0;
        try
        {
            for ($i = 0; $i < $zip->numFiles; $i++)
            {
                $stat = $zip->statIndex($i);
                $name = (string)$stat['name'];
                if (str_ends_with($name, '/'))
                    continue;
                if ($name === '' || str_contains($name, '\\') || str_contains($name, "\0") || str_starts_with($name, '/')
                    || preg_match('#(^|/)\.\.?(/|$)#', $name) || str_contains($name, ':'))
                    throw new \RuntimeException("The release holds a file with a path that isn't allowed ($name).");
                if (Deployer::ServerOwned($name))
                    continue;
                $total += (int)$stat['size'];
                if ($total > self::MAX_UNPACKED)
                    throw new \RuntimeException('The release is far bigger than xepress should be.');
                @mkdir(dirname("$to/$name"), 0775, true);
                $in = $zip->getStream($name);
                $out = @fopen("$to/$name", 'wb');
                if (!$in || !$out)
                    throw new \RuntimeException("Can't unpack $name.");
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
            }
        }
        finally
        {
            $zip->close();
        }
    }

    /** The files an update replaces or removes, as they are now, in storage/backups/. */
    private function Backup(array $plan, array $files): string
    {
        $dir = "$this->storage/backups";
        @mkdir($dir, 0775, true);
        $file = "$dir/xepress-$this->current-files-" . gmdate('Ymd-His') . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true)
            throw new \RuntimeException("Can't write $file.");
        foreach ([...$plan['upload'], ...$plan['delete']] as $path)
            if (is_file("$this->root/$path"))
                $zip->addFile("$this->root/$path", $path);
        if (!$zip->close() && is_file($file))
            throw new \RuntimeException("Can't write $file.");
        return $file;
    }
}
