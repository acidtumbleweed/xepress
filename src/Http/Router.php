<?php

namespace Xepress\Http;

/**
 * Maps "METHOD /path/{param}" to handlers. Parameters match one path segment; {param*} matches the rest of the path.
 */
final class Router
{
    /** @var array<int, array{method: string, regex: string, handler: callable}> */
    private array $routes = [];

    public function Get(string $pattern, callable $handler): self
    {
        return $this->Add('GET', $pattern, $handler);
    }

    public function Post(string $pattern, callable $handler): self
    {
        return $this->Add('POST', $pattern, $handler);
    }

    public function Add(string $method, string $pattern, callable $handler): self
    {
        $regex = preg_quote($pattern, '#');
        $regex = preg_replace('#\\\\\{(\w+)\\\\\*\\\\\}#', '(?P<$1>.+)', $regex);   // {path*}: the rest of the path
        $regex = '#^' . preg_replace('#\\\\\{(\w+)\\\\\}#', '(?P<$1>[^/]+)', $regex) . '$#';
        $this->routes[] = ['method' => $method, 'regex' => $regex, 'handler' => $handler];
        return $this;
    }

    /**
     * @return array{0: callable, 1: array<string, string>}|null The handler and its parameters, or null.
     */
    public function Match(string $method, string $route): ?array
    {
        foreach ($this->routes as $entry)
        {
            if ($entry['method'] !== $method || !preg_match($entry['regex'], $route, $matches))
                continue;
            return [$entry['handler'], array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY)];
        }
        return null;
    }

    /** True if the route exists for some other method (for 405 responses). */
    public function Exists(string $route): bool
    {
        foreach ($this->routes as $entry)
            if (preg_match($entry['regex'], $route))
                return true;
        return false;
    }
}
