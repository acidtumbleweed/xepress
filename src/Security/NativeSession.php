<?php

namespace Xepress\Security;

final class NativeSession extends Session
{
    public function __construct(bool $secure, string $path = '/')
    {
        if (session_status() === PHP_SESSION_ACTIVE)
            return;

        session_name('xepress');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $path === '' ? '/' : $path,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();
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
