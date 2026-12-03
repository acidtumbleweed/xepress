<?php

namespace Xepress\Deploy;

/**
 * An FTP account as a deploy target. With $tls (the default) it speaks explicit FTPS (AUTH TLS), so the password and
 * the files travel encrypted; PHP's FTP extension does not check the server's certificate, so this protects against
 * eavesdropping, not against a server pretending to be yours. A dropped connection is reopened once per operation.
 */
final class FtpRemote implements Remote
{
    /** @var \FTP\Connection|null */
    private $ftp = null;
    /** @var array<string, true> folders known to exist */
    private array $dirs = [];

    public function __construct(
        private string $host,
        private string $user,
        #[\SensitiveParameter] private string $password,
        private string $base = '/',
        private int $port = 21,
        private bool $tls = true,
        private bool $passive = true,
        private int $timeout = 30,
    ) {
        if (!function_exists('ftp_connect'))
            throw new \RuntimeException("PHP's ftp extension isn't installed (on Ubuntu: sudo apt install php-ftp, or enable extension=ftp in php.ini).");
        if ($tls && !function_exists('ftp_ssl_connect'))
            throw new \RuntimeException("This PHP has no FTPS (ftp_ssl_connect). Use a PHP built with OpenSSL, or set \"tls\": false if you accept a plain-text password.");
        $this->base = '/' . trim($base, '/');
        $this->Connect();
    }

    private function Connect(): void
    {
        $this->ftp = null;
        $this->dirs = [];
        $ftp = $this->tls ? @ftp_ssl_connect($this->host, $this->port, $this->timeout) : @ftp_connect($this->host, $this->port, $this->timeout);
        if (!$ftp)
            throw new \RuntimeException("Can't reach $this->host:$this->port.");
        if (!@ftp_login($ftp, $this->user, $this->password))
        {
            $error = error_get_last()['message'] ?? '';
            @ftp_close($ftp);
            throw new \RuntimeException("$this->host refused the sign-in for $this->user" . ($error ? " ($error)" : '') . '.'
                . ($this->tls ? ' If the server has no FTPS, set "tls": false for this target.' : ''));
        }
        // The data connection goes to the address we connected to, not one the server names (wrong behind NAT).
        @ftp_set_option($ftp, FTP_USEPASVADDRESS, false);
        ftp_pasv($ftp, $this->passive);
        $this->ftp = $ftp;
    }

    private function Path(string $path): string
    {
        $path = trim($path, '/');
        return $this->base === '/' ? "/$path" : ($path === '' ? $this->base : "$this->base/$path");
    }

    /** Run $try; when it fails, reconnect and run it once more. */
    private function Retry(callable $try, string $what): mixed
    {
        $result = $this->ftp ? $try($this->ftp) : false;
        if ($result !== false)
            return $result;
        $this->Connect();
        $result = $try($this->ftp);
        if ($result === false)
            throw new \RuntimeException("FTP: can't $what" . (($e = error_get_last()['message'] ?? '') ? " ($e)" : '') . '.');
        return $result;
    }

    public function Get(string $path): ?string
    {
        $stream = fopen('php://temp', 'w+');
        $ok = @ftp_fget($this->ftp, $stream, $this->Path($path), FTP_BINARY);
        if (!$ok)
        {
            fclose($stream);
            return null;
        }
        rewind($stream);
        $data = (string)stream_get_contents($stream);
        fclose($stream);
        return $data;
    }

    public function Put(string $path, string $local): void
    {
        $remote = $this->Path($path);
        $this->Retry(fn($ftp) => @ftp_put($ftp, $remote, $local, FTP_BINARY), "upload $path");
    }

    public function Rename(string $from, string $to): void
    {
        $a = $this->Path($from);
        $b = $this->Path($to);
        if (@ftp_rename($this->ftp, $a, $b))
            return;
        // Some servers won't rename over an existing file: remove it first.
        @ftp_delete($this->ftp, $b);
        $this->Retry(fn($ftp) => @ftp_rename($ftp, $a, $b), "rename $from to $to");
    }

    public function Delete(string $path): void
    {
        $remote = $this->Path($path);
        if (@ftp_delete($this->ftp, $remote))
            return;
        // Already gone counts as deleted.
        if (@ftp_size($this->ftp, $remote) < 0)
            return;
        $this->Retry(fn($ftp) => @ftp_delete($ftp, $remote), "delete $path");
    }

    public function MakeDirs(string $dir): void
    {
        $dir = trim($dir, '/');
        if ($dir === '' || isset($this->dirs[$dir]))
            return;
        $parts = explode('/', $dir);
        $sofar = '';
        foreach ($parts as $part)
        {
            $sofar = $sofar === '' ? $part : "$sofar/$part";
            if (isset($this->dirs[$sofar]))
                continue;
            $full = $this->Path($sofar);
            if (!@ftp_mkdir($this->ftp, $full) && !@ftp_chdir($this->ftp, $full))
                $this->Retry(fn($ftp) => @ftp_mkdir($ftp, $full) ?: @ftp_chdir($ftp, $full), "create the folder $sofar");
            $this->dirs[$sofar] = true;
        }
    }

    public function RemoveDir(string $dir): bool
    {
        $ok = @ftp_rmdir($this->ftp, $this->Path($dir));
        if ($ok)
            unset($this->dirs[trim($dir, '/')]);
        return $ok;
    }

    public function List(string $dir): array
    {
        $out = [];
        // Dot files (.htaccess) are often missing from a plain listing, so ask with -a as well.
        foreach ([$this->Path($dir), '-a ' . $this->Path($dir)] as $ask)
            foreach (@ftp_nlist($this->ftp, $ask) ?: [] as $name)
            {
                $name = basename(str_replace('\\', '/', $name));
                if ($name !== '.' && $name !== '..' && $name !== '')
                    $out[$name] = true;
            }
        return array_keys($out);
    }

    public function Describe(): string
    {
        return ($this->tls ? 'ftps' : 'ftp') . "://$this->user@$this->host" . ($this->port !== 21 ? ":$this->port" : '') . $this->base;
    }

    public function Close(): void
    {
        if ($this->ftp)
            @ftp_close($this->ftp);
        $this->ftp = null;
    }
}
