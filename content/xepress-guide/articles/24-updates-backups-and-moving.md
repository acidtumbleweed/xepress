A site that runs for years needs three habits: keeping the software current, keeping copies of what matters, and knowing how to pick it all up and put it down somewhere else. xepress keeps all three simple, because a site is one folder and one database file. This article covers each, step by step.

## What makes up a site

| Where | What | Back it up? |
|---|---|---|
| `storage/` | the database, `config.php`, installed themes and plugins, the list of plugins switched on, backups | **yes** |
| `public/uploads/` | every file in the media library | **yes** |
| the rest | xepress's code, from git and Composer | no: it can be downloaded again |
| `build/`, `public/plugins/` | compiled pages and published assets | no: `build` remakes them |

Two folders hold everything that's yours. Everything else can be recreated.

## Updating xepress

```bash
cd /var/www/html/xepress
git pull
composer install --no-dev --optimize-autoloader
```

`composer install` updates the libraries (phpxe among them) and **rebuilds** the admin and every theme. On the next request, xepress notices any **new database patches**, backs the database up to `storage/backups/`, and applies them. To do that step yourself, and see what it did:

```bash
sudo -u www-data php bin/xepress schema upgrade
```

Or press **Upgrade the database** in Admin → Tools.

On a server, run the commands as you (you own the code). xepress makes its files group-writable, so you and the web server can each rebuild what the other built. On a site installed before that (or after a folder was created by hand), the build may say it **can't write** to `build/`: give the group its access back once, then run `composer install` again:

```bash
sudo chgrp -R www-data build storage public/uploads public/plugins
sudo chmod -R g+rwX build storage public/uploads public/plugins
sudo find build storage public/uploads public/plugins -type d -print0 | sudo xargs -0 chmod g+s
```

### Updates and your themes

Built-in themes are updated with xepress, which is why they're read-only. Your **copies** and **uploaded** themes live in `storage/themes/` and are never touched by an update. They're rebuilt with the new compiler, though. If a change in xepress breaks one, it keeps its last good build and Appearance shows the error. Customizations and layouts are stored in the database, not in theme files, so they survive updates of built-in themes too.

## Backing up

### The simple way: copy two folders

```bash
tar czf xepress-backup-$(date +%F).tgz storage public/uploads
```

That archive is a complete backup. To restore it, unpack it over a fresh checkout and run `composer install`.

SQLite is safe to copy while the site is running in most cases, because writes are quick and rare. For a guaranteed-consistent copy, use SQLite's own backup command:

```bash
sqlite3 storage/xepress-*.sqlite ".backup 'storage/backups/manual.sqlite'"
```

### The portable way: export the content

**Admin → Tools → Import & export → Download .zip** gives you every article, page, category, media file and the menu, plus the site's and theme's settings, in a documented format. It's not a full backup (users and plugins aren't in it), but it's the copy that will still be readable in ten years, and it imports into any xepress site. See [Importing and exporting content](article:importing-and-exporting-content).

### Automatic copies

Every database upgrade puts a copy in `storage/backups/` first. Those files accumulate, so clear out old ones now and then.

### A schedule

A small site might keep a nightly copy of the two folders (a cron job running the `tar` line above, sent somewhere off the server), plus a monthly content export. Test a restore once: a backup you've never restored is a hope, not a backup.

## Moving a site

### To another server, same address

1. On the new server, follow [Installing xepress on a server](article:installing-xepress-on-a-server) up to the point of opening the site, **without** running the installer.
2. Copy `storage/` and `public/uploads/` from the old server into the new checkout.
3. Fix the permissions (the `chgrp`/`chmod` lines from the install article).
4. Run `php bin/xepress check`, then point the domain at the new server.

The database, settings, themes and plugins all came along in `storage/`.

### To a new address

The same steps work: xepress stores links to its own pages as they are, and works out the site's base address on every request. But articles whose text contains full addresses of the old site (`https://old.example.com/uploads/…`) keep pointing there. To rewrite them, move through a content file instead:

1. On the old site, **export** a `.zip`. Links to the site's own files, articles, pages and categories become references.
2. On the new site, **install** with **Start with → your own file**, or import the `.zip` into a fresh install.

Every reference becomes an address on the new site. Then install any themes and plugins you used (they're not in content files), and activate them.

### Into a sub-folder, or out of one

A site at `example.com/blog/` and one at `blog.example.com` are the same to xepress. It works out its base from each request. Content files handle the move cleanly, as above. On the command line, an import uses the address you last opened the site at while signed in; `--base=/blog` overrides it.

## Starting over

To reset a test site completely, delete `storage/` and the contents of `public/uploads/`. The next visit shows the installer.

Next: [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe).
