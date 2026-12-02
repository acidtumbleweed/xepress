# xepress

**xepress** is a small, fast CMS built on [phpxe](https://github.com/acidtumbleweed/phpxe). Write articles in Markdown,
save drafts, publish (or schedule) them, and xepress serves them as a clean, responsive blog.

- **One-step install.** Run `composer install`, open the site and fill in one form. No database server is needed:
  everything lives in a single SQLite file.
- **Fast.** Every screen is a phpxe template compiled ahead of time into plain PHP. A public page renders in about
  0.1 ms; the whole request, including the database, takes under 1 ms.
- **Themes are phpxe plugins.** The public site is drawn entirely by `themes/default`, a folder of HTML components.
  The admin is built from phpxe's Bulma component library.
- **Safe by default.** Output escaping, CSRF tokens on every form, hashed passwords, safe Markdown (raw HTML and
  `javascript:` links are neutralised), and the database lives outside the web root.

## What you get today

- A public blog: home page with pagination, article pages with reading time and older/newer links, and a 404 page.
- An admin for the owner:
  - articles list with published, draft and scheduled counts;
  - Markdown editor with live preview;
  - drafts, publish, unpublish, scheduled publishing, custom URLs and summaries;
  - delete, site settings and password change.

## Requirements

- PHP 8.2+ with the `pdo_sqlite` extension (on Debian/Ubuntu: `apt install php-sqlite3`)
- Composer
- Read access to the private `acidtumbleweed/phpxe` repository (xepress installs phpxe from GitHub)

## Try it locally

```bash
gh repo clone acidtumbleweed/xepress
cd xepress
composer install        # also compiles the views (bin/xepress build)
composer serve          # http://localhost:8000
```

Open http://localhost:8000, and the installer asks for a site title and your account. That's it.

## Install on a server (Apache, `/var/www/html/xepress`)

```bash
sudo apt install -y php-cli php-sqlite3 php-mbstring libapache2-mod-php unzip git gh
sudo a2enmod rewrite && sudo systemctl restart apache2
gh auth status || gh auth login
```

Composer installs phpxe from GitHub, so give it your GitHub login:

```bash
composer config --global github-oauth.github.com "$(gh auth token)"
```

Clone into the web root and install:

```bash
sudo mkdir -p /var/www/html/xepress && sudo chown "$USER": /var/www/html/xepress
gh repo clone acidtumbleweed/xepress /var/www/html/xepress
cd /var/www/html/xepress
composer install --no-dev --optimize-autoloader
```

Let the web server write to `storage/`:

```bash
sudo chown -R www-data: storage
```

Then open **http://YOUR-SERVER/xepress/** and fill in the installer.

The repository's own `.htaccess` sends visitors to `public/` and refuses everything else, so the database and source
code are never served. For that to work, Apache must allow `.htaccess` files: set `AllowOverride All` for
`/var/www/` in `/etc/apache2/apache2.conf` and restart Apache. Better still, give xepress its own virtual host with
`DocumentRoot /var/www/html/xepress/public`.

`php bin/xepress check` shows whether the site is built and installed, and whether `storage/` is writable.

### Updating

```bash
cd /var/www/html/xepress
git pull
composer install --no-dev --optimize-autoloader
```

`composer install` recompiles the views. Database changes apply themselves on the next request.

### Backups

Everything is in `storage/`: the SQLite database and `config.php`. Copy that folder.

## How it's built

```
public/index.php        the only PHP file the web server runs
src/                    the application: routing, controllers, repositories, Markdown, security
views/pages/            phpxe pages: site/ (one line each; the theme draws them), admin/, install.html
views/components/       admin components (layout, flash messages, form errors...) built from Bulma components
themes/default/         the public theme, a phpxe plugin (prefix "theme-"); see its README for the contract
storage/                created by the installer: database + config (never web-readable)
build/                  compiled phpxe output, written by `composer install` / `php bin/xepress build`
```

A request goes: `public/index.php` → `App` (router) → a controller loads data and calls
`$view->Render('site/home', [...])` → phpxe runs the compiled `build/site/home.php` with those variables.

The public pages are deliberately thin. `views/pages/site/home.html` is just:

```html
<theme-home />
```

and `themes/default/components/home.html` draws the page with the theme's own components:

```html
<theme-layout title="{site[tagline]}">
    <foreach collection="{articles}" as="article">
        <theme-article-card article="{article}" />
    <else />
        <div class="empty">…</div>
    </foreach>
    <theme-pagination info="{pagination}" />
</theme-layout>
```

The admin uses the Bulma plugin that ships with phpxe:

```html
<bulma-field label="Email">
    <bulma-input type="email" name="email" value="{email}" required autofocus />
</bulma-field>
<bulma-button type="submit" color="primary" fullwidth>Sign in</bulma-button>
```

After changing anything in `views/` or `themes/`, run `php bin/xepress build` (or `composer build`).

### Making a theme

Copy `themes/default`, change its `name` in `phpxe.json`, and point `pluginDirectories` in xepress's `phpxe.json`
at it (keep the `theme-` prefix). [themes/default/README.md](themes/default/README.md) lists the components and
variables a theme provides.

## Development

```bash
composer test
```

The tests run the real application in-process: routing, compiled views, SQLite in a temp folder. They cover
installation, signing in, CSRF, drafts, publishing, scheduling, slugs, editing, deleting, settings, pagination and
escaping.

To develop against a local phpxe checkout next to this one:

```bash
COMPOSER=composer.local.json composer install
```

`composer.local.json` is git-ignored; copy `composer.json`, then replace the repository with
`{ "type": "path", "url": "../phpxe" }` and require `"acidtumbleweed/phpxe": "*@dev"`.

## Roadmap

- MySQL support (the SQL is already portable; only the connection needs configuring)
- Tags and categories, RSS feed, image uploads
- More themes, and theme selection from the admin
- Multiple authors and roles

## License

MIT
