<?php

namespace Xepress\Database;

use Acidtumbleweed\PhpxeSchema\Backup;
use Acidtumbleweed\PhpxeSchema\Files;
use Acidtumbleweed\PhpxeSchema\Legacy;
use Acidtumbleweed\PhpxeSchema\Schema as Folder;
use Acidtumbleweed\PhpxeSchema\Sql;
use PDO;

/**
 * xepress's database schema: database/ (baseline.sql, migrations/, archive/), run by acidtumbleweed/phpxe-schema.
 * database/README.md explains the system; the package's README has the rest. This class keeps xepress's static calls
 * and adds what is xepress's own: the folder, the name in messages, and the adoption of databases made by xepress
 * 0.1's numbered migrations (a `migrations` table beside `articles`: version n = archive/0's patch n).
 */
final class Schema
{
    public const HISTORY_SQL = Folder::HISTORY_SQL;

    public static function Directory(): string
    {
        return dirname(__DIR__, 2) . '/database';
    }

    /** The package's schema object for a folder (default: xepress's own). */
    public static function For(?string $dir = null): Folder
    {
        return new Folder($dir ?? self::Directory(), 'xepress', 'php bin/xepress schema',
            Legacy::VersionTable('migrations', 'version', ['articles'], 'the tables made by xepress 0.1'));
    }

    public static function Read(?string $dir = null): array
    {
        return self::For($dir)->Read();
    }

    public static function ReadMigrations(string $dir): array
    {
        return Files::ReadMigrations($dir);
    }

    public static function SqlFor(array $migration, string $driver): string
    {
        return Files::SqlFor($migration, $driver);
    }

    public static function Render(string $sql, string $driver): string
    {
        return Sql::Render($sql, $driver);
    }

    /** @return string[] */
    public static function Statements(string $sql): array
    {
        return Sql::Statements($sql);
    }

    public static function Exec(PDO $pdo, string $driver, string $sql): void
    {
        Sql::Exec($pdo, $driver, $sql);
    }

    /** @return string[] */
    public static function Tables(PDO $pdo, string $driver): array
    {
        return Sql::Tables($pdo, $driver);
    }

    public static function State(PDO $pdo, string $driver): array
    {
        return self::For()->State($pdo, $driver);
    }

    public static function Status(PDO $pdo, string $driver, ?string $dir = null): array
    {
        return self::For($dir)->Status($pdo, $driver);
    }

    /**
     * Safe to call any time: does nothing if there's nothing to do.
     *
     * @param callable|null $backup fn(): ?string, called once before changing an existing database
     * @param callable|null $log fn(string)
     */
    public static function Upgrade(PDO $pdo, string $driver, ?callable $backup = null, ?callable $log = null, ?string $dir = null): array
    {
        return self::For($dir)->Upgrade($pdo, $backup, $log, $driver);
    }

    /** True when Upgrade() would change something: cheap enough to ask on every request. */
    public static function NeedsUpgrade(PDO $pdo, string $driver, ?string $dir = null): bool
    {
        return self::For($dir)->NeedsUpgrade($pdo, $driver);
    }

    /** Copies an SQLite database file (consistent, even while in use) into $dir. Returns the backup's path. */
    public static function BackupSqlite(PDO $pdo, string $dbFile, string $dir): ?string
    {
        return Backup::Sqlite($pdo, $dbFile, $dir);
    }
}
