<?php

namespace Xepress\Tests;

use PDO;
use Xepress\Database\Schema;
use Xepress\Database\SchemaTool;

/**
 * The baseline + patches system (database/README.md): fresh installs, adopting xepress 0.1 databases, catching up
 * through the archive, and the developer tools (check, cut, new) on a copy of database/.
 */
final class SchemaTest extends \PHPUnit\Framework\TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/xepress-schema-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function Memory(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** @return string[] */
    private static function Columns(PDO $pdo, string $table): array
    {
        return array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    public function testTheShippedFilesCheckOut(): void
    {
        $result = SchemaTool::Check();
        $this->assertTrue($result['ok'], implode("\n", $result['lines']));
    }

    public function testFreshDatabaseGetsTheBaselineAndPatches(): void
    {
        $pdo = self::Memory();
        $result = Schema::Upgrade($pdo, 'sqlite');
        $this->assertTrue($result['installed']);
        $tables = Schema::Tables($pdo, 'sqlite');
        foreach (['users', 'articles', 'settings', 'media', 'plugins', 'schema_history'] as $table)
            $this->assertContains($table, $tables);
        $this->assertContains('cover_id', self::Columns($pdo, 'articles'));
        $this->assertFalse(Schema::NeedsUpgrade($pdo, 'sqlite'));
        $this->assertSame([], Schema::Upgrade($pdo, 'sqlite')['steps'], 'a second upgrade does nothing');
    }

    /** A database made by xepress 0.1's numbered migrations: exactly what its Migrations class ran. */
    private function Legacy(array $versions): PDO
    {
        $pdo = self::Memory();
        $archive = Schema::Read()['archive'][0]['migrations'];
        $pdo->exec('CREATE TABLE migrations (version INTEGER PRIMARY KEY, applied_at VARCHAR(19) NOT NULL)');
        foreach ($versions as $version)
        {
            Schema::Exec($pdo, 'sqlite', $archive[$version - 1]['sql']);
            $pdo->exec("INSERT INTO migrations VALUES ($version, '2026-11-01 00:00:00')");
        }
        $pdo->exec("INSERT INTO articles (slug, title, excerpt, body_markdown, body_html, created_at, updated_at) VALUES ('kept', 'Kept', '', '', '<p>x</p>', '2026-11-01 00:00:00', '2026-11-01 00:00:00')");
        return $pdo;
    }

    public function testXepress01DatabaseIsAdoptedAndCaughtUp(): void
    {
        $pdo = $this->Legacy([1, 2]);
        $this->assertSame('legacy', Schema::State($pdo, 'sqlite')['state']);
        $backedUp = false;
        $steps = Schema::Upgrade($pdo, 'sqlite', function () use (&$backedUp) { $backedUp = true; return null; })['steps'];

        $this->assertTrue($backedUp, 'backed up before changing anything');
        $this->assertStringContainsString('Adopted', implode("\n", $steps));
        $this->assertNotContains('migrations', Schema::Tables($pdo, 'sqlite'), 'the old table is dropped');
        $this->assertContains('plugins', Schema::Tables($pdo, 'sqlite'), 'and the current patches applied');
        $this->assertSame('Kept', $pdo->query('SELECT title FROM articles')->fetchColumn(), 'no data is lost');
        $state = Schema::State($pdo, 'sqlite');
        $this->assertSame(Schema::Read()['baseline'], $state['baseline']);
    }

    public function testAnOlderDatabaseGetsTheArchivedPatchesItMissed(): void
    {
        $pdo = $this->Legacy([1]);   // 0.1 before the media library
        Schema::Upgrade($pdo, 'sqlite');
        $this->assertContains('media', Schema::Tables($pdo, 'sqlite'));
        $this->assertContains('cover_id', self::Columns($pdo, 'articles'));
        $names = $pdo->query('SELECT name FROM schema_history ORDER BY baseline, migration')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame('Initial (adopted)', $names[0]);
        $this->assertSame('Media library', $names[1], 'patch 2 really ran');
    }

    public function testAChangedPatchIsReported(): void
    {
        exec('cp -r ' . escapeshellarg(Schema::Directory()) . ' ' . escapeshellarg("$this->dir/database"));
        $dir = "$this->dir/database";
        $file = SchemaTool::NewPatch('add notes', $dir);
        file_put_contents($file, "ALTER TABLE articles ADD COLUMN notes TEXT NULL;\n", FILE_APPEND);
        $pdo = self::Memory();
        Schema::Upgrade($pdo, 'sqlite', null, null, $dir);
        $this->assertSame([], Schema::Status($pdo, 'sqlite', $dir)['warnings']);

        file_put_contents($file, "-- edited after it was applied\n", FILE_APPEND);
        $warnings = Schema::Status($pdo, 'sqlite', $dir)['warnings'];
        $this->assertStringContainsString('has changed since this database applied it', implode("\n", $warnings));
    }

    public function testUnknownDatabasesAreRefused(): void
    {
        $pdo = self::Memory();
        $pdo->exec('CREATE TABLE something_else (id INTEGER)');
        $this->expectException(\RuntimeException::class);
        Schema::Upgrade($pdo, 'sqlite');
    }

    public function testNewPatchAndCutOnACopy(): void
    {
        exec('cp -r ' . escapeshellarg(Schema::Directory()) . ' ' . escapeshellarg("$this->dir/database"));
        $dir = "$this->dir/database";
        $before = Schema::Read($dir);

        $file = SchemaTool::NewPatch('add tags', $dir);
        $this->assertSame(sprintf('%04d_add_tags.sql', count($before['migrations']) + 1), basename($file));
        file_put_contents($file, "CREATE TABLE tags (\n    -- A label for articles.\n    id {PK},\n    name VARCHAR(60) NOT NULL UNIQUE\n){ENGINE};\nALTER TABLE articles ADD COLUMN tag_id BIGINT NULL;\n", FILE_APPEND);
        $this->assertTrue(SchemaTool::Check($dir)['ok']);

        // A database on the old baseline with some patches...
        $pdo = self::Memory();
        Schema::Upgrade($pdo, 'sqlite', null, null, Schema::Directory());

        $done = SchemaTool::Cut($dir);
        $this->assertStringContainsString('All good.', implode("\n", $done));
        $after = Schema::Read($dir);
        $this->assertSame($before['baseline'] + 1, $after['baseline']);
        $this->assertSame([], $after['migrations']);
        $this->assertFileExists("$dir/archive/{$before['baseline']}/migrations/" . basename($file));
        $this->assertStringContainsString('-- A label for articles.', (string)file_get_contents("$dir/baseline.sql"), 'comments inside CREATE TABLE survive');
        $this->assertStringContainsString('{PK}', (string)file_get_contents("$dir/baseline.sql"));

        // ...catches up through the archive, and a fresh one starts from the new baseline: both end the same.
        Schema::Upgrade($pdo, 'sqlite', null, null, $dir);
        $fresh = self::Memory();
        Schema::Upgrade($fresh, 'sqlite', null, null, $dir);
        $this->assertSame(Schema::State($fresh, 'sqlite')['baseline'], Schema::State($pdo, 'sqlite')['baseline']);
        foreach (['articles', 'tags'] as $table)
            $this->assertEqualsCanonicalizing(self::Columns($fresh, $table), self::Columns($pdo, $table), $table);
    }

    public function testStatementSplitterIgnoresSemicolonsInQuotesAndComments(): void
    {
        $sql = "-- a comment; with a semicolon\nINSERT INTO t VALUES ('a;b');\n/* block; comment */ INSERT INTO t VALUES (\"c;\"\"d\");\n\n";
        $this->assertCount(2, Schema::Statements($sql));
    }
}
