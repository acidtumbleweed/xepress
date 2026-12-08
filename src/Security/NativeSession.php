<?php

namespace Xepress\Security;

final class NativeSession extends Session
{
    /** How long a sign-in lasts without a request (the editor pings while it's open, so writing never runs out). */
    public const IDLE_SECONDS = 86400;

    /**
     * @param string $domain   Shared with sub-sites ('.example.com'): one sign-in for the main site and every sub-site.
     *                         The cookie then has its own name.
     * @param string $folder   Where sessions live (the main site's storage/sessions), whatever PHP's own settings are:
     *                         shared hosts empty PHP's folder after ~24 minutes without a request, which signed people
     *                         out while they wrote (and lost what they were saving).
     */
    public function __construct(bool $secure, string $path = '/', string $domain = '', string $folder = '')
    {
        if (session_status() === PHP_SESSION_ACTIVE)
            return;

        // Sign-in just became shared (the first sub-site): carry this browser's session over to the shared cookie,
        // so nobody is signed out by it.
        $carried = null;
        $old = $_COOKIE['xepress'] ?? null;
        if ($domain !== '' && !isset($_COOKIE['xepress_shared']) && is_string($old) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $old))
        {
            session_name('xepress');
            ini_set('session.use_strict_mode', '1');
            if (@session_start(['read_and_close' => true]))
                $carried = $_SESSION;
            $_SESSION = [];
            setcookie('xepress', '', ['expires' => 1, 'path' => $path === '' ? '/' : $path, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        }

        $name = $domain === '' ? 'xepress' : 'xepress_shared';
        $ours = $folder !== '' && (is_dir($folder) || @mkdir($folder, 0770, true)) && is_writable($folder);
        // Sessions just moved into our own folder: carry this browser's session over from PHP's, so nobody is signed
        // out by the move.
        $id = $_COOKIE[$name] ?? null;
        if ($ours && $carried === null && is_string($id) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $id) && !is_file("$folder/sess_$id"))
        {
            session_name($name);
            ini_set('session.use_strict_mode', '1');
            if (@session_start(['read_and_close' => true]))
                $carried = $_SESSION;
            $_SESSION = [];
        }

        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $domain === '' && $path !== '' ? $path : '/',
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if ($ours)
        {
            session_save_path($folder);
            // Some systems clean PHP's own session folder with a cron job and switch PHP's clean-up off: this one is ours.
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '100');
            ini_set('session.gc_maxlifetime', (string)self::IDLE_SECONDS);
        }
        ini_set('session.use_strict_mode', '1');
        session_start();
        if (is_array($carried) && $carried !== [] && $_SESSION === [])
            $_SESSION = $carried;
    }

    public function Get(string $key, mixed $default = null): mixed { return $_SESSION[$key] ?? $default; }

    public function Set(string $key, mixed $value): void { $_SESSION[$key] = $value; }

    public function Remove(string $key): void { unset($_SESSION[$key]); }

    public function Regenerate(): void { session_regenerate_id(true); }

    public function Released(callable $wait): mixed
    {
        if (session_status() !== PHP_SESSION_ACTIVE)
            return $wait();
        session_write_close();
        try
        {
            return $wait();
        }
        finally
        {
            @session_start();
        }
    }

    public function Destroy(): void
    {
        $_SESSION = [];
        session_destroy();
    }
}
