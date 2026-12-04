<?php

namespace Xepress\Plugins\Ads;

use Xepress\Plugin\Store;

/**
 * The ads and their counts, in the plugin's own database: ads (one row each) and ad_days (views and clicks per ad
 * per day, UTC). Nothing about who looked or clicked is kept.
 */
final class AdStore
{
    public const KINDS = ['image' => 'A picture with a link', 'text' => 'A few words with a link', 'code' => 'An ad network\'s code'];

    public function __construct(private readonly Store $db)
    {
        $db->Migrate([
            1 => 'CREATE TABLE ads (id INTEGER PRIMARY KEY, name TEXT NOT NULL, kind TEXT NOT NULL, slot TEXT NOT NULL,
                    image_id INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL DEFAULT \'\', body TEXT NOT NULL DEFAULT \'\',
                    url TEXT NOT NULL DEFAULT \'\', code TEXT NOT NULL DEFAULT \'\', weight INTEGER NOT NULL DEFAULT 1,
                    active INTEGER NOT NULL DEFAULT 1, starts TEXT NOT NULL DEFAULT \'\', ends TEXT NOT NULL DEFAULT \'\',
                    created_at TEXT NOT NULL);
                CREATE INDEX ads_slot ON ads (slot, active);
                CREATE TABLE ad_days (ad_id INTEGER NOT NULL, day TEXT NOT NULL, views INTEGER NOT NULL DEFAULT 0,
                    clicks INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (ad_id, day))',
        ]);
    }

    public function All(): array
    {
        return $this->db->All('SELECT * FROM ads ORDER BY slot, name, id');
    }

    public function Find(int $id): ?array
    {
        return $this->db->One('SELECT * FROM ads WHERE id = ?', [$id]);
    }

    /** The spots ads are placed in (for the editor's list). */
    public function Slots(): array
    {
        return array_column($this->db->All('SELECT DISTINCT slot FROM ads ORDER BY slot'), 'slot');
    }

    /** One ad for a spot, today: among those switched on and within their dates, picked at random by weight. */
    public function Pick(string $slot, string $today): ?array
    {
        $ads = $this->db->All("SELECT * FROM ads WHERE slot = ? AND active = 1 AND (starts = '' OR starts <= ?) AND (ends = '' OR ends >= ?)", [$slot, $today, $today]);
        if ($ads === [])
            return null;
        $total = array_sum(array_map(fn($a) => max(1, (int)$a['weight']), $ads));
        $roll = random_int(1, $total);
        foreach ($ads as $ad)
            if (($roll -= max(1, (int)$ad['weight'])) <= 0)
                return $ad;
        return $ads[0];
    }

    public function Save(?int $id, array $ad): int
    {
        $fields = ['name', 'kind', 'slot', 'image_id', 'title', 'body', 'url', 'code', 'weight', 'active', 'starts', 'ends'];
        $values = array_map(fn($f) => $ad[$f], $fields);
        if ($id !== null)
        {
            $this->db->Run('UPDATE ads SET ' . implode(', ', array_map(fn($f) => "$f = ?", $fields)) . ' WHERE id = ?', [...$values, $id]);
            return $id;
        }
        return $this->db->Insert('INSERT INTO ads (' . implode(', ', $fields) . ', created_at) VALUES (' . implode(', ', array_fill(0, count($fields) + 1, '?')) . ')',
            [...$values, gmdate('Y-m-d H:i:s')]);
    }

    public function SetActive(int $id, bool $on): void
    {
        $this->db->Run('UPDATE ads SET active = ? WHERE id = ?', [$on ? 1 : 0, $id]);
    }

    public function Delete(int $id): void
    {
        $this->db->Transaction(function (Store $db) use ($id) {
            $db->Run('DELETE FROM ad_days WHERE ad_id = ?', [$id]);
            $db->Run('DELETE FROM ads WHERE id = ?', [$id]);
        });
    }

    /** One more view or click ($what) of an ad today. */
    public function Count(int $id, string $what): void
    {
        $column = $what === 'clicks' ? 'clicks' : 'views';
        $this->db->Run("INSERT INTO ad_days (ad_id, day, $column) VALUES (?, ?, 1) ON CONFLICT (ad_id, day) DO UPDATE SET $column = $column + 1",
            [$id, gmdate('Y-m-d')]);
    }

    /** Views and clicks per ad since a day ('' = ever): id => [views, clicks]. */
    public function Totals(string $since = ''): array
    {
        $out = [];
        foreach ($this->db->All('SELECT ad_id, SUM(views) AS v, SUM(clicks) AS c FROM ad_days WHERE day >= ? GROUP BY ad_id', [$since]) as $r)
            $out[(int)$r['ad_id']] = ['views' => (int)$r['v'], 'clicks' => (int)$r['c']];
        return $out;
    }
}
