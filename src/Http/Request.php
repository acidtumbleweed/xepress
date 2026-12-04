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
        public readonly array $files = [],
        public readonly string $host = '',
        public readonly array $headers = [],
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
            self::Files($_FILES),
            strtolower((string)preg_replace('/[^A-Za-z0-9.:\[\]-]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))),
            self::Headers($_SERVER),
        );
    }

    /**
     * Flattens $_FILES into a list of single-file arrays, however the fields were named (file, files[], files[0]...).
     *
     * @return array<int, array{name: string, type: string, tmp_name: string, error: int, size: int}>
     */
    public static function Files(array $files): array
    {
        $list = [];
        foreach ($files as $field)
        {
            if (!is_array($field['name'] ?? null))
            {
                if (($field['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)
                    $list[] = $field;
                continue;
            }
            $flat = fn(array $values) => iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveArrayIterator($values)), false);
            $names = $flat($field['name']);
            $types = $flat($field['type']);
            $tmps = $flat($field['tmp_name']);
            $errors = $flat($field['error']);
            $sizes = $flat($field['size']);
            foreach ($names as $i => $name)
                if ($errors[$i] !== UPLOAD_ERR_NO_FILE)
                    $list[] = ['name' => $name, 'type' => $types[$i], 'tmp_name' => $tmps[$i], 'error' => $errors[$i], 'size' => $sizes[$i]];
        }
        return $list;
    }

    /** The few request headers xepress reads (analytics, mostly), lower-case names => values. */
    public static function Headers(array $server): array
    {
        $out = [];
        foreach (['user-agent', 'referer', 'dnt', 'sec-gpc', 'sec-purpose', 'purpose', 'x-purpose', 'x-moz', 'origin'] as $name)
        {
            $value = $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;
            if (is_string($value) && $value !== '')
                $out[$name] = substr($value, 0, 1000);
        }
        return $out;
    }

    /** A request header (lower-case name), '' when it wasn't sent. */
    public function Header(string $name): string
    {
        return (string)($this->headers[strtolower($name)] ?? '');
    }

    /** True for requests made by the admin's scripts (they ask for JSON). */
    public function WantsJson(): bool
    {
        return ($this->query['format'] ?? '') === 'json';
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

    /**
     * The address this request came to (scheme and host), as the browser said: only a suggestion (the installer's
     * default for the site's address). Never build emailed links from it: use the configured address (Mailer::Link).
     */
    public function Origin(): string
    {
        return $this->host === '' ? '' : ($this->secure ? 'https' : 'http') . '://' . $this->host;
    }

    /** An absolute-path URL for an app route, e.g. Url('/admin') => "/blog/index.php/admin". */
    public function Url(string $route = '/'): string
    {
        return $this->base . ($route === '/' ? '/' : $route);
    }
}
