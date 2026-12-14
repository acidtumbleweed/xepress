# The database schema

Everything that defines the database's structure lives in this folder as plain SQL, written once for **SQLite and
MySQL** (`{PK}` and `{ENGINE}` are filled in per database). The system is the
[phpxe-schema](https://github.com/acidtumbleweed/phpxe-schema) package, shared with other apps.

```
database/
  baseline.sql              the COMPLETE schema as of the current baseline
                            (first line: -- @baseline N)
  migrations/               patches made SINCE the current baseline
    0001_<what>.sql
    0001_<what>.mysql.sql   optional: used instead on MySQL when the SQL must differ
  archive/
    0/migrations/           the history before baseline 1 (from an empty database)
    1/baseline.sql          when baseline 2 is cut: baseline 1 as it was,
    1/migrations/           and the patches that went into baseline 2
```

## The idea: a baseline, and patches on top

- **The baseline is the database.** One script creates the whole schema as it stands, with nothing left over from
  history. A fresh install runs it (plus any pending patches).
- **Patches are changes made since.** While a feature is being built, each change to the structure is a new numbered
  file in `migrations/`. Existing databases get them as updates: xepress applies them on the first request after an
  update (SQLite is backed up to `storage/backups/` first), or run `php bin/xepress schema upgrade`, or press
  **Upgrade the database** in Admin → Tools.
- **When the patches are tested and settled, cut a new baseline** right before merging to `main`. One command folds
  them into the next baseline, archives the old one, and empties `migrations/`.

The archive is also how old installations catch up: a database on baseline 1 plus all of `archive/1/`'s patches *is*
baseline 2 (that's how baseline 2 was made). So a database on any older baseline gets the archived patches it's
missing, then counts as the next baseline, and so on.

Each database records its own state in `schema_history`: one row per step (`migration` 0 = a baseline), with a
checksum of each patch so an edited patch is noticed.

A database made by xepress 0.1 (its numbered `migrations` table, no `schema_history`) is adopted: versions 1 and 2 are
exactly `archive/0`'s patches 0001 and 0002, so they're recorded as applied, the old table is dropped, and the
database catches up from there.

## Day to day

```bash
php bin/xepress schema status           # where your database stands (changes nothing)
php bin/xepress schema new "add tags"   # creates migrations/000N_add_tags.sql to fill in
php bin/xepress schema check            # check the files (in memory; touches no database)
php bin/xepress schema upgrade          # apply pending patches to your database now
```

(`php bin/schema.php …` does the same, for anyone used to the other projects.)

On a server, run `status` and `upgrade` as the web server's user so the files they make stay writable by Apache:
`sudo -u www-data php bin/xepress schema upgrade`. Admin → Tools runs `status`, `check` and `upgrade` from the browser.

**Writing a patch**
- Say what it's for in a comment at the top. Explain new tables **inside** their `CREATE TABLE` (comments between
  statements don't survive a cut; comments inside do).
- Write portable SQL: `VARCHAR`, `INTEGER`, `BIGINT`, `TEXT`, `VARCHAR(19)` for UTC times (`Y-m-d H:i:s`), `{PK}` for an
  auto-increment id (`BIGINT` for columns pointing at one), `{ENGINE}` after each `CREATE TABLE (...)`.
  `ALTER TABLE x ADD COLUMN y ...` works on both. If MySQL needs something different, add `000N_name.mysql.sql`
  beside it.
- No triggers or stored procedures (the statement splitter doesn't handle `BEGIN … END`).
- **Never edit a patch once someone else may have applied it**: databases that ran it won't run it again. Write
  another patch. (`status` warns when a patch changed after your database applied it. On your own dev database,
  restore a backup from `storage/backups/` or start fresh.)
- MySQL commits every `CREATE`/`ALTER` immediately, so a patch that fails halfway can't be rolled back there. Keep
  patches small and run `check` first.
- Settings (site title, the active theme, a theme's settings and layout) are rows in `settings`, not schema: new ones
  need no patch.

## The branch workflow

1. Branch from `main`. Make each structural change a patch (`new`, fill it in, `check`). Several patches on one branch
   are fine; they apply in order.
2. Test, commit, push. Dev and staging databases pick the patches up automatically.
3. **Right before merging to `main`**: update the branch from `main`, renumber your patches to follow any `main` gained
   meanwhile (only patches nobody else has applied), then

   ```bash
   php bin/xepress schema cut
   php bin/xepress schema check
   git add database && git commit -m "Cut baseline N"
   ```

   and merge. Don't cut on a branch that isn't about to merge.
4. Servers on the old baseline catch up through `archive/` on their next request (or `schema upgrade`).

Two branches with patches at the same time: whoever merges second rebases onto `main` (which now has the new baseline
and an empty `migrations/`), renumbers their patches from 0001, runs `check` and cuts again before merging.

## Cutting a new baseline

```bash
php bin/xepress schema cut
```

It builds the database (current baseline, then every patch) in memory with SQLite, and writes out SQLite's own record
of every table and index as the new `baseline.sql`, with `{PK}`/`{ENGINE}` put back. So the new baseline makes
**exactly** the database the patches made; nothing is merged by hand. The old baseline and its patches move to
`archive/<n>/`, `migrations/` is emptied, and `check` runs to prove the new baseline matches. Then commit `database/`.

A column added by a patch appears at the end of its table as `, column TYPE`: that's how SQLite records it, and
leaving it is what keeps the baseline exact.

If any patch had a `.mysql.sql` variant, the baseline comes from the SQLite version: try a fresh MySQL install from it
before shipping.
