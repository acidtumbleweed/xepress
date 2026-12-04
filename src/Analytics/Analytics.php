<?php

namespace Xepress\Analytics;

use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Http\Request;
use Xepress\Repository\PageRepository;

/**
 * Counts visits to the site without cookies and without keeping IP addresses: views per day and per address (home,
 * articles, pages, categories, author pages), split into visitors and signed-in people; different visitors per day;
 * the sites people came from (host names only) and the links to other sites they clicked.
 *
 * Telling visitors apart: a hash of a salt that changes every day (storage/analytics-salt.json, overwritten when the
 * day changes, so yesterday's can't be worked back), the site, the address and the browser. Only today's hashes are
 * kept, to count each visitor once; they're deleted when the day changes. Browsers asking not to be tracked (Do Not
 * Track, Global Privacy Control), robots and prefetches aren't counted at all. Setting `analytics` = off stops it.
 */
final class Analytics
{
    public const SETTING = 'analytics';
    public const KINDS = ['home' => 'Home page', 'article' => 'Article', 'page' => 'Page', 'category' => 'Category', 'author' => 'Author page'];

    /** Browsers that say they're robots, previews or tools, not people. */
    private const ROBOTS = '/bot|crawl|spider|slurp|preview|fetch|scrape|monitor|check|curl|wget|python|java\/|go-http|php\/|headless|lighthouse|facebookexternalhit|embedly|whatsapp|telegram|discord|skype|okhttp|axios|node-fetch|httpclient/i';

    public function __construct(private readonly Database $db, private readonly string $storage) {}

    /**
     * Counts one view of a site page that was answered (200, HTML) to a GET. $user = the signed-in person or null.
     * Returns whether it was counted.
     */
    public function Record(Request $request, ?array $user): bool
    {
        $what = $this->What($request->route);
        if ($what === null || !self::Countable($request))
            return false;
        [$kind, $targetId] = $what;
        $day = substr(Clock::Now(), 0, 10);
        $member = $user !== null;
        $column = $member ? 'member_views' : 'public_views';
        try
        {
            $this->Bump('analytics_days', ['day' => $day], $column);
            $this->Bump('analytics_views', ['day' => $day, 'path' => mb_substr($request->route, 0, 255)], $column, ['kind' => $kind, 'target_id' => $targetId]);
            if ($this->NewVisitor($request, $day))
                $this->db->Run('UPDATE analytics_days SET visitors = visitors + 1 WHERE day = ?', [$day]);
            if (($host = self::Referrer($request)) !== null)
                $this->Bump('analytics_referrers', ['day' => $day, 'host' => $host], 'views');
        }
        catch (\Throwable $e)
        {
            // Counting must never break a page.
            error_log('xepress: analytics: ' . $e->getMessage());
            return false;
        }
        return true;
    }

