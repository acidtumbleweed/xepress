Most of running a site happens in the admin, but a few jobs belong to the machinery underneath: building templates, checking that the server is set up right, upgrading the database. xepress has one set of these **commands**, available two ways: as `php bin/xepress` on the command line, and as buttons in **Admin → Tools**. This article goes through every command, explains when you'd use each, and covers the rest of the Tools page: the permissions check and the admin log.

## One set of commands, two doors

Commands are fixed pieces of PHP, defined once in xepress's code and shared by the terminal and the browser. The browser never runs a shell. When you press a button in Tools, xepress calls the same function the command line would, and shows its output on the page. So there's nothing to type wrong and nothing for an attacker to inject.

A few commands are **command line only**, and Tools lists them as such. They either change files that belong in version control (making a schema patch) or work with files on disk (importing a pack by path). Tools has its own screen for importing and exporting.

## The commands

### build

```bash
php bin/xepress build
```

Compiles every admin screen and every theme with [phpxe: the compiler underneath](article:phpxe-the-template-compiler), and publishes the CSS and assets they use. It lists each theme and plugin it built, and any that failed, with the error. `composer install` runs it for you. Run it yourself after editing templates on disk, after updating xepress, or whenever something looks unstyled.

A theme that fails to build keeps its last good build, so a build never takes the site down.

### check

```bash
php bin/xepress check
```

The "is everything in place?" command. It reports:

- whether the site is **built** and **installed** (and which database file it uses);
- whether `storage/`, `public/uploads/`, `build/` and the themes folder are **writable**;
- whether PHP has **zip** support (for theme and plugin `.zip` files and content exports);
- the **largest upload** PHP accepts;
- whether the **database is up to date**.

On the command line, it also notes which user it ran as. The web server usually runs as `www-data`, which may see different permissions, so Tools runs the same check *as the web server*, which is the answer that matters.

### themes

```bash
php bin/xepress themes
```

Lists every theme with its name and version, where it comes from (ships with xepress, or installed in `storage/themes`) and whether it's built, or why its build failed.

### schema status, check and upgrade

```bash
php bin/xepress schema status     # where the database stands; changes nothing
php bin/xepress schema check      # check the schema files themselves, in memory
php bin/xepress schema upgrade    # apply pending changes now (backs up first)
```

xepress's database structure is a **baseline** plus **patches**, explained in [The database: baselines and patches](article:the-database-schema). After an update, xepress applies new patches on its own at the first request, after backing the database up to `storage/backups/`. `schema upgrade` does the same on demand, and Tools asks before running it. `status` tells you the schema files' baseline, the database's baseline and patches, and what an upgrade would do.

### schema new and schema cut (command line only)

```bash
php bin/xepress schema new "add tags"
php bin/xepress schema cut
```

For developers changing xepress itself. `new` creates the next numbered patch file to fill in. `cut` folds the settled patches into a new baseline, right before a release. Both change files that belong in git, which is why they're not in the browser.

### content import and export

```bash
php bin/xepress content import my-site.zip --dry-run
php bin/xepress content export
```

See [Importing and exporting content](article:importing-and-exporting-content) for every option. In the admin, **Import & export** on the Tools page does the same in two steps.

## Running commands on a server

On a server, the web server's user owns the files xepress writes. Run commands that write (build, upgrade, import) **as that user**, so the files they create stay writable by the web server:

```bash
sudo -u www-data php bin/xepress build
sudo -u www-data php bin/xepress schema upgrade
```

Read-only commands (`check`, `themes`, `schema status`) can run as you. Or press the buttons in Tools, which always run as the web server.

## Can the web server write where it needs to?

The Tools page opens with this check: each folder xepress writes to, and whether the web server can write there. If something is red, [Installing xepress on a server](article:installing-xepress-on-a-server) has the commands to fix it.

## Changing theme code: on or off

Tools also says whether theme code can be changed from the admin on this server (the `theme_code` switch in `storage/config.php`). It's there so you can confirm a hardened server really is hardened. See [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe).

## The log

At the bottom of Tools is the **admin log**: a record of the changes that matter most, newest first.

- **Theme code**: each file saved, added or deleted, with a fingerprint of its new contents; themes copied, submitted, activated or deleted; and attempts that were refused.
- **Plugins**: installed (with the `.zip`'s fingerprint), switched on or off, settings changed, deleted.
- **Password confirmations**, including **failed** ones.
- **Content imports**, with what was imported.

Each entry says when it happened and **from which address**. Use it to answer "who changed this, and when?", and as an early warning: a failed confirmation you didn't make means someone else is using your admin. Change your password, and check what else the log shows from that address.

Next: [Updates, backups and moving a site](article:updates-backups-and-moving).
