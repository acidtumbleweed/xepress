<?php

namespace Xepress\Http;

/**
 * An incoming request, with the route resolved relative to wherever xepress is installed: the web root, a subdirectory
 * (/blog), with pretty URLs (/blog/article/hello) or without URL rewriting (/blog/index.php/article/hello).
 */
final class Request
{
    /**
     * @param string $method    GET, POST, ...
     * @param string $route     The path inside the app, always starting with "/" ("/admin/articles/3").
     * @param string $base      Prefix for links to app routes ("/blog" or "/blog/index.php").
     * @param string $assetBase Prefix for static files in public/ ("/blog").
     */
    public function __construct(
        public readonly string $method,
        public readonly string $route,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly string $base = '',
        public readonly string $assetBase = '',
        public readonly bool $secure = false,
        public readonly string $ip = '',
    ) {}

    public static function FromGlobals(): self
    {
        $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
        $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

        // Pretty URLs when the web server rewrites to index.php (public/.htaccess sets XEPRESS_REWRITE),
        // otherwise links go through index.php, which works everywhere.
        $rewrite = getenv('XEPRESS_REWRITE') || getenv('REDIRECT_XEPRESS_REWRITE');

        // Installed as a whole folder in the web root: the root .htaccess rewrites /xepress/... into /xepress/public/...,
        // so visitors never see "/public" and links shouldn't contain it either.
        if (!str_starts_with($path, $scriptDir) && str_ends_with($scriptDir, '/public') && str_starts_with($path, substr($scriptDir, 0, -7)))
        {
            $scriptDir = substr($scriptDir, 0, -7);
            $rewrite = true;
        }

        $prefix = str_starts_with($path, "$scriptDir/index.php") ? "$scriptDir/index.php" : $scriptDir;
        $route = '/' . trim(substr($path, strlen($prefix)), '/');

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $route,
            $_GET,
            $_POST,
            $rewrite ? $scriptDir : "$scriptDir/index.php",
            $scriptDir,
            ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off',
            $_SERVER['REMOTE_ADDR'] ?? '',
        );
    }

    public function IsPost(): bool
    {
        return $this->method === 'POST';
    }

    public function Input(string $name, string $default = ''): string
    {
        $value = $this->post[$name] ?? $default;
        return is_string($value) ? trim($value) : $default;
    }

    public function Query(string $name, string $default = ''): string
    {
        $value = $this->query[$name] ?? $default;
        return is_string($value) ? $value : $default;
    }

    /** An absolute-path URL for an app route, e.g. Url('/admin') => "/blog/index.php/admin". */
    public function Url(string $route = '/'): string
    {
        return $this->base . ($route === '/' ? '/' : $route);
    }
}
