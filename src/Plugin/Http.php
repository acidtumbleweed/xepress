<?php

namespace Xepress\Plugin;

/**
 * An HTTP client for plugins that talk to other services (Scryfall, a shop, a payment provider...). GETs can be cached
 * on disk for a number of seconds, so a busy page doesn't call the service on every visit.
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

    /** @var callable|null For tests: fn(string $method, string $url, array $headers, ?string $body): array{status: int, body: string, headers: array} */
    public static $transport = null;

    public function __construct(
        private readonly string $cacheDirectory,
        private readonly string $userAgent,
    ) {}

    /** @param array{headers?: array<string, string>, cache?: int, timeout?: int} $options */
    public function Get(string $url, array $options = []): array
    {
        $ttl = max(0, (int)($options['cache'] ?? 0));
        $file = $this->cacheDirectory . '/' . sha1($url . "\0" . json_encode($options['headers'] ?? [])) . '.json';
        if ($ttl > 0 && is_file($file) && filemtime($file) > time() - $ttl)
        {
            $cached = json_decode((string)file_get_contents($file), true);
            if (is_array($cached))
                return ['cached' => true] + $cached;
        }
        $result = $this->Send('GET', $url, $options['headers'] ?? [], null, (int)($options['timeout'] ?? self::TIMEOUT));
        if ($ttl > 0 && $result['ok'])
        {
            if (!is_dir($this->cacheDirectory))
                @mkdir($this->cacheDirectory, 0775, true);
            @file_put_contents($file, json_encode($result), LOCK_EX);
        }
        return $result;
    }

    /**
     * @param array|string|null $body An array is sent as JSON.
     * @param array{headers?: array<string, string>, timeout?: int} $options
     */
    public function Post(string $url, array|string|null $body = null, array $options = []): array
    {
        $headers = $options['headers'] ?? [];
        if (is_array($body))
        {
            $body = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers += ['Content-Type' => 'application/json'];
        }
        return $this->Send('POST', $url, $headers, $body, (int)($options['timeout'] ?? self::TIMEOUT));
    }

    private function Send(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (!preg_match('#^https?://[^/\s]+#i', $url))
            return self::Result(0, '', [], 'Only http:// and https:// addresses can be fetched.');
        $headers += ['User-Agent' => $this->userAgent, 'Accept' => 'application/json, */*;q=0.8'];

        try
        {
            if (self::$transport !== null)
            {
                $answer = (self::$transport)($method, $url, $headers, $body);
                return self::Result((int)$answer['status'], (string)$answer['body'], $answer['headers'] ?? []);
            }
            return function_exists('curl_init') ? $this->Curl($method, $url, $headers, $body, $timeout) : $this->Stream($method, $url, $headers, $body, $timeout);
        }
        catch (\Throwable $e)
        {
            return self::Result(0, '', [], $e->getMessage());
        }
    }

    private function Curl(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $responseHeaders = [];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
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
        return self::Result($status, $answer === false ? '' : substr((string)$answer, 0, self::MAX_BODY), $responseHeaders, $error);
    }

    private function Stream(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", array_map(fn($k, $v) => "$k: $v", array_keys($headers), $headers)),
            'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 5,
        ]]);
        $answer = @file_get_contents($url, false, $context, 0, self::MAX_BODY);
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
