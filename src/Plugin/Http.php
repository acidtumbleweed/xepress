<?php

namespace Xepress\Plugin;

/**
 * An HTTP client for plugins that talk to other services (Scryfall, a shop, a payment provider...). GETs (and POSTs
 * that only read) can be cached on disk for a number of seconds, so a busy page doesn't call the service on every
 * visit. Successful answers are kept that long, "not found" (404) ones at most an hour; errors never.
 *
 *   $r = $api->Http()->Get('https://api.scryfall.com/cards/named?exact=Black+Lotus', ['cache' => 86400]);
 *   if ($r['ok']) $card = $r['json'];
 *
 * Every call returns ['ok' => 2xx?, 'status' => int (0 = no answer), 'body' => string, 'json' => mixed|null,
 * 'headers' => [lower-case name => value], 'error' => ?string, 'cached' => bool]. It never throws.
 */
final class Http
{
    public const TIMEOUT = 10;
    public const MAX_BODY = 10 * 1024 * 1024;
    /** "Not found" answers are cached too (a page asking for something that isn't there), for at most this long. */
    public const NOT_FOUND_CACHE = 3600;

    /** @var callable|null For tests: fn(string $method, string $url, array $headers, ?string $body, bool $follow): array{status: int, body: string, headers: array} */
    public static $transport = null;

    public function __construct(
        private readonly string $cacheDirectory,
        private readonly string $userAgent,
    ) {}

    /** @param array{headers?: array<string, string>, cache?: int, timeout?: int, follow?: bool, max?: int} $options follow: false = return a redirect as it is (its location in headers); max: the most bytes kept (default MAX_BODY) */
    public function Get(string $url, array $options = []): array
    {
        return $this->Cached('GET', $url, null, $options['headers'] ?? [], $options);
    }

    /**
     * @param array|string|null $body An array is sent as JSON.
     * @param array{headers?: array<string, string>, cache?: int, timeout?: int} $options cache: only for POSTs that
     *        just read (a search, a lookup of many things at once); the answer is kept by address + body.
     */
    public function Post(string $url, array|string|null $body = null, array $options = []): array
    {
        $headers = $options['headers'] ?? [];
        if (is_array($body))
        {
            $body = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers += ['Content-Type' => 'application/json'];
        }
        return $this->Cached('POST', $url, $body, $headers, $options);
    }

    private function Cached(string $method, string $url, ?string $body, array $headers, array $options): array
    {
        $ttl = max(0, (int)($options['cache'] ?? 0));
        $file = $this->cacheDirectory . '/' . sha1($method . "\0" . $url . "\0" . json_encode($headers) . "\0" . $body) . '.json';
        if ($ttl > 0 && is_file($file))
        {
            $cached = json_decode((string)file_get_contents($file), true);
            $age = time() - (int)filemtime($file);
            if (is_array($cached) && $age < (($cached['status'] ?? 0) === 404 ? min($ttl, self::NOT_FOUND_CACHE) : $ttl))
                return ['cached' => true] + $cached;
        }
        $result = $this->Send($method, $url, $headers, $body, (int)($options['timeout'] ?? self::TIMEOUT), (bool)($options['follow'] ?? true), (int)($options['max'] ?? self::MAX_BODY));
        if ($ttl > 0 && ($result['ok'] || $result['status'] === 404))
        {
            if (!is_dir($this->cacheDirectory))
                @mkdir($this->cacheDirectory, 0775, true);
            @file_put_contents($file, json_encode($result), LOCK_EX);
        }
        return $result;
    }

    private function Send(string $method, string $url, array $headers, ?string $body, int $timeout, bool $follow = true, int $max = self::MAX_BODY): array
    {
        if (!preg_match('#^https?://[^/\s]+#i', $url))
            return self::Result(0, '', [], 'Only http:// and https:// addresses can be fetched.');
        $headers += ['User-Agent' => $this->userAgent, 'Accept' => 'application/json, */*;q=0.8'];

        try
        {
            if (self::$transport !== null)
            {
                $answer = (self::$transport)($method, $url, $headers, $body, $follow);
                return self::Result((int)$answer['status'], substr((string)$answer['body'], 0, $max), $answer['headers'] ?? []);
            }
            return function_exists('curl_init') ? $this->Curl($method, $url, $headers, $body, $timeout, $follow, $max) : $this->Stream($method, $url, $headers, $body, $timeout, $follow, $max);
        }
        catch (\Throwable $e)
        {
            return self::Result(0, '', [], $e->getMessage());
        }
    }

    private function Curl(string $method, string $url, array $headers, ?string $body, int $timeout, bool $follow = true, int $max = self::MAX_BODY): array
    {
        $responseHeaders = [];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => array_map(fn($k, $v) => "$k: $v", array_keys($headers), $headers),
            CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$responseHeaders) {
                if (str_contains($line, ':'))
                {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null)
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        $answer = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = $answer === false ? curl_error($curl) : null;
        curl_close($curl);
        return self::Result($status, $answer === false ? '' : substr((string)$answer, 0, $max), $responseHeaders, $error);
    }

    private function Stream(string $method, string $url, array $headers, ?string $body, int $timeout, bool $follow = true, int $max = self::MAX_BODY): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", array_map(fn($k, $v) => "$k: $v", array_keys($headers), $headers)),
            'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => $follow ? 1 : 0, 'max_redirects' => 5,
        ]]);
        $answer = @file_get_contents($url, false, $context, 0, $max);
        $status = 0;
        $responseHeaders = [];
        foreach ($http_response_header ?? [] as $line)
        {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m))
                $status = (int)$m[1];
            elseif (str_contains($line, ':'))
            {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
        }
        return self::Result($status, $answer === false ? '' : $answer, $responseHeaders, $answer === false ? 'The service didn\'t answer.' : null);
    }

    private static function Result(int $status, string $body, array $headers, ?string $error = null): array
    {
        $json = json_decode($body, true);
        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $body,
            'json' => json_last_error() === JSON_ERROR_NONE ? $json : null,
            'headers' => $headers,
            'error' => $error ?? ($status >= 400 ? "The service answered $status." : null),
            'cached' => false,
        ];
    }
}
