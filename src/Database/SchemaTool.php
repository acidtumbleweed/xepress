<?php

namespace Xepress\Database;

use PDO;
use RuntimeException;

/**
 * Developer tools for the schema files: check, cut, new.
 *
 * Check and cut build throwaway SQLite databases in memory, so they need no server and never touch a real database.
 *
 * How `cut` makes the new baseline: it does NOT merge SQL text. It builds the database (current baseline, then every
 * pending patch) in memory and writes out SQLite's own record of it: the exact CREATE statement of every table and
 * index, kept up to date by every ALTER. Running those statements makes exactly the database the patches made, and
 * the check at the end proves it.
 */
final class SchemaTool
{
    /** @return array{ok: bool, lines: list<string>} */
    public static function Check(?string $dir = null): array
    {
        $lines = [];
        $ok = true;
        $pass = function (string $m) use (&$lines) { $lines[] = "✓ $m"; };
        $fail = function (string $m, array $details = []) use (&$lines, &$ok) {
            $ok = false;
            $lines[] = "✗ $m";
            foreach ($details as $d)
                $lines[] = "    $d";
        };

        try
        {
            $s = Schema::Read($dir);
        }
        catch (RuntimeException $e)
        {
            return ['ok' => false, 'lines' => ['✗ ' . $e->getMessage()]];
        }
        $pass(sprintf('files present and well named: baseline %d, %d pending patch(es), archive %s',
            $s['baseline'], count($s['migrations']), $s['archive'] ? implode(', ', array_keys($s['archive'])) : '(none)'));

        $fromBaseline = self::Build([['label' => "baseline {$s['baseline']}", 'sql' => $s['baselineSql']]]);
        if (isset($fromBaseline['error']))
        {
            $fail("baseline.sql doesn't run: {$fromBaseline['error']}");
            return ['ok' => false, 'lines' => $lines];
        }
        $pass('baseline.sql builds a database (' . count($fromBaseline['shape']) . ' tables)');

        if ($s['baseline'] > 0)
        {
            $level = $s['baseline'] - 1;
            $archived = $s['archive'][$level];
            $fromArchive = self::Build(self::StepsOf($archived['baselineSql'], $archived['migrations'], $level, 'archived '));
            $source = ($level === 0 ? 'an empty database' : "baseline $level") . ' + its ' . count($archived['migrations']) . ' archived patch(es)';
            if (isset($fromArchive['error']))
                $fail("archive/$level doesn't run: {$fromArchive['error']}");
            else
            {
                $diff = self::Compare($fromArchive['shape'], $fromBaseline['shape']);
                $diff ? $fail("baseline {$s['baseline']} is NOT the same as $source:", $diff) : $pass("baseline {$s['baseline']} matches $source exactly");
            }
        }

        if ($s['migrations'])
        {
            $withPatches = self::Build(self::StepsOf($s['baselineSql'], $s['migrations'], $s['baseline'], ''));
            isset($withPatches['error'])
                ? $fail("the pending patches don't apply: {$withPatches['error']}")
                : $pass(count($s['migrations']) . " pending patch(es) apply cleanly on top of baseline {$s['baseline']}");
            foreach ($s['migrations'] as $m)
            {
                if (isset($m['variants']['mysql']))
                    $lines[] = "! patch {$m['id']} has a MySQL variant: it can't be checked here. Test it on a MySQL copy.";
            }
        }
        $lines[] = $ok ? 'All good.' : 'Problems found: see above.';
        return ['ok' => $ok, 'lines' => $lines];
    }

    /**
     * Makes baseline N+1 from baseline N and its patches, archives those, and empties migrations/.
     *
     * @return list<string> What was done.
     */
    public static function Cut(?string $dir = null): array
    {
        $dir ??= Schema::Directory();
        $s = Schema::Read($dir);
        if (!$s['migrations'])
            throw new RuntimeException('There are no patches in database/migrations/ to cut into a new baseline.');
        $before = self::Check($dir);
        if (!$before['ok'])
            throw new RuntimeException("Fix the schema files first:\n  " . implode("\n  ", $before['lines']));

        $built = self::Build(self::StepsOf($s['baselineSql'], $s['migrations'], $s['baseline'], ''), true);
        if (isset($built['error']))
            throw new RuntimeException($built['error']);
        /** @var PDO $db */
        $db = $built['db'];
        $objects = $db->query("SELECT type, name, sql FROM sqlite_master
            WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' AND name <> 'schema_history'
            ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);

        $next = $s['baseline'] + 1;
        $names = implode(', ', array_map(fn($m) => sprintf('%04d %s', $m['id'], $m['name']), $s['migrations']));
        $from = $s['baseline'] === 0 ? 'an empty database' : "baseline {$s['baseline']}";
        $out = "-- @baseline $next\n"
            . "-- xepress: the COMPLETE schema as of baseline $next. A fresh install runs this file (then any\n"
            . "-- patches in migrations/), and nothing from the past.\n"
            . "--\n"
            . "-- Made by `php bin/xepress schema cut` on " . gmdate('Y-m-d') . " from $from + patches:\n"
            . "--   $names\n"
            . "-- Explanations go INSIDE each CREATE TABLE so they survive the next cut.\n";
        foreach ($objects as $o)
        {
            $sql = Schema::Unrender(rtrim($o['sql']));
            if ($o['type'] === 'table')
                $sql .= '{ENGINE}';
            $out .= "\n$sql;\n";
        }

        // Archive the old baseline and its patches, then write the new baseline.
        $archive = "$dir/archive/{$s['baseline']}";
        if (is_dir($archive) && glob("$archive/*"))
            throw new RuntimeException("$archive already exists and isn't empty.");
        @mkdir("$archive/migrations", 0775, true);
        if ($s['baseline'] > 0)
            copy("$dir/baseline.sql", "$archive/baseline.sql");
        foreach (glob("$dir/migrations/*.sql") ?: [] as $file)
            rename($file, "$archive/migrations/" . basename($file));
        file_put_contents("$dir/baseline.sql", $out);

        $done = [
            "Wrote baseline $next (" . count(array_filter($objects, fn($o) => $o['type'] === 'table')) . ' tables).',
            "Archived baseline {$s['baseline']} and its " . count($s['migrations']) . " patch(es) to database/archive/{$s['baseline']}/.",
            'database/migrations/ is now empty.',
        ];
        $after = self::Check($dir);
        foreach ($after['lines'] as $line)
            $done[] = $line;
        if (!$after['ok'])
            throw new RuntimeException("The new baseline failed its check (the files are left as they are for you to inspect):\n" . implode("\n", $done));
        if (array_filter($s['migrations'], fn($m) => isset($m['variants']['mysql'])))
            $done[] = '! Some patches had MySQL variants: the new baseline was made from the SQLite versions. Try it on MySQL before shipping.';
        $done[] = 'Commit database/ now.';
        return $done;
    }

