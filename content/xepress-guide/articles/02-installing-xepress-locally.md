The quickest way to understand xepress is to run it. On your own computer, that takes a few minutes and four commands. This article walks through them, explains what each one does, and covers the problems you are most likely to meet.

## What you need

- **PHP 8.2 or newer**, from the command line, with the **pdo_sqlite** extension. On macOS, Homebrew's `php` includes it. On Debian or Ubuntu, install `php-cli php-sqlite3 php-mbstring`. On Windows, the official PHP zip works: enable `extension=pdo_sqlite` and `extension=mbstring` in `php.ini`.
- **Composer**, PHP's package manager, from [getcomposer.org](https://getcomposer.org).
- **Access to the phpxe repository.** xepress installs phpxe straight from GitHub, so Composer needs to be able to read it. If you use the GitHub CLI, `gh auth login` once is enough.
- Optionally, PHP's **zip** extension (`php-zip`), which you need to install themes and plugins from `.zip` files and to export content as a `.zip`.

Run `php -v` and `php -m` to check your version and the extensions you have.

## The four commands

```bash
gh repo clone acidtumbleweed/xepress
cd xepress
composer install
composer serve
```

Then open **http://localhost:8000** in your browser.

### What they do

**`gh repo clone`** downloads the code. `git clone` works just as well if you prefer it.

**`composer install`** does two jobs. First it installs the PHP libraries xepress uses: phpxe's compiler and runtime, its Bulma components for the admin, an HTML sanitizer and PHPUnit for the tests. Then it runs `php bin/xepress build`, which compiles every admin screen and every theme into `build/`. You will see the build's output at the end. It lists each theme and plugin it compiled.

**`composer serve`** starts PHP's built-in web server on port 8000, with `public/` as the folder it serves. It's meant for development, not for a public site. For that, see [Installing xepress on a server](article:installing-xepress-on-a-server).

## The first visit

On its first visit, xepress notices it isn't installed and shows the **installer**: one form with your site's title, an optional tagline, your name, your email, a password (at least ten characters), and what to start with. The next article, [The installer and your first ten minutes](article:first-steps-with-xepress), covers it in detail.

Behind the scenes, the installer creates `storage/` with three things in it:

- `storage/config.php`: the site's configuration (which database file to use, plus any switches you add later);
- the SQLite database, named with a random suffix so it can't be guessed;
- `storage/backups/`, where database upgrades put a copy first.

To start over from scratch, stop the server and delete `storage/` (and anything you uploaded into `public/uploads/`). The next visit shows the installer again.

## Pretty addresses

With `composer serve`, addresses look like `http://localhost:8000/article/hello`. The built-in server sends every request to `public/index.php`, and xepress's router does the rest. On a real server, Apache does the same with the `.htaccess` files xepress ships. If a server can't rewrite addresses, xepress still works with addresses like `/index.php/article/hello`.

## Developing xepress itself

If you're going to change xepress's code, two more commands matter:

```bash
composer test      # the whole test suite
composer build     # recompile views and themes after editing them by hand
```

The tests run the real application in-process, with routing, compiled views and a fresh SQLite database in a temporary folder. So a green run means the site really works, not just that individual functions do. They take about ten seconds.

When you edit files in `views/` or `themes/` with your own editor (rather than in the admin's theme editor), run `composer build`, or press **Build** in Admin → Tools, to compile them. The admin's own editor compiles on save.

To work on phpxe at the same time, check it out next to xepress and point Composer at it with a local `composer.local.json` (git ignores it). The README in the repository explains how.

## When something goes wrong

**"could not find driver" or a blank page on the first visit.** PHP has no SQLite driver. Install `php-sqlite3` (Linux) or enable `pdo_sqlite` in `php.ini` (Windows), and check with `php -m | grep -i sqlite`.

**Composer asks for a GitHub token, or says it can't find phpxe.** Composer can't read the phpxe repository. Sign in with `gh auth login`, then give Composer your token: `composer config --global github-oauth.github.com "$(gh auth token)"`.

**"Address already in use".** Something else is using port 8000. Run the server on another port: `php -S 127.0.0.1:8080 -t public public/index.php`.

**The admin looks unstyled.** The build didn't finish, or `public/plugins/` (where the build publishes Bulma's CSS) isn't there. Run `php bin/xepress build` and look at its output for errors.

**`php bin/xepress check`** answers most "is everything in place?" questions. It reports whether the site is built and installed, whether the folders xepress writes to are writable, and how large an upload PHP accepts.

Next: [Installing xepress on a server](article:installing-xepress-on-a-server).
