<?php

namespace Xepress\Database;

use PDO;
use RuntimeException;

/**
 * The database schema: a baseline, patches on top of it, and an archive. The same system Mirage Board and Yellow Brick
 * use; database/README.md explains it.
 *
 *   database/baseline.sql        The COMPLETE schema as of baseline N (first line: "-- @baseline N").
 *                                A fresh install runs this, then the pending patches.
 *   database/migrations/         Patches ON TOP of the current baseline, numbered from 0001 again after every cut.
 *     0001_<name>.sql              Optional per-database variants beside it: 0001_<name>.mysql.sql / .sqlite.sql.
 *   database/archive/<n>/        What baseline n+1 was made from: baseline n as it was (none for 0) and its patches.
 *
 * Each database records itself in schema_history, one row per step: (baseline, migration, name, checksum,
 * applied_at); migration 0 = a baseline.
 *
 * Upgrading:
 *   empty    -> the baseline, then the pending patches
 *   legacy   -> made by xepress 0.1's numbered migrations (a `migrations` table, no schema_history): its versions are
 *               recorded as baseline 0's patches, then it catches up like any older database
 *   older baseline n -> any of archive/n's patches it's missing, then it IS baseline n+1; repeat
 *   current  -> the patches it hasn't had
 *
 * SQL is written once for both databases with placeholders:
 *   {PK}     an auto-increment primary key column
 *   {ENGINE} table options (MySQL: InnoDB, utf8mb4; SQLite: nothing)
 */