    /** Counts a click on a link to another site (the beacon from public/assets/analytics.js). */
    public function Click(Request $request, string $url): bool
    {
        $url = trim($url);
        if (strlen($url) > 500 || !preg_match('#^https?://#i', $url) || !self::Countable($request))
            return false;
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === self::OwnHost($request))
            return false;
        // Only from this site's own pages (the beacon carries the page as its Referer or Origin).
        $from = strtolower((string)parse_url($request->Header('referer') ?: $request->Header('origin'), PHP_URL_HOST));
        if ($from === '' || $from !== self::OwnHost($request))
            return false;
        $url = (string)preg_replace('/#.*$/', '', $url);
        $day = substr(Clock::Now(), 0, 10);
        try
        {
            $this->Bump('analytics_clicks', ['day' => $day, 'url_hash' => sha1($url)], 'clicks', ['url' => $url, 'host' => mb_substr($host, 0, 255)]);
        }
        catch (\Throwable $e)
        {
            error_log('xepress: analytics: ' . $e->getMessage());
            return false;
        }
        return true;
    }

    // region Reading

    /** The first day of a period of $days days ending today. */
    public static function Since(int $days): string
    {
        return gmdate('Y-m-d', strtotime(substr(Clock::Now(), 0, 10) . ' UTC') - (max(1, $days) - 1) * 86400);
    }

    /** Totals since $since: views by visitors and by signed-in people, visitors (each day's added up). */
    public function Totals(string $since): array
    {
        $row = $this->db->One('SELECT COALESCE(SUM(public_views), 0) AS p, COALESCE(SUM(member_views), 0) AS m, COALESCE(SUM(visitors), 0) AS v FROM analytics_days WHERE day >= ?', [$since]);
        return ['public' => (int)$row['p'], 'members' => (int)$row['m'], 'views' => (int)$row['p'] + (int)$row['m'], 'visitors' => (int)$row['v']];
    }

    /** Every day since $since (days without visits too), oldest first. */
    public function Days(string $since): array
    {
        $rows = [];
        foreach ($this->db->All('SELECT day, public_views, member_views, visitors FROM analytics_days WHERE day >= ?', [$since]) as $r)
            $rows[$r['day']] = $r;
        $out = [];
        $today = substr(Clock::Now(), 0, 10);
        for ($t = strtotime("$since UTC"); ($day = gmdate('Y-m-d', $t)) <= $today; $t += 86400)
            $out[] = ['day' => $day, 'public' => (int)($rows[$day]['public_views'] ?? 0), 'members' => (int)($rows[$day]['member_views'] ?? 0),
                'visitors' => (int)($rows[$day]['visitors'] ?? 0)];
        return $out;
    }

    /**
     * The most viewed things of one kind (or every kind: null) since $since, with their views split.
     *
     * @return array<int, array{kind: string, target_id: ?int, path: string, public: int, members: int, views: int}>
     */
    public function Top(string $since, ?string $kind = null, int $limit = 10): array
    {
        $where = 'day >= ?' . ($kind === null ? '' : ' AND kind = ?');
        $params = $kind === null ? [$since] : [$since, $kind];
        // Grouped by the thing (an article keeps its views when its address changes), else by the address.
        $rows = $this->db->All("SELECT kind, target_id, MAX(path) AS path, SUM(public_views) AS p, SUM(member_views) AS m
            FROM analytics_views WHERE $where GROUP BY kind, target_id, CASE WHEN target_id IS NULL THEN path ELSE '' END
            ORDER BY SUM(public_views) + SUM(member_views) DESC LIMIT " . max(1, $limit), $params);
        return array_map(fn(array $r) => ['kind' => $r['kind'], 'target_id' => $r['target_id'] === null ? null : (int)$r['target_id'], 'path' => (string)$r['path'],
            'public' => (int)$r['p'], 'members' => (int)$r['m'], 'views' => (int)$r['p'] + (int)$r['m']], $rows);
    }

    /** Views of one thing since $since (an article's, a page's). */
    public function ViewsOf(string $kind, int $id, string $since): int
    {
        return (int)$this->db->Value('SELECT COALESCE(SUM(public_views + member_views), 0) FROM analytics_views WHERE kind = ? AND target_id = ? AND day >= ?', [$kind, $id, $since]);
    }

    /** Views per thing of one kind since $since: id => views (for lists in the admin). */
    public function ViewsByTarget(string $kind, string $since): array
    {
        $out = [];
        foreach ($this->db->All('SELECT target_id, SUM(public_views + member_views) AS n FROM analytics_views WHERE kind = ? AND day >= ? AND target_id IS NOT NULL GROUP BY target_id', [$kind, $since]) as $r)
            $out[(int)$r['target_id']] = (int)$r['n'];
        return $out;
    }

    public function Referrers(string $since, int $limit = 10): array
    {
        return array_map(fn(array $r) => ['host' => $r['host'], 'views' => (int)$r['n']],
            $this->db->All('SELECT host, SUM(views) AS n FROM analytics_referrers WHERE day >= ? GROUP BY host ORDER BY SUM(views) DESC LIMIT ' . max(1, $limit), [$since]));
    }

    public function Clicks(string $since, int $limit = 10): array
    {
        return array_map(fn(array $r) => ['url' => $r['url'], 'host' => $r['host'], 'clicks' => (int)$r['n']],
            $this->db->All('SELECT url_hash, MAX(url) AS url, MAX(host) AS host, SUM(clicks) AS n FROM analytics_clicks WHERE day >= ? GROUP BY url_hash ORDER BY SUM(clicks) DESC LIMIT ' . max(1, $limit), [$since]));
    }

    /** Forgets every count (Admin → Analytics → Start again). */
    public function Clear(): void
    {
        foreach (['analytics_days', 'analytics_views', 'analytics_visitors', 'analytics_referrers', 'analytics_clicks'] as $table)
            $this->db->Run("DELETE FROM $table");
    }

    // endregion

    // region Helpers

    /** What a site address shows: [kind, id], null = not counted. */
    private function What(string $route): ?array
    {
        if ($route === '/')
            return ['home', null];
        if (preg_match('#^/(article|category|author)/([^/]+)$#', $route, $m))
        {
            $sql = match ($m[1]) {
                'article' => 'SELECT id FROM articles WHERE slug = ?',
                'category' => 'SELECT id FROM categories WHERE slug = ?',
                'author' => 'SELECT id FROM users WHERE slug = ?',
            };
            $id = $this->db->Value($sql, [$m[2]]);
            return $id === null ? null : [$m[1], (int)$id];
        }
        if (preg_match('#^/([^/]+)$#', $route, $m) && !in_array($m[1], PageRepository::RESERVED, true))
        {
            $id = $this->db->Value('SELECT id FROM pages WHERE slug = ?', [$m[1]]);
            return $id === null ? null : ['page', (int)$id];
        }
        return null;
    }

    /** People, not robots, previews, or browsers that asked not to be tracked. */
    private static function Countable(Request $request): bool
    {
        return !self::Robot($request) && $request->Header('dnt') !== '1' && $request->Header('sec-gpc') !== '1';
    }

    /** A robot, a link preview or a page loaded ahead of time: not a person looking. */
    public static function Robot(Request $request): bool
    {
        $agent = $request->Header('user-agent');
        if ($agent === '' || preg_match(self::ROBOTS, $agent))
            return true;
        foreach (['sec-purpose', 'purpose', 'x-purpose', 'x-moz'] as $h)
            if (stripos($request->Header($h), 'prefetch') !== false || stripos($request->Header($h), 'preview') !== false)
                return true;
        return false;
    }

    private static function OwnHost(Request $request): string
    {
        return strtolower((string)preg_replace('/:\d+$/', '', $request->host));
    }

    /** The other site a visitor came from (host only, "www." dropped), null = none or this site. */
    private static function Referrer(Request $request): ?string
    {
        $host = strtolower((string)parse_url($request->Header('referer'), PHP_URL_HOST));
        $host = (string)preg_replace('/^www\./', '', $host);
        if ($host === '' || $host === preg_replace('/^www\./', '', self::OwnHost($request)) || !preg_match('/^[a-z0-9.-]{1,255}$/', $host))
            return null;
        return $host;
    }

    /** Whether this browser is new today (and remembers it until the day ends). */
    private function NewVisitor(Request $request, string $day): bool
    {
        $hash = substr(hash('sha256', $this->Salt($day) . '|' . self::OwnHost($request) . '|' . $request->ip . '|' . $request->Header('user-agent')), 0, 16);
        if ($this->db->Value('SELECT 1 FROM analytics_visitors WHERE day = ? AND hash = ?', [$day, $hash]) !== null)
            return false;
        try
        {
            $this->db->Run('INSERT INTO analytics_visitors (day, hash) VALUES (?, ?)', [$day, $hash]);
        }
        catch (\PDOException)
        {
            return false;   // the same browser, in another request at the same moment
        }
        return true;
    }

    /** Today's salt: a new random one when the day changes (the old one is overwritten, and yesterday's hashes go). */
    private function Salt(string $day): string
    {
        $file = "$this->storage/analytics-salt.json";
        $saved = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        if (is_array($saved) && ($saved['day'] ?? '') === $day && is_string($saved['salt'] ?? null))
            return $saved['salt'];
        $salt = bin2hex(random_bytes(32));
        $temp = "$file." . bin2hex(random_bytes(4));
        if (@file_put_contents($temp, json_encode(['day' => $day, 'salt' => $salt])) !== false)
            @rename($temp, $file);
        $this->db->Run('DELETE FROM analytics_visitors WHERE day <> ?', [$day]);
        return $salt;
    }

    /** Adds one to $column of the row matching $key (made with $extra the first time). */
    private function Bump(string $table, array $key, string $column, array $extra = []): void
    {
        $where = implode(' AND ', array_map(fn($k) => "$k = ?", array_keys($key)));
        if ($this->db->Run("UPDATE $table SET $column = $column + 1 WHERE $where", array_values($key)) > 0)
            return;
        $row = $key + $extra + [$column => 1];
        try
        {
            $this->db->Run("INSERT INTO $table (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
        }
        catch (\PDOException)
        {
            // Someone else made the row a moment ago.
            $this->db->Run("UPDATE $table SET $column = $column + 1 WHERE $where", array_values($key));
        }
    }

    // endregion
}
