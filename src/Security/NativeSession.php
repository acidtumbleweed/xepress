<?php

namespace Xepress\Security;

final class NativeSession extends Session
{
    /**
     * @param string $domain   Shared with sub-sites ('.example.com'): one sign-in for the main site and every sub-site.
     *                         The cookie then has its own name, and sessions live in the main site's $folder, so every
     *                         site on the server reads the same ones whatever PHP's own settings are.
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

        session_name($domain === '' ? 'xepress' : 'xepress_shared');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $domain === '' && $path !== '' ? $path : '/',
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if ($domain !== '' && $folder !== '' && (is_dir($folder) || @mkdir($folder, 0770, true)) && is_writable($folder))
        {
            session_save_path($folder);
            // Some systems clean PHP's own session folder with a cron job and switch PHP's clean-up off: this one is ours.
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '100');
            ini_set('session.gc_maxlifetime', '86400');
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

    public function Destroy(): void
    {
        $_SESSION = [];
        session_destroy();
    }
}
