<?php

namespace Xepress\Plugin;

use Xepress\Database\Database;

/**
 * A plugin's own database: one SQLite file per plugin (storage/plugin-data/<slug>.sqlite), whatever database the site
 * uses. A plugin keeps its tables here (a forum's boards, topics and posts...) and refers to people by their user id
 * (Api::User()['id'], Api::Users()): it never sees the site's tables. Api::On('user.deleted', ...) tells it when to
 * clean up after someone.
 *
 * Tables are made with Migrate(): numbered steps, each run once, in order.
 */
final class Store
{
    private ?Database $db = null;

    public function __construct(private readonly string $file, private readonly string $slug) {}

    /** Where a plugin's database lives. */
    public static function FileFor(string $storage, string $slug): string
    {
        return "$storage/plugin-data/$slug.sqlite";
    }

    /** Removes a plugin's database (when the plugin is deleted). */
    public static function Remove(string $storage, string $slug): void
    {
        foreach (['', '-wal', '-shm'] as $suffix)
            @unlink(self::FileFor($storage, $slug) . $suffix);
    }

    /**
     * Brings the tables up to date: $steps is version => SQL (one or more statements separated by ";" at line ends)
     * or a callable(Store). Each version runs once, in order, inside a transaction. Returns how many ran.
     *
     * @param array<int, string|callable> $steps
     */
    public function Migrate(array $steps): int
    {
        $db = $this->Db();
        $db->Run('CREATE TABLE IF NOT EXISTS _migrations (version INTEGER PRIMARY KEY, applied_at TEXT NOT NULL)');
        $done = array_map('intval', array_column($db->All('SELECT version FROM _migrations'), 'version'));
        ksort($steps);
        $ran = 0;
        foreach ($steps as $version => $step)
        {
            if (!is_int($version) || $version < 1)
                throw new PluginException("{$this->slug}: migration versions are whole numbers from 1.");
            if (in_array($version, $done, true))
                continue;
            $db->Transaction(function () use ($version, $step) {
                if (is_callable($step))
                    $step($this);
                else
                    foreach (preg_split('/;\s*$/m', (string)$step, -1, PREG_SPLIT_NO_EMPTY) as $sql)
                        if (trim($sql) !== '')
                            $this->Run($sql);
                $this->db->Run('INSERT INTO _migrations (version, applied_at) VALUES (?, ?)', [$version, gmdate('Y-m-d H:i:s')]);
            });
            $ran++;
        }
        return $ran;
    }

    /** @return array<int, array<string, mixed>> */
    public function All(string $sql, array $params = []): array
    {
        return $this->Db()->All(self::Check($sql), $params);
    }

    /** @return array<string, mixed>|null */
    public function One(string $sql, array $params = []): ?array
    {
        return $this->Db()->One(self::Check($sql), $params);
    }

    public function Value(string $sql, array $params = []): mixed
    {
        return $this->Db()->Value(self::Check($sql), $params);
    }

    /** Runs a statement; returns the number of rows it changed. */
    public function Run(string $sql, array $params = []): int
    {
        return $this->Db()->Run(self::Check($sql), $params);
    }

    /** Runs an INSERT; returns the new row's id. */
    public function Insert(string $sql, array $params = []): int
    {
        return $this->Db()->Insert(self::Check($sql), $params);
    }

    /** Runs $work(Store) in a transaction: all of it happens, or none of it. */
    public function Transaction(callable $work): mixed
    {
        return $this->Db()->Transaction(fn() => $work($this));
    }

    private function Db(): Database
    {
        if ($this->db === null)
        {
            if (!is_dir(dirname($this->file)))
                @mkdir(dirname($this->file), 0775, true);
            $this->db = Database::Sqlite($this->file);
        }
        return $this->db;
    }

    /** A plugin's database stays its own: no attaching other database files, no changing where it lives. */
    private static function Check(string $sql): string
    {
        if (preg_match('/^\s*(ATTACH|DETACH|VACUUM\s+INTO)\b|\bATTACH\s+(DATABASE\s+)?[\'"]/i', $sql)
            || preg_match('/^\s*PRAGMA\s+(?!(foreign_keys|table_info|index_list|index_info|user_version)\b)/i', $sql))
            throw new PluginException('A plugin\'s database can\'t attach other databases or change its settings.');
        return $sql;
    }
}
