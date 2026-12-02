<?php

namespace Xepress\Database;

/**
 * Schema changes, applied in order and recorded in the migrations table. Add new ones at the end; never edit old ones.
 */
final class Migrations
{
    /** @return array<int, string[]> Version => SQL statements. */
    public static function All(): array
    {
        return [
            1 => [
                'CREATE TABLE users (
                    id INTEGER PRIMARY KEY,
                    name VARCHAR(100) NOT NULL,
                    email VARCHAR(190) NOT NULL UNIQUE,
                    password_hash VARCHAR(255) NOT NULL,
                    created_at VARCHAR(19) NOT NULL
                )',
                'CREATE TABLE articles (
                    id INTEGER PRIMARY KEY,
                    slug VARCHAR(190) NOT NULL UNIQUE,
                    title VARCHAR(255) NOT NULL,
                    excerpt TEXT NOT NULL,
                    body_markdown TEXT NOT NULL,
                    body_html TEXT NOT NULL,
                    words INTEGER NOT NULL DEFAULT 0,
                    status VARCHAR(10) NOT NULL DEFAULT \'draft\',
                    author_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
                    published_at VARCHAR(19) NULL,
                    created_at VARCHAR(19) NOT NULL,
                    updated_at VARCHAR(19) NOT NULL
                )',
                'CREATE INDEX articles_published ON articles (status, published_at)',
                'CREATE TABLE settings (
                    name VARCHAR(100) PRIMARY KEY,
                    value TEXT NOT NULL
                )',
            ],
            // Media library, and cover images for articles. Article bodies are rich HTML from here on.
            2 => [
                'CREATE TABLE media (
                    id INTEGER PRIMARY KEY,
                    path VARCHAR(255) NOT NULL UNIQUE,
                    original_name VARCHAR(255) NOT NULL,
                    mime VARCHAR(100) NOT NULL,
                    size INTEGER NOT NULL,
                    width INTEGER NULL,
                    height INTEGER NULL,
                    alt VARCHAR(255) NOT NULL DEFAULT \'\',
                    created_at VARCHAR(19) NOT NULL
                )',
                'ALTER TABLE articles ADD COLUMN cover_id INTEGER NULL REFERENCES media(id) ON DELETE SET NULL',
            ],
        ];
    }

    /** Applies any migrations newer than the database. Returns the versions applied. */
    public static function Run(Database $db): array
    {
        $db->Run('CREATE TABLE IF NOT EXISTS migrations (version INTEGER PRIMARY KEY, applied_at VARCHAR(19) NOT NULL)');
        $current = (int)$db->Value('SELECT MAX(version) FROM migrations');

        $applied = [];
        foreach (self::All() as $version => $statements)
        {
            if ($version <= $current)
                continue;
            $db->Transaction(function (Database $db) use ($version, $statements) {
                foreach ($statements as $sql)
                    $db->Run($sql);
                $db->Run('INSERT INTO migrations (version, applied_at) VALUES (?, ?)', [$version, Clock::Now()]);
            });
            $applied[] = $version;
        }
        return $applied;
    }
}
