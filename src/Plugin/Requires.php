<?php

namespace Xepress\Plugin;

use Xepress\Config;

/**
 * What a plugin needs to run: plugin.json "requires" = {"xepress": ">=0.3.0", "php": ">=8.2"}. A range is one or more
 * constraints that must all hold (space or comma between them), and "||" between alternatives:
 *
 *   >=0.3.0        this or newer          ^0.3   0.3.x only (^1.2 = 1.2 or newer, below 2.0)
 *   >0.2.0         newer than 0.2.0       <1.0   older than 1.0
 *   =0.3.1         exactly                0.3    the same as >=0.3
 *
 * Versions are compared number by number (0.3 = 0.3.0); a suffix like -beta comes before the version itself.
 */
final class Requires
{
    /** What plugin.json may ask for, and where the running version comes from. */
    public const KEYS = ['xepress' => 'xepress', 'php' => 'PHP'];

    private const CONSTRAINT = '/^(>=|<=|>|<|=|\^)?v?(\d+(?:\.\d+){0,2})(-[0-9A-Za-z.]+)?$/';

    /**
     * plugin.json's "requires", checked: [key => range]. Unknown keys and ranges that can't be read are refused, so a
     * typo never quietly lets a plugin in.
     * @throws PluginException
     */
    public static function Parse(mixed $data, string $slug): array
    {
        if ($data === null)
            return [];
        if (!is_array($data) || array_is_list($data) && $data !== [])
            throw new PluginException("$slug/plugin.json: \"requires\" lists what it needs, like {\"xepress\": \">=0.3.0\", \"php\": \">=8.2\"}.");
        $requires = [];
        foreach ($data as $key => $range)
        {
            if (!isset(self::KEYS[$key]))
                throw new PluginException("$slug/plugin.json: \"requires\" knows " . implode(' and ', array_keys(self::KEYS)) . ", not \"$key\".");
            if (!is_string($range) || !self::Valid($range))
                throw new PluginException("$slug/plugin.json: \"requires\" $key must be a version range like \">=0.3.0\" or \"^1.2\".");
            $requires[$key] = trim($range);
        }
        return $requires;
    }

    public static function Valid(string $range): bool
    {
        if (trim($range) === '' || strlen($range) > 100)
            return false;
        foreach (self::Alternatives($range) as $constraints)
            foreach ($constraints as $constraint)
                if (!preg_match(self::CONSTRAINT, $constraint))
                    return false;
        return true;
    }

    public static function Satisfies(string $version, string $range): bool
    {
        if (!self::Valid($range))
            return false;
        foreach (self::Alternatives($range) as $constraints)
        {
            $all = true;
            foreach ($constraints as $constraint)
                $all = $all && self::Holds($version, $constraint);
            if ($all)
                return true;
        }
        return false;
    }

    /** The running versions: ['xepress' => Config::VERSION, 'php' => '8.3.6']. */
    public static function Running(): array
    {
        return ['xepress' => Config::VERSION, 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION];
    }

    /**
     * Why these requirements aren't met here: a list of sentences, empty = fine.
     * @param array<string, string>|null $running For tests and the marketplace; default = this server.
     */
    public static function Problems(array $requires, ?array $running = null): array
    {
        $running ??= self::Running();
        $problems = [];
        foreach ($requires as $key => $range)
            if (isset($running[$key]) && !self::Satisfies($running[$key], $range))
                $problems[] = 'It needs ' . self::KEYS[$key] . " $range; this site has {$running[$key]}.";
        return $problems;
    }

    /** For people: "xepress >=0.3.0 · PHP >=8.2". */
    public static function Describe(array $requires): string
    {
        return implode(' · ', array_map(fn($key, $range) => (self::KEYS[$key] ?? $key) . " $range", array_keys($requires), $requires));
    }

    /** Which of two versions is newer (<0, 0, >0), number by number. */
    public static function Compare(string $a, string $b): int
    {
        return version_compare(self::Normal($a), self::Normal($b));
    }

    /** @return list<list<string>> */
    private static function Alternatives(string $range): array
    {
        $alternatives = [];
        foreach (explode('||', $range) as $part)
        {
            // ">= 0.3" is read as ">=0.3".
            $part = preg_replace('/(>=|<=|>|<|=|\^)\s+/', '$1', trim($part));
            $alternatives[] = preg_split('/[\s,]+/', $part, -1, PREG_SPLIT_NO_EMPTY) ?: [''];
        }
        return $alternatives;
    }

    private static function Holds(string $version, string $constraint): bool
    {
        preg_match(self::CONSTRAINT, $constraint, $m);
        $target = $m[2] . ($m[3] ?? '');
        $cmp = self::Compare($version, $target);
        return match ($m[1]) {
            '>' => $cmp > 0,
            '<' => $cmp < 0,
            '<=' => $cmp <= 0,
            '=' => $cmp === 0,
            '^' => $cmp >= 0 && self::Compare($version, self::Caret($m[2])) < 0,
            default => $cmp >= 0,   // >= and a bare version
        };
    }

    /** The first version ^x.y.z no longer allows: the next major one, or for 0.x the next minor (0.3 → 0.4). */
    private static function Caret(string $version): string
    {
        $parts = array_map('intval', explode('.', $version)) + [0, 0, 0];
        if ($parts[0] > 0)
            return ($parts[0] + 1) . '.0.0';
        if ($parts[1] > 0)
            return "0." . ($parts[1] + 1) . '.0';
        return "0.0." . ($parts[2] + 1);
    }

    /** 0.3 → 0.3.0, 1 → 1.0.0, keeping a suffix: 0.3-beta → 0.3.0-beta. */
    private static function Normal(string $version): string
    {
        $version = ltrim(trim($version), 'v');
        if (!preg_match('/^(\d+(?:\.\d+)*)(.*)$/', $version, $m))
            return $version;
        $parts = explode('.', $m[1]);
        while (count($parts) < 3)
            $parts[] = '0';
        return implode('.', $parts) . $m[2];
    }
}
