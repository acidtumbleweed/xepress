-- Patch 1 on baseline 1: Plugin directory
-- What it's for: the plugin directory, starting with themes submitted as .zip files.
-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders). If the two need
-- different SQL, add 0001_plugin_directory.mysql.sql beside this file.
-- New tables: explain them INSIDE the CREATE TABLE. Never edit this once shared.

CREATE TABLE plugins (
    -- The plugin directory (Admin -> Plugins): every package the site knows about. Themes for now (kind = theme);
    -- other kinds of plugins later. The files live in themes/<slug> (bundled) or storage/themes/<slug>.
    -- source: bundled (ships with xepress) | upload (submitted as a .zip) | copy (made in the admin from another theme)
    -- status: installed | removed (its files are gone; the row stays as a record)
    -- checksum/size: of the .zip it came from (uploads only). notes: what the submitter said about it.
    id {PK},
    kind VARCHAR(20) NOT NULL DEFAULT 'theme',
    slug VARCHAR(40) NOT NULL,
    name VARCHAR(60) NOT NULL,
    version VARCHAR(20) NOT NULL DEFAULT '',
    author VARCHAR(80) NOT NULL DEFAULT '',
    homepage VARCHAR(200) NOT NULL DEFAULT '',
    description TEXT NOT NULL,
    source VARCHAR(20) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'installed',
    checksum VARCHAR(64) NOT NULL DEFAULT '',
    size INTEGER NOT NULL DEFAULT 0,
    notes TEXT NOT NULL,
    submitted_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE UNIQUE INDEX plugins_kind_slug ON plugins (kind, slug);