    /** Creates the next empty patch file. Returns its path. */
    public static function NewPatch(string $what, ?string $dir = null): string
    {
        $dir ??= Schema::Directory();
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower($what)), '_');
        if ($slug === '')
            throw new RuntimeException('Give the patch a name, e.g. "add tags".');
        $s = Schema::Read($dir);
        $id = count($s['migrations']) + 1;
        @mkdir("$dir/migrations", 0775, true);
        $file = sprintf('%s/migrations/%04d_%s.sql', $dir, $id, $slug);
        file_put_contents($file, "-- Patch $id on baseline {$s['baseline']}: " . ucfirst(str_replace('_', ' ', $slug)) . "\n"
            . "-- What it's for: ...\n"
            . "-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders). If the two need\n"
            . '-- different SQL, add ' . basename($file, '.sql') . ".mysql.sql beside this file.\n"
            . "-- New tables: explain them INSIDE the CREATE TABLE. Never edit this once shared.\n\n");
        return $file;
    }

    // region Building in memory

    private static function StepsOf(?string $baselineSql, array $migrations, int $level, string $prefix): array
    {
        $steps = [];
        if ($baselineSql !== null)
            $steps[] = ['label' => "{$prefix}baseline $level", 'sql' => $baselineSql];
        foreach ($migrations as $m)
            $steps[] = ['label' => "{$prefix}patch {$m['id']} of baseline $level ({$m['name']})", 'sql' => Schema::SqlFor($m, 'sqlite')];
        return $steps;
    }

    /** Builds an in-memory SQLite database from steps. */
    private static function Build(array $steps, bool $keep = false): array
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ($steps as $step)
        {
            try
            {
                Schema::Exec($db, 'sqlite', $step['sql']);
            }
            catch (\PDOException $e)
            {
                return ['error' => "{$step['label']}: {$e->getMessage()}"];
            }
        }
        return ['shape' => self::Describe($db)] + ($keep ? ['db' => $db] : []);
    }

    /** Comparable structure per table: columns, and indexes (by columns and uniqueness; named only when made by hand). */
    private static function Describe(PDO $db): array
    {
        $shape = [];
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name <> 'schema_history' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table)
        {
            $columns = [];
            foreach ($db->query("PRAGMA table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC) as $c)
            {
                $columns[] = $c['name'] . ' ' . strtoupper((string)$c['type']) . ($c['notnull'] ? ' NOT NULL' : '')
                    . ($c['dflt_value'] !== null ? " DEFAULT {$c['dflt_value']}" : '') . ($c['pk'] ? " PRIMARY KEY({$c['pk']})" : '');
            }
            $indexes = [];
            foreach ($db->query("PRAGMA index_list(\"$table\")")->fetchAll(PDO::FETCH_ASSOC) as $i)
            {
                $on = implode(', ', array_column($db->query("PRAGMA index_info(\"{$i['name']}\")")->fetchAll(PDO::FETCH_ASSOC), 'name'));
                $indexes[] = ($i['unique'] ? 'UNIQUE ' : '') . "INDEX ($on)" . ($i['origin'] === 'c' ? " named {$i['name']}" : '');
            }
            sort($columns);
            sort($indexes);
            $shape[$table] = ['columns' => $columns, 'indexes' => $indexes];
        }
        return $shape;
    }

    private static function Compare(array $expected, array $actual): array
    {
        $lines = [];
        $tables = array_unique(array_merge(array_keys($expected), array_keys($actual)));
        sort($tables);
        foreach ($tables as $t)
        {
            if (!isset($actual[$t]))
            {
                $lines[] = "- table $t is missing from the baseline";
                continue;
            }
            if (!isset($expected[$t]))
            {
                $lines[] = "+ table $t is in the baseline but not made by the patches";
                continue;
            }
            foreach (['columns', 'indexes'] as $part)
            {
                foreach (array_diff($expected[$t][$part], $actual[$t][$part]) as $x)
                    $lines[] = "- $t: $x (missing from the baseline)";
                foreach (array_diff($actual[$t][$part], $expected[$t][$part]) as $x)
                    $lines[] = "+ $t: $x (in the baseline, not made by the patches)";
            }
        }
        return $lines;
    }

    // endregion
}
