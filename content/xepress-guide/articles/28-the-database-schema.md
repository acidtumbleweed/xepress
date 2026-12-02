A content system's database changes as the software grows: a new feature needs a new table, an old one gains a column. The hard part isn't making the change. It's making it **safely on every existing site**, years of versions apart, without anyone having to think about it. xepress handles this with a system of **baselines** and **patches**. This last chapter explains how it works, what's in the database, and how to change it if you work on xepress.

## What's in the database

| Table | What it holds |
|---|---|
| `users` | the owner: name, email, password hash |
| `articles` | each article: slug, title, summary, cleaned HTML body, word count, status, publish date, author, cover, category |
| `categories` | each category: slug, name, description, parent, sort order, position |
| `pages` | each page: slug, title, kind (page or feed), body, description, status, options (a feed's category and page size) |
| `media` | each file in the library: its path on disk, name, type, size, dimensions, description, folder, and `deleted_at` while it's in the recycle bin |
| `media_folders` | the library's virtual folders, each with its parent (and `deleted_at` while in the recycle bin) |
| `settings` | named values: the site's title and tagline, the active theme, each theme's settings, layout and Additional CSS, the menu, the front page, plugins' settings and storage |
| `plugins` | the directory of themes the site knows: where each came from, its status, and the fingerprint of the `.zip` it came in |
| `admin_log` | the record of code changes, password confirmations and imports |
| `schema_history` | the database's own record of which baseline and patches it has |

Two things stand out. **Settings are rows, not structure**: a new theme setting or a new site setting needs no database change at all. And **times are text**: `VARCHAR(19)` in UTC, as `2026-12-01 09:30:00`, the same on every database, sortable as text and readable by people.

## Portable SQL

The database is SQLite today, and the SQL is written so it also runs on **MySQL**, which is on the roadmap. Two placeholders cover the differences: `{PK}` becomes the right auto-increment primary key on each, and `{ENGINE}` becomes the storage engine clause on MySQL and nothing on SQLite. Columns that point at an id are `BIGINT`. Where MySQL really needs different SQL, a patch can have a `.mysql.sql` twin.

## A baseline, and patches on top

```
database/
  baseline.sql        the complete schema, as of baseline N
  migrations/         patches made since baseline N
    0001_article_categories.sql
  archive/            the history: older baselines and their patches
```

- **The baseline is the database.** One script creates the whole schema as it stands, with nothing left over from history. A fresh install runs the baseline, then any pending patches.
- **Patches are the changes made since.** Each structural change while a feature is being built is a new numbered file in `migrations/`, such as `0001_article_categories.sql`, which added categories.
- **When the patches have settled**, right before a release, they're **cut** into the next baseline: one command folds them in, archives the old baseline with its patches, and empties `migrations/`.

The archive is how old sites catch up. A database on baseline 2, plus everything in `archive/2/`'s patches, *is* baseline 3, which is exactly how baseline 3 was made. So a database several versions behind gets the archived patches it's missing, one baseline at a time, until it's current.

### Each database knows where it stands

`schema_history` has a row for each step a database has taken (its baseline, then each patch), with a **checksum** of each patch. If a patch file changes after a database has applied it, `schema status` says so. That's the sign of a broken rule (patches are never edited once shared), and it's caught instead of silently ignored.

## Upgrades apply themselves

After you update xepress, the first request notices that the database is behind, and:

1. **backs the database up** to `storage/backups/`, using SQLite's own consistent copy;
2. applies the missing archived patches and pending patches, in order, recording each in `schema_history`;
3. carries on serving the request.

When the database is current, the check costs almost nothing. You can also upgrade on purpose, and see each step, with **Upgrade the database** in Admin → Tools or `php bin/xepress schema upgrade`.

## Changing the schema

If you work on xepress itself, the routine is short:

```bash
php bin/xepress schema new "add tags"   # creates migrations/000N_add_tags.sql
# … write the SQL …
php bin/xepress schema check            # checks every file, in memory
php bin/xepress schema upgrade          # applies it to your database
```

The rules that keep it safe:

- **Never edit `baseline.sql`, the archive, or a patch someone else may have applied.** Databases that ran a patch won't run it again. Write another patch instead.
- **Explain new tables inside their `CREATE TABLE`.** Comments between statements don't survive a cut, but comments inside do. That's why every table in the baseline describes itself.
- **Keep patches small** and run `check` first. MySQL commits structural changes immediately, so a patch that fails halfway can't be rolled back there.
- **No triggers or stored procedures.**
- **Don't cut until asked.** Cutting happens right before merging to the main branch, after the patches have been tested together.

`schema new` and `schema cut` change files that belong in git, so they're command-line only. They never appear in the admin.

## Why this design

Most projects either keep every migration forever (fresh installs replay years of history, and old mistakes live on) or squash them by hand (and old sites can't catch up). Baselines and patches give fresh installs a clean schema, give old sites a guaranteed path forward, and give developers a simple routine. Together with backups before every upgrade and checksums on every patch, they let a site update itself without anyone having to think about it.

## The end of the guide

That's xepress, from installing to the internals. To see it all working, open the admin and start writing. To go back to the beginning, start with [What xepress is, and why it's built this way](article:what-is-xepress), or browse the whole guide at [the guide's page](category:xepress).
