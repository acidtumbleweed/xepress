# xepress

**xepress** is a small, fast CMS built on [phpxe](https://github.com/acidtumbleweed/phpxe). Write rich articles with
a full editor, add images and downloads from a media library, save drafts, publish (or schedule) them, and xepress
serves them as a clean, responsive blog.

- **One-step install.** Run `composer install`, open the site and fill in one form. No database server is needed:
  everything lives in a single SQLite file.
- **Fast.** Every screen is a phpxe template compiled ahead of time into plain PHP. A public page renders in about
  0.1 ms; the whole request, including the database, takes under 1 ms.
- **Themes are phpxe plugins.** The public site is drawn entirely by `themes/default`, a folder of HTML components.
  The admin is built from phpxe's Bulma component library.
- **Safe by default.** Output escaping, CSRF tokens on every form, hashed passwords, and a strict HTML sanitizer on
  every save (scripts, event handlers, `javascript:` links and unknown embeds are removed). Uploads are accepted only
  by their real content type and can never run as code, and the database lives outside the web root.

## What you get today

- A public blog: home page with pagination, article pages with reading time and older/newer links, and a 404 page.
- An admin for the owner:
  - articles list with published, draft and scheduled counts;
  - a rich text editor ([Jodit](https://xdsoft.net/jodit/), bundled) with a full toolbar: headings, fonts, sizes,
    colours, bold/italic/underline/strike, super/subscript, lists, indents, alignment, line height, links, images,
    video embeds (YouTube, Vimeo), tables, horizontal rules, special characters, find, source view, fullscreen and
    preview;
  - images can be pasted or dragged straight into the editor, and the **Media** button inserts images or download
    links from the library;
  - drag across table cells to bold, colour, resize or align them all at once;
  - Publish / Save draft (or Update / Unpublish) right in the toolbar, so they work in fullscreen; <kbd>Ctrl</kbd>+<kbd>S</kbd>
    saves without changing the status;
  - a settings panel that can be hidden for more writing room (remembered per browser);
  - cover images for articles, shown on the home page and the article page;
  - a media library: drag-and-drop uploads (images, PDFs, office documents, audio, video, ZIP and text), image
    descriptions, copy link and delete;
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

Let the web server write to `storage/` (the database) and `public/uploads/` (media):

```bash
sudo chown -R www-data: storage public/uploads
```

Then open **http://YOUR-SERVER/xepress/** and fill in the installer.

The repository's own `.htaccess` sends visitors to `public/` and refuses everything else, so the database and source
code are never served. For that to work, Apache must allow `.htaccess` files: set `AllowOverride All` for
`/var/www/` in `/etc/apache2/apache2.conf` and restart Apache. Better still, give xepress its own virtual host with
`DocumentRoot /var/www/html/xepress/public`.

`php bin/xepress check` shows whether the site is built and installed, whether `storage/` and `public/uploads/` are
writable, and the upload size limit.

### Upload size

PHP's default upload limit is 2 MB, too small for most photos. xepress raises it to 32 MB through `public/.htaccess`
(Apache with mod_php) and `public/.user.ini` (PHP-FPM). If the Media page still says 2 MB, set `upload_max_filesize`
and `post_max_size` in your `php.ini` (on Ubuntu: `/etc/php/8.3/apache2/php.ini`) and restart the web server.

### Updating

```bash
cd /var/www/html/xepress
git pull
composer install --no-dev --optimize-autoloader
```

`composer install` recompiles the views. Database changes apply themselves on the next request.

### Backups

Copy `storage/` (the SQLite database and `config.php`) and `public/uploads/` (your media).

## How it's built

```
public/index.php        the only PHP file the web server runs
src/                    the application: routing, controllers, repositories, Markdown, security
views/pages/            phpxe pages: site/ (one line each; the theme draws them), admin/, install.html
views/components/       admin components (layout, flash messages, form errors...) built from Bulma components
themes/default/         the public theme, a phpxe plugin (prefix "theme-"); see its README for the contract
storage/                created by the installer: database + config (never web-readable)
public/uploads/         media library files, by year/month (PHP is disabled here)
public/assets/vendor/   Jodit, the rich text editor (MIT)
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
installation, signing in, CSRF, drafts, publishing, scheduling, slugs, editing, deleting, settings, pagination,
HTML sanitizing, uploads (including disguised and SVG files being refused), the media library and cover images.

To develop against a local phpxe checkout next to this one:

```bash
COMPOSER=composer.local.json composer install
```

`composer.local.json` is git-ignored; copy `composer.json`, then replace the repository with
`{ "type": "path", "url": "../phpxe" }` and require `"acidtumbleweed/phpxe": "*@dev"`.

## Roadmap

- MySQL support (the SQL is already portable; only the connection needs configuring)
- Tags and categories, RSS feed
- Image resizing (thumbnails and large-photo downscaling) and image captions
- More themes, and theme selection from the admin
- Multiple authors and roles

## License

MIT