final class Schema
{
    public const HISTORY_SQL = 'CREATE TABLE schema_history (
        baseline   INTEGER      NOT NULL,
        migration  INTEGER      NOT NULL,
        name       VARCHAR(200) NOT NULL,
        checksum   VARCHAR(64)  NULL,
        applied_at VARCHAR(19)  NOT NULL,
        PRIMARY KEY (baseline, migration)
    ){ENGINE}';

    private const PLACEHOLDERS = [
        'sqlite' => ['{PK}' => 'INTEGER PRIMARY KEY AUTOINCREMENT', '{ENGINE}' => ''],
        'mysql' => ['{PK}' => 'BIGINT AUTO_INCREMENT PRIMARY KEY', '{ENGINE}' => ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
    ];

    public static function Directory(): string
    {
        return dirname(__DIR__, 2) . '/database';
    }

    // region Reading the files

    /**
     * @return array{baseline: int, baselineSql: string, migrations: list<array>, archive: array<int, array{baselineSql: ?string, migrations: list<array>}>}
     * Each migration: id, slug, name, file, sql (portable or null), variants ['mysql' => ..., 'sqlite' => ...], checksum.
     */
    public static function Read(?string $dir = null): array
    {
        $dir ??= self::Directory();
        $baselineSql = self::ReadFile("$dir/baseline.sql");
        $baseline = self::BaselineNumber($baselineSql, "$dir/baseline.sql");

        $archive = [];
        foreach (\Xepress\Support\Files::Glob("$dir/archive/*", GLOB_ONLYDIR) ?: [] as $path)
        {
            $level = basename($path);
            if (!ctype_digit($level))
                continue;
            $archive[(int)$level] = [
                'baselineSql' => (int)$level === 0 ? null : self::ReadFile("$path/baseline.sql"),
                'migrations' => self::ReadMigrations("$path/migrations"),
            ];
        }
        for ($level = 0; $level < $baseline; $level++)
        {
            if (!isset($archive[$level]))
                throw new RuntimeException("database/archive/$level/ is missing: older databases couldn't be brought up to baseline $baseline.");
        }
        ksort($archive);
        return ['baseline' => $baseline, 'baselineSql' => $baselineSql, 'migrations' => self::ReadMigrations("$dir/migrations"), 'archive' => $archive];
    }

    private static function ReadFile(string $file): string
    {
        if (!is_readable($file))
            throw new RuntimeException("$file is missing.");
        return (string)file_get_contents($file);
    }

    public static function BaselineNumber(string $sql, string $file = 'baseline.sql'): int
    {
        if (!preg_match('/^--\s*@baseline\s+(\d+)\s*$/m', $sql, $m))
            throw new RuntimeException("$file must start with a line \"-- @baseline N\".");
        return (int)$m[1];
    }

    /** Patches in a folder, in order: 0001_add_x.sql (+ optional 0001_add_x.mysql.sql / .sqlite.sql). */
    public static function ReadMigrations(string $dir): array
    {
        $found = [];
        foreach (\Xepress\Support\Files::Glob("$dir/*.sql") ?: [] as $path)
        {
            $file = basename($path);
            if (!preg_match('/^(\d{4})_([a-z0-9_]+?)(?:\.(mysql|sqlite))?\.sql$/', $file, $m))
                throw new RuntimeException("$path: patch files are named like 0001_add_something.sql (or 0001_add_something.mysql.sql).");
            $id = (int)$m[1];
            $slug = $m[2];
            if (isset($found[$id]) && $found[$id]['slug'] !== $slug)
                throw new RuntimeException("$dir: two different patches are numbered {$m[1]}.");
            $found[$id] ??= ['id' => $id, 'slug' => $slug, 'name' => ucfirst(str_replace('_', ' ', $slug)), 'file' => null, 'sql' => null, 'variants' => []];
            $sql = (string)file_get_contents($path);
            if (!empty($m[3]))
                $found[$id]['variants'][$m[3]] = $sql;
            else
            {
                $found[$id]['sql'] = $sql;
                $found[$id]['file'] = $file;
            }
        }
        ksort($found);
        $expected = 1;
        foreach ($found as $id => &$migration)
        {
            if ($id !== $expected++)
                throw new RuntimeException("$dir: patches must be numbered 0001, 0002 ... with no gaps (found " . sprintf('%04d', $id) . ').');
            if ($migration['sql'] === null && count($migration['variants']) < 2)
                throw new RuntimeException("$dir: patch " . sprintf('%04d', $id) . ' needs a plain .sql file, or both a .mysql.sql and a .sqlite.sql.');
            $migration['file'] ??= sprintf('%04d_%s.sql', $id, $migration['slug']);
            $migration['checksum'] = hash('sha256', ($migration['sql'] ?? '') . "\0" . ($migration['variants']['mysql'] ?? '') . "\0" . ($migration['variants']['sqlite'] ?? ''));
        }
        unset($migration);
        return array_values($found);
    }

    /** The SQL a patch runs on a given database. */
    public static function SqlFor(array $migration, string $driver): string
    {
        return $migration['variants'][$driver] ?? $migration['sql'];
    }

    // endregion

    // region SQL helpers

    public static function Render(string $sql, string $driver): string
    {
        return strtr($sql, self::PLACEHOLDERS[$driver] ?? self::PLACEHOLDERS['sqlite']);
    }

    /** Placeholders back in: used by `cut` on the SQL SQLite stored. */
    public static function Unrender(string $sql): string
    {
        return str_ireplace('INTEGER PRIMARY KEY AUTOINCREMENT', '{PK}', $sql);
    }

    /**
     * Splits a script into statements on ';', ignoring ones inside quotes and comments.
     * (Triggers with BEGIN ... END bodies aren't supported: keep them out of patches.)
     *
     * @return string[]
     */
    public static function Statements(string $sql): array
    {
        $out = [];
        $buffer = '';
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++)
        {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($c === '-' && $next === '-')
            {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $length : $end;
                $buffer .= substr($sql, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($c === '/' && $next === '*')
            {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $buffer .= substr($sql, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`')
            {
                $j = $i + 1;
                while ($j < $length)
                {
                    if ($sql[$j] === $c)
                    {
                        if (($sql[$j + 1] ?? '') === $c)   // a doubled quote
                        {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $buffer .= substr($sql, $i, $j - $i + 1);
                $i = $j;
                continue;
            }
            if ($c === ';')
            {
                $out[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $c;
        }
        $out[] = $buffer;

        // Leave out statements that are only whitespace and comments.
        return array_values(array_filter(array_map('trim', $out), static function (string $statement): bool {
            return trim((string)preg_replace(['#/\*.*?\*/#s', '/--[^\n]*/'], '', $statement)) !== '';
        }));
    }

    public static function Exec(PDO $pdo, string $driver, string $sql): void
    {
        foreach (self::Statements(self::Render($sql, $driver)) as $statement)
            $pdo->exec($statement);
    }

    // endregion

    // region Where a database stands

    /** @return string[] */
    public static function Tables(PDO $pdo, string $driver): array
    {
        $sql = $driver === 'mysql'
            ? 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            : "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'";
        return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @return array{state: string, baseline?: int, applied?: array<int, string|null>, versions?: int[]}
     *   empty | legacy (xepress 0.1 migrations; versions = what it had) | tracked (applied = this baseline's patches:
     *   id => checksum) | unknown
     */
    public static function State(PDO $pdo, string $driver): array
    {
        $tables = self::Tables($pdo, $driver);
        if (in_array('schema_history', $tables, true))
        {
            $rows = $pdo->query('SELECT baseline, migration, checksum FROM schema_history')->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows)
                return ['state' => 'unknown'];
            $baseline = max(array_map(fn($r) => (int)$r['baseline'], $rows));
            $applied = [];
            foreach ($rows as $r)
            {
                if ((int)$r['baseline'] === $baseline && (int)$r['migration'] > 0)
                    $applied[(int)$r['migration']] = $r['checksum'];
            }
            ksort($applied);
            return ['state' => 'tracked', 'baseline' => $baseline, 'applied' => $applied];
        }
        if (in_array('migrations', $tables, true) && in_array('articles', $tables, true))
        {
            $versions = array_map('intval', $pdo->query('SELECT version FROM migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
            return ['state' => 'legacy', 'versions' => $versions];
        }
        return ['state' => $tables ? 'unknown' : 'empty'];
    }

    /** What the files say, where the database stands, what an upgrade would do, and any warnings. */
    public static function Status(PDO $pdo, string $driver, ?string $dir = null): array
    {
        $files = self::Read($dir);
        $state = self::State($pdo, $driver);
        $todo = [];
        $warnings = [];
        if ($state['state'] === 'empty')
        {
            $todo[] = "Create the database from baseline {$files['baseline']}";
            foreach ($files['migrations'] as $m)
                $todo[] = "Apply patch {$m['id']} ({$m['name']})";
        }
        elseif ($state['state'] === 'legacy')
        {
            $todo[] = 'Record the tables made by xepress 0.1 (versions ' . implode(', ', $state['versions']) . ') as baseline 0';
            $todo[] = "Catch up to baseline {$files['baseline']} through database/archive/";
            foreach ($files['migrations'] as $m)
                $todo[] = "Apply patch {$m['id']} ({$m['name']})";
        }
        elseif ($state['state'] === 'tracked')
        {
            if ($state['baseline'] > $files['baseline'])
                $warnings[] = "The database is on baseline {$state['baseline']}, newer than these files (baseline {$files['baseline']}). Update the code.";
            else
            {
                for ($level = $state['baseline']; $level < $files['baseline']; $level++)
                {
                    foreach ($files['archive'][$level]['migrations'] as $m)
                    {
                        if ($level !== $state['baseline'] || !array_key_exists($m['id'], $state['applied']))
                            $todo[] = "Apply archived patch {$m['id']} of baseline $level ({$m['name']})";
                    }
                    $todo[] = 'Reach baseline ' . ($level + 1);
                }
                $current = $state['baseline'] === $files['baseline'];
                foreach ($files['migrations'] as $m)
                {
                    if (!$current || !array_key_exists($m['id'], $state['applied']))
                        $todo[] = "Apply patch {$m['id']} ({$m['name']})";
                    elseif ($state['applied'][$m['id']] !== null && $state['applied'][$m['id']] !== $m['checksum'])
                        $warnings[] = "Patch {$m['id']} ({$m['name']}) has changed since this database applied it. Changes to an applied patch are NOT re-run: write a new patch instead (or rebuild your dev database).";
                }
                if ($current)
                {
                    $unknown = array_diff(array_keys($state['applied']), array_column($files['migrations'], 'id'));
                    if ($unknown)
                        $warnings[] = 'The database has patch(es) ' . implode(', ', $unknown) . " of baseline {$files['baseline']} that these files don't. Update the code.";
                }
            }
        }
        else
            $warnings[] = "The database has tables but no schema_history: it doesn't look like an xepress database.";

        $history = in_array('schema_history', self::Tables($pdo, $driver), true)
            ? $pdo->query('SELECT baseline, migration, name, applied_at FROM schema_history ORDER BY baseline, migration')->fetchAll(PDO::FETCH_ASSOC)
            : [];
        return [
            'files' => ['baseline' => $files['baseline'], 'pending' => array_map(fn($m) => ['id' => $m['id'], 'name' => $m['name'], 'file' => $m['file']], $files['migrations'])],
            'database' => $state,
            'todo' => $todo,
            'warnings' => $warnings,
            'history' => $history,
        ];
    }

    // endregion

    // region Bringing a database up to date

    /**
     * Safe to call any time: does nothing if there's nothing to do.
     *
     * @param callable|null $backup fn(): ?string, called once before changing an existing database
     * @param callable|null $log fn(string)
     * @return array{baseline: int, installed: bool, steps: list<string>, backup: ?string}
     */
    public static function Upgrade(PDO $pdo, string $driver, ?callable $backup = null, ?callable $log = null, ?string $dir = null): array
    {
        $files = self::Read($dir);
        $log ??= static fn(string $m) => null;
        $steps = [];
        $say = function (string $m) use (&$steps, $log) {
            $steps[] = $m;
            $log($m);
        };
        $record = function (int $baseline, int $migration, string $name, ?string $checksum) use ($pdo) {
            $pdo->prepare('INSERT INTO schema_history (baseline, migration, name, checksum, applied_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$baseline, $migration, $name, $checksum, gmdate('Y-m-d H:i:s')]);
        };

        $state = self::State($pdo, $driver);

        if ($state['state'] === 'empty')
        {
            self::Step($pdo, $driver, function () use ($pdo, $driver, $files, $record) {
                self::Exec($pdo, $driver, self::HISTORY_SQL);
                self::Exec($pdo, $driver, $files['baselineSql']);
                $record($files['baseline'], 0, "Baseline {$files['baseline']} (installed)", null);
            });
            $say("Created the database from baseline {$files['baseline']}.");
            foreach ($files['migrations'] as $m)
            {
                self::Apply($pdo, $driver, $m, $files['baseline'], $record);
                $say("Applied patch {$m['id']} ({$m['name']}).");
            }
            return ['baseline' => $files['baseline'], 'installed' => true, 'steps' => $steps, 'backup' => null];
        }

        if ($state['state'] === 'unknown')
            throw new RuntimeException("This database has tables but no schema_history table: it doesn't look like an xepress database.");

        if ($state['state'] === 'tracked')
        {
            if ($state['baseline'] > $files['baseline'])
                throw new RuntimeException("This database is on baseline {$state['baseline']}, newer than this copy of xepress (baseline {$files['baseline']}). Update the code.");
            if ($state['baseline'] === $files['baseline'])
            {
                $unknown = array_diff(array_keys($state['applied']), array_column($files['migrations'], 'id'));
                if ($unknown)
                    throw new RuntimeException('This database has patch(es) ' . implode(', ', $unknown) . " of baseline {$files['baseline']} that this copy of xepress doesn't. Update the code.");
                $pending = array_filter($files['migrations'], fn($m) => !array_key_exists($m['id'], $state['applied']));
                if (!$pending)
                    return ['baseline' => $files['baseline'], 'installed' => false, 'steps' => [], 'backup' => null];
            }
        }

        // Something will change: back up first.
        $backupFile = $backup ? $backup() : null;
        if ($backupFile)
            $say("Backed up the database to $backupFile.");

        if ($state['state'] === 'legacy')
        {
            // Versions 1, 2 ... of xepress 0.1's migrations are exactly archive/0's patches 0001, 0002 ...
            $archived = $files['archive'][0]['migrations'] ?? [];
            self::Step($pdo, $driver, function () use ($pdo, $driver, $state, $archived, $record) {
                self::Exec($pdo, $driver, self::HISTORY_SQL);
                foreach ($state['versions'] as $version)
                {
                    $m = $archived[$version - 1] ?? null;
                    $record(0, $version, ($m['name'] ?? "Version $version") . ' (adopted)', null);
                }
                $pdo->exec('DROP TABLE migrations');
            });
            $say('Adopted the tables made by xepress 0.1 (versions ' . implode(', ', $state['versions']) . ') as baseline 0.');
            $state = self::State($pdo, $driver);
        }

        while ($state['baseline'] < $files['baseline'])
        {
            $level = $state['baseline'];
            foreach ($files['archive'][$level]['migrations'] as $m)
            {
                if (array_key_exists($m['id'], $state['applied']))
                    continue;
                self::Apply($pdo, $driver, $m, $level, $record);
                $say("Applied archived patch {$m['id']} of baseline $level ({$m['name']}).");
            }
            $record($level + 1, 0, 'Baseline ' . ($level + 1) . " (reached from baseline $level)", null);
            $say('Now on baseline ' . ($level + 1) . '.');
            $state = self::State($pdo, $driver);
        }

        foreach ($files['migrations'] as $m)
        {
            if (array_key_exists($m['id'], $state['applied']))
                continue;
            self::Apply($pdo, $driver, $m, $files['baseline'], $record);
            $say("Applied patch {$m['id']} ({$m['name']}).");
        }
        return ['baseline' => $files['baseline'], 'installed' => false, 'steps' => $steps, 'backup' => $backupFile];
    }

    /** True when Upgrade() would change something: cheap enough to ask on every request. */
    public static function NeedsUpgrade(PDO $pdo, string $driver, ?string $dir = null): bool
    {
        $files = self::Read($dir);
        $state = self::State($pdo, $driver);
        if ($state['state'] !== 'tracked')
            return true;
        if ($state['baseline'] !== $files['baseline'])
            return true;
        return (bool)array_diff(array_column($files['migrations'], 'id'), array_keys($state['applied']));
    }

    private static function Apply(PDO $pdo, string $driver, array $m, int $baseline, callable $record): void
    {
        self::Step($pdo, $driver, function () use ($pdo, $driver, $m, $baseline, $record) {
            self::Exec($pdo, $driver, self::SqlFor($m, $driver));
            $record($baseline, $m['id'], $m['name'], $m['checksum']);
        });
    }

    /**
     * One step, all or nothing where the database allows it. SQLite: a transaction. MySQL commits every CREATE/ALTER
     * on its own, so a failing patch can be left half-applied there: check patches first and back up.
     */
    private static function Step(PDO $pdo, string $driver, callable $work): void
    {
        if ($driver !== 'sqlite')
        {
            $work();
            return;
        }
        $pdo->beginTransaction();
        try
        {
            $work();
            $pdo->commit();
        }
        catch (\Throwable $e)
        {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Copies an SQLite database file (consistent, even while in use) into $dir. Returns the backup's path. */
    public static function BackupSqlite(PDO $pdo, string $dbFile, string $dir): ?string
    {
        if ($dbFile === ':memory:' || !is_file($dbFile))
            return null;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true))
            throw new RuntimeException("Can't create $dir for the backup.");
        $name = basename($dbFile, '.sqlite');
        $target = "$dir/$name-" . gmdate('Ymd-His') . '.sqlite';
        for ($n = 2; is_file($target); $n++)
            $target = "$dir/$name-" . gmdate('Ymd-His') . "-$n.sqlite";
        $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
        return $target;
    }

    // endregion
}
