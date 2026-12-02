<?php

namespace Xepress\Http;

final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $body = '',
        public readonly int $status = 200,
        public array $headers = []
    ) {}

    public static function Html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function Json(array $data, int $status = 200): self
    {
        return new self(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $status, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function Redirect(string $url): self
    {
        return new self('', 303, ['Location' => $url]);
    }

    public static function Text(string $text, int $status = 200): self
    {
        return new self($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function Send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value)
            header("$name: $value");
        echo $this->body;
    }
}
