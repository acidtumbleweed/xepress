Running xepress for the world takes a little more care than running it on your laptop. The web server needs the right modules, the right permissions on the right folders, and a sensible upload limit. This article goes through a complete install on Ubuntu or Debian with Apache. The same ideas apply to nginx or other systems.

## 1. Packages

```bash
sudo apt install -y php-cli php-sqlite3 php-mbstring php-zip libapache2-mod-php unzip git gh
sudo a2enmod rewrite && sudo systemctl restart apache2
```

- `php-sqlite3` is the database driver, and `php-mbstring` handles text in any language.
- `php-zip` lets you install themes and plugins from `.zip` files and export content as a `.zip`.
- `libapache2-mod-php` runs PHP inside Apache.
- `mod_rewrite` gives you clean addresses (`/article/hello` instead of `/index.php/article/hello`).

## 2. Composer and GitHub

Install Composer from [getcomposer.org](https://getcomposer.org). Composer installs phpxe from GitHub, so sign in and hand Composer your token:

```bash
gh auth status || gh auth login
composer config --global github-oauth.github.com "$(gh auth token)"
```

## 3. The code

This example installs into `/var/www/html/xepress`, so the site lives at `http://your-server/xepress/`:

```bash
sudo mkdir -p /var/www/html/xepress && sudo chown "$USER": /var/www/html/xepress
gh repo clone acidtumbleweed/xepress /var/www/html/xepress
cd /var/www/html/xepress
composer install --no-dev --optimize-autoloader
```

`--no-dev` leaves out the test tools, and `--optimize-autoloader` makes PHP find classes a little faster. The install ends by compiling the admin and every theme.

## 4. Permissions

You own the code. The web server (user `www-data`) needs to write to four folders:

| Folder | What the web server writes there |
|---|---|
| `storage/` | the database, the configuration, backups, installed themes and plugins, logs |
| `public/uploads/` | the media library's files |
| `build/` | compiled pages, so themes can be built from the admin |
| `public/plugins/` | the CSS and assets every build publishes |

Give the `www-data` group write access, and make new files inherit the group, so that both you and Apache can keep working in them:

```bash
sudo chgrp -R www-data build storage public/uploads public/plugins
sudo chmod -R g+rwX build storage public/uploads public/plugins
sudo find build storage public/uploads public/plugins -type d -print0 | sudo xargs -0 chmod g+s
```

Admin → Tools shows whether each of these is writable by the web server, so you can check from the browser later.

## 5. Let Apache read .htaccess

The repository's top-level `.htaccess` sends every visitor into `public/` and refuses everything else. That's what keeps `storage/`, `src/` and `vendor/` from ever being served. Apache must be allowed to read it. In `/etc/apache2/apache2.conf`, find the `<Directory /var/www/>` section and set:

```apache
AllowOverride All
```

Then `sudo systemctl restart apache2`.

**Better still**, give xepress a virtual host of its own, with `DocumentRoot /var/www/html/xepress/public`. Then only `public/` is reachable at all, whatever happens to the `.htaccess` files.

## 6. Install

Open `http://your-server/xepress/` and fill in [The installer and your first ten minutes](article:first-steps-with-xepress). Use a strong password. This is a public site now.

## Upload size

PHP's default upload limit is 2 MB, too small for most photos. xepress raises it to 32 MB in two places:

- `public/.htaccess`, for Apache with mod_php;
- `public/.user.ini`, for PHP-FPM.

If the Media page still says 2 MB, your server ignores both. Set `upload_max_filesize` and `post_max_size` in `php.ini` (on Ubuntu, `/etc/php/8.3/apache2/php.ini`, with your PHP version) and restart Apache.

## HTTPS

xepress doesn't care how HTTPS is provided, but your visitors and your password do. On a server with a domain name, [Let's Encrypt](https://letsencrypt.org)'s `certbot --apache` sets it up in a minute. Behind a proxy or tunnel, terminate HTTPS there.

## Running commands on the server

Commands that write files should run as the web server's user. Then the files they create stay writable by Apache:

```bash
sudo -u www-data php bin/xepress schema upgrade
sudo -u www-data php bin/xepress content import my-site.zip
```

Read-only commands, like `php bin/xepress check`, can run as you.

## Checking the install

```bash
php bin/xepress check
```

reports whether the site is built and installed, whether `storage/`, `public/uploads/` and `build/` are writable, and the upload limit PHP will enforce. The same check runs from **Admin → Tools → Check the installation**.

## Hardening options

`storage/config.php` is a plain PHP array, and three switches in it are worth knowing about on a public server. None of them can be changed from the admin, on purpose:

- `'theme_code' => false`: nobody can change theme code from the admin. Customizing and layouts still work.
- `'plugin_code' => false`: nobody can install or switch on plugins from the admin.
- `'safe_mode' => true`: no plugin is loaded at all, which is handy when one misbehaves.

[How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe) explains each of them, and [Updates, backups and moving a site](article:updates-backups-and-moving) covers keeping the server current.

Next: [The installer and your first ten minutes](article:first-steps-with-xepress).
