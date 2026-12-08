# xepress

**xepress** is a small, fast CMS built on [phpxe](https://github.com/acidtumbleweed/phpxe). Write rich articles with
a full editor, add images and downloads from a media library, save drafts, publish (or schedule) them, and xepress
serves them as a clean, responsive blog.

- **One-step install.** Run `composer install`, open the site and fill in one form. No database server is needed:
  everything lives in a single SQLite file.
- **Fast.** Every screen is a phpxe template compiled ahead of time into plain PHP. A public page renders in about
  0.1 ms; the whole request, including the database, takes under 1 ms.
- **A real theme engine.** The public site is drawn entirely by a theme: phpxe templates, CSS, **regions** the owner
  fills with blocks by drag and drop, and **settings** (colours, fonts, banners...) the owner changes without code.
  Themes are edited in the browser, previewed before they go live, and shared as `.zip` files.
- **Safe by default.** Output escaping, CSRF tokens on every form, hashed passwords, and a strict HTML sanitizer on
  every save (scripts, event handlers, `javascript:` links and unknown embeds are removed). Uploads are accepted only
  by their real content type and can never run as code, and the database lives outside the web root.

## What you get today

- A public blog: home page with pagination, article pages with reading time and older/newer links, and a 404 page.
- **Pages** next to articles: a page you write (About, Contact...) or an **article feed** (an introduction, then your
  latest articles with pagination), with drafts, and any page can be the **front page**.
- **Categories** for articles (one level of sub-categories): each has its own page at `/category/<name>` in the order
  you choose (newest first, or oldest first for a guide read in order), and shows up in the menu, a Categories block,
  feed pages of one category, and in content files, so a site can import just one category of someone else's content.
- A **site menu** you arrange: Home, pages, categories and links, dragged into order, with one level of sub-menus
  (themes show them as drop-downs).
- **People**: anyone can make an account (when sign-up is open; Admin → Settings), and admins give them a role:
  *owner* · *admin* · *editor* (every article, page, file, the menu, categories) · *moderator* (comments, reports,
  bans) · *author* (publishes and uploads, manages their own) · *contributor* (writes drafts and sends them for review)
  · none (a *member*: their own profile, and comments). The owner changes what each role may do (create/see/change/
  delete per kind of thing: none, their own or everyone's) and adds roles of their own in People → Roles. Admins can also make accounts for people, set passwords, hand the site over, and **ban** someone
  for a day, a week, 30 days, a year or for good, with a reason they're shown (their email stays taken, so they can't
  just join again). Every admin route is checked against the role (`src/Security/Roles.php`), and sign-in and sign-up
  are rate-limited.
- **Who can see what**: the whole site, a category (and its sub-categories), an article, a page or a menu item can be
  for *everyone*, *people signed in*, or a role and up (contributors, authors, editors, admins). Things follow what
  they're in (an article its category, a category its parent, everything the site's setting in Admin → Settings)
  unless they say otherwise, so a members-only section is one setting on a category. Visitors who may not see
  something are asked to sign in; signed-in people without the role get "not found"; and it's left out of every list,
  menu, block and next/previous link. A menu item can also show only to visitors (a "Join" link). Uploaded files keep
  public addresses: someone with the link to an image can still open it.
- **Email** (optional; the installer asks, or later Settings → Email): new accounts get a link to confirm their
  address, **Forgot your password?** sends a one-hour reset link, changing your email waits until the new address is
  confirmed, and a **contact form** goes on any page you choose. Messages land in Admin → **Messages** whether or not
  email is on; with it on, your contact address hears about each one and answers are sent from it. Two sender
  addresses only: *no-reply* (links and notices) and *contact* (answers people can reply to). Admins design the
  emails in **Settings → Email designs**: colours, logo, type, footer, and each email's subject and words (Markdown
  with placeholders like `{{name}}` and `{{link}}`), with a live preview and test sends. See [Email](#email).
- **Reports**: people signed in report a comment, an article, a page or a person (and plugins' things, like forum
  posts); Admin → **Reports** groups them by the thing for moderators and editors, who resolve them (hide or delete the
  comment, unpublish the article, a plugin's own action) or dismiss them. Every decision is logged.
- **Analytics**, without cookies or keeping addresses: views by visitors and by signed-in people, different visitors
  a day, the most viewed articles and pages, where visitors came from and the links to other sites they clicked
  (Admin → **Analytics**, for admins and editors). Robots and browsers asking not to be tracked aren't counted.
- **Comments** (off until you turn them on in Settings): people signed in comment on articles, with one level of
  replies, as plain text (no links or markup). Nothing waits, a person's first comment waits, or every comment waits
  for approval; people who can approve are never held back. Each article can close its own. Admin → **Comments**:
  editors moderate every comment, authors those on their own articles; the article's author gets an email for each
  one. Themes place the section with `{comments}` (or get it after the article).
- **Author pages** at `/author/<slug>`: a writer's picture, bio and website, then their articles. Bylines link to them.
- An admin for the owner and the staff:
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
    descriptions, copy link, a **recycle bin** (restore, or delete for good); **folders and sub-folders** in a file manager like Windows Explorer: a folder
    tree, an address bar with back/forward/up, large icons or a sortable details list, a details pane (preview, address,
    description), click/Ctrl/Shift/box selection, drag and drop of files and folders onto any folder (and files from
    your computer to upload them there), right-click menus, inline rename (F2), cut and paste (Ctrl+X, Ctrl+V), Delete,
    and search across every folder. Folders only organise the library: a file keeps its address wherever it's filed,
    so moving one never breaks a link. The editors' picker browses folders too;
  - a ✎ button first in the admin menu to start a new article from anywhere;
  - drafts, publish, unpublish, scheduled publishing, custom URLs and summaries;
  - delete, site settings; your own account at `/account` (name, picture, bio, password);
  - **Appearance**: pick a theme (three ship with xepress: *xepress Default*, the newspaper-style *Broadsheet* and *Reference* for documentation),
    **Customize** its settings with a live preview, arrange its **Layout** (menus, sidebars, banners, calls to action,
    recent articles) by dragging blocks between regions, and **Edit files**: its templates and CSS, in the browser,
    compiled on save (a mistake never takes the site down: it keeps the last good build);
  - **Plugins**: PHP plugins that add components (placed in articles and pages with the editor's 🧩 button, or in
    theme regions), admin pages, settings, public addresses and editor tools, and can talk to other services. Install
    a `.zip`, switch plugins on and off; a plugin that fails is switched off instead of taking the site down.
    Components show in the editor as they will on the site; click one to place it (its own line, centred, left or
    right with text around it, side by side) and size it. Two plugins ship with it: *World Clock*, and
    *Ads* (your own ads in spots, views and clicks counted, or an ad network's code behind the code door);
    *Magic: The Gathering* lives in [its own repository](https://github.com/acidtumbleweed/xepress-mtg). Themes live here too: submit a theme `.zip` (checked file by file and built before
    it's added) or download any theme to share it. [docs/PLUGINS.md](docs/PLUGINS.md) is the guide to making plugins;
  - **Tools**: xepress's commands (build, check, database status/upgrade...) without a terminal, and the log of
    changes to theme code;
  - **Content as data**: import pages, articles, media, the menu and settings from a `.json` or `.zip` (written by
    hand, by a script, or exported from another site; Markdown welcome), with a preview of what it will do first;
    export the site's content the same way; or start a new site with a content file in the installer.
    [docs/CONTENT.md](docs/CONTENT.md) is the format;
  - a theme editor with syntax highlighting (CodeMirror, bundled), phpxe's own syntax picked out, and compile errors
    marked on their line.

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

Let the web server write to `storage/` (the database, installed themes), `public/uploads/` (media), `build/`
(compiled pages, so themes can be built from the admin) and `public/plugins/` (the Bulma and theme files every build
publishes), while you keep writing to them too:

```bash
sudo chgrp -R www-data build storage public/uploads public/plugins
sudo chmod -R g+rwX build storage public/uploads public/plugins
sudo find build storage public/uploads public/plugins -type d -print0 | sudo xargs -0 chmod g+s
```

Admin → Tools shows whether each of these is writable by the web server.

Then open **http://YOUR-SERVER/xepress/** and fill in the installer.

The repository's own `.htaccess` sends visitors to `public/` and refuses everything else, so the database and source
code are never served. For that to work, Apache must allow `.htaccess` files: set `AllowOverride All` for
`/var/www/` in `/etc/apache2/apache2.conf` and restart Apache. Better still, give xepress its own virtual host with
`DocumentRoot /var/www/html/xepress/public`.

`php bin/xepress check` shows whether the site is built and installed, whether `storage/`, `public/uploads/` and
`build/` are writable, and the upload size limit. To upload and download themes, PHP needs zip support
(`sudo apt install php-zip`).

### On Hostinger (shared and cloud hosting)

Hostinger's Premium, Business and Cloud plans run xepress as it is: PHP 8.2+, SQLite, Composer and SSH are all
there, and the web server (LiteSpeed) reads `.htaccess` files. PHP runs as your own account, so there's no
`www-data` group to set up.

1. **PHP.** In hPanel → *Advanced → PHP Configuration*, choose **PHP 8.3** (8.2 or newer). Under *PHP extensions*,
   make sure `pdo_sqlite`, `sqlite3`, `fileinfo`, `mbstring` and `zip` are ticked (they are by default). Under *PHP
   options*, raise `upload_max_filesize` to `32M` and `post_max_size` to `64M` if you upload big photos.
2. **SSH.** In *Advanced → SSH Access*, switch SSH on and note the command it shows
   (`ssh -p 65002 u123456789@…`). Connect, then check: `php -v` (8.2 or newer) and `composer --version`.
3. **The code.** Each domain lives in `~/domains/<your-domain>/`, and its web root is `public_html/`. Put xepress
   next to it, then make `public_html` point at xepress's `public/` folder, so the database and the source code are
   never inside the web root:

   ```bash
   cd ~/domains/example.com
   git clone https://github.com/acidtumbleweed/xepress.git xepress
   cd xepress
   composer install --no-dev --optimize-autoloader
   cd ..
   mv public_html public_html.old          # Hostinger's placeholder page; delete it once the site works
   ln -s xepress/public public_html
   ```

   If Composer stops with a GitHub rate-limit message, make a token at github.com → Settings → Developer settings
   (no scopes needed for public repositories) and run `composer config --global github-oauth.github.com <token>`.

   If your plan won't serve a symlinked `public_html`, clone xepress **into** `public_html` instead
   (`git clone … public_html`): the repository's own `.htaccess` sends visitors to `public/` and refuses everything
   else. Check it: `https://example.com/storage/config.php` must give *403 Forbidden*, never a download.
4. **HTTPS.** In hPanel → *Security → SSL*, make sure the domain's certificate is active, and turn on *Force HTTPS*.
5. **Install.** Open `https://example.com/` and fill in the installer. In its **Email** section, use the site address
   `https://example.com` and your Hostinger mailboxes (server `smtp.hostinger.com`, port 465, SSL/TLS; see
   [Email](#email)). You can also skip email and set it up later in Settings → Email.
6. **Check.** `php bin/xepress check` (over SSH, in the xepress folder) or Admin → Tools shows whether everything
   is writable and the upload limit.

To update later: `cd ~/domains/example.com/xepress && git pull && composer install --no-dev --optimize-autoloader`.

#### Without SSH: deploy over FTP

Hostinger's entry plans have no SSH, but every plan has FTP. `bin/deploy` puts xepress there from your own computer
(which needs PHP 8.2+ with the `ftp` extension, git and Composer: the server needs none of them). It builds a clean
copy of a commit (Composer's production install, with `vendor/` and `build/`), then uploads only the files that changed
since the last deploy. Uncommitted changes never go up.

1. In hPanel → *Files → FTP Accounts*, note the FTP host (`ftp.example.com`, or the IP shown), port 21, and the
   username (`u123456789.example.com`); set the password there if you don't know it.
2. In your xepress folder, `php bin/deploy init` writes `deploy.json` (git ignores it). Fill in the target:

   ```json
   {
       "targets": {
           "hostinger": {
               "type": "ftp", "host": "ftp.example.com", "port": 21, "user": "u123456789.example.com",
               "path": "/public_html", "tls": true, "passive": true, "url": "https://example.com"
           }
       }
   }
   ```

   `path` is your web folder as the FTP account sees it. hPanel's FTP Accounts page shows each account's folder: if
   it already *is* the site's `public_html`, use `/`; if it's your home folder, use `/public_html` (or
   `/domains/example.com/public_html`). Not sure? `--dry-run` lists what's in the folder when it isn't empty, and the
   right one holds only Hostinger's `default.php`. `tls` keeps the password and the files encrypted (explicit FTPS);
   set it to `false` only if the server can't do FTPS. The password is **never** in the file: put it in `XEPRESS_FTP_PASSWORD`, or you're asked.
   Add more targets (a staging site) under other names.
3. See what would happen, then deploy:

   ```bash
   php bin/deploy hostinger --dry-run
   ```

   ```bash
   php bin/deploy hostinger
   ```

   The first deploy uploads about 2,000 files (a few minutes on a slow line), removes Hostinger's placeholder
   (`default.php`), and refuses a folder that holds anything else (a WordPress, an older copy) unless you pass
   `--force`, which uploads over it and deletes nothing. Then open the site: the installer starts.
4. **Updates** are the same command after a `git pull` (or your own commits). Only changed files go up, each one
   uploaded under a temporary name and then swapped in, so visitors never get half a file; files that left xepress are
   deleted. The database updates itself on the next visit (after a backup to `storage/backups/`).
   Once xepress publishes signed releases, a site can also update itself: Admin → Tools → **Updates** (see
   [Updating](#updating)); both ways keep the same list of files, so you can mix them.

What was uploaded is listed on the server in `storage/deploy-manifest.json` (refused to visitors, like all of
`storage/`). A deploy only ever deletes files from that list, and never touches `storage/` (database, `config.php`,
themes you installed, backups) or `public/uploads/` (media); builds of themes added on the site aren't in the list
either. A deploy cut short (a dropped connection) carries on where it stopped the next time. Options: `--ref=<tag or
hash>` deploys another commit (rolling back = deploying the older tag), `--fresh` uploads every file again (if someone
edited files on the server), `--rebuild` makes the package again. If the FTP account and PHP run as different users
(not on Hostinger), make `storage/`, `public/uploads/` and `build/` writable for PHP afterwards.

#### Or upload a .zip with the File Manager

`php bin/deploy zip` writes the same clean copy as `xepress-<commit>.zip`. In hPanel → *Files → File Manager*, open
`public_html`, delete Hostinger's placeholder (`default.php`), upload the .zip, and extract it **into `public_html`
itself** (you should see `composer.json`, `public/`, `storage/` directly in `public_html`, not in a sub-folder). Then
delete the .zip and open your site. To update, extract a newer zip over the old files (files that left xepress stay
behind; the FTP deploy removes them). Your database, settings and media stay: the zip's `storage/` and
`public/uploads/` hold nothing but their `.htaccess`.

Either way, the `.htaccess` at the top sends visitors to `public/` and refuses everything else; check that
`https://example.com/storage/config.php` shows *Forbidden* or *Not found*, never a download. Back up `storage/` and
`public/uploads/` (hPanel's own backups include them, since they're in your home folder).

### Upload size

PHP's default upload limit is 2 MB, too small for most photos. xepress raises it to 32 MB through `public/.htaccess`
(Apache with mod_php) and `public/.user.ini` (PHP-FPM). If the Media page still says 2 MB, set `upload_max_filesize`
and `post_max_size` in your `php.ini` (on Ubuntu: `/etc/php/8.3/apache2/php.ini`) and restart the web server.


### Thumbnails and optimising images

Large images get smaller copies when they're uploaded: a **thumbnail** (fits 480 px) and a **medium** one (fits
1600 px), saved next to the original as `<name>-thumb.webp` / `<name>-medium.webp` (JPEG when PHP's GD has no WebP).
A copy is only kept when it's lighter than the original and fits the storage limit; small images, animated GIFs and
images too big for PHP's memory get none. The library and the pickers show the thumbnails, and the site draws covers,
theme images, image blocks and pictures in articles and pages with `srcset`, so each visitor's browser downloads the
smallest one that's sharp enough (the stored text never changes). Images uploaded before this have none: run

```bash
sudo -u www-data php bin/xepress media thumbnails
```

once (or **Make thumbnails** in Admin → Tools). In the media library, **Optimise** (one image, or several picked)
re-saves images lighter: keep the format or turn them into JPEG, WebP or PNG, set the quality, and shrink them to a
maximum width. A format change gives the file a new name, and articles, pages and settings that showed the old one are
updated. **Settings → Images** can do the same to every new upload. It needs PHP's GD extension.

### Storage limit

Uploaded files (the media library, its bin and profile pictures) are what grows. Set a limit so the site, or all the
sites on a server, stay inside its disk: **Admin → Tools → Storage** (the owner, with the password; logged), or on the
command line:

```bash
sudo -u www-data php bin/xepress storage limit 20GB
```

On the main site the limit is for **all the sites together** (the main site plus every sub-site); a sub-site can also
get a smaller one of its own (on the same screen, or `--site=<name> storage limit 2GB`). `off` removes a limit;
`php bin/xepress storage` shows what each site uses. It's kept in `storage/config.php` as `'storage_limit'` (bytes);
the environment variable `XEPRESS_STORAGE_LIMIT=20GB` sets the main site's instead (and then the admin can't change
it). An upload that doesn't fit is refused with a message saying so, a content import checks before it starts, and
whatever the limits say, nothing is stored when it would leave the disk with under 64 MB free. Lowering a limit below
what's there removes nothing: uploads wait until there's room (the bin counts until it's emptied). The Media page
shows how full it is.

### Updating

There are three ways, depending on how the site was put on the server.

**From the admin** (sites installed from a release, a .zip or `bin/deploy`, where PHP may write the code: shared
hosting like Hostinger). The owner opens Admin → Tools → **Updates**: it shows the version the site runs and the
latest release, with its notes, and **Update to …** installs it after your password. The site downloads the release,
checks its signature (only releases signed with a key listed in `src/Update/ReleaseKeys.php` are installed, so a
tampered download, or someone else's, is refused), saves the files it replaces in `storage/backups/`, replaces
xepress's own files and removes the ones that left it, then rebuilds. Your database (it updates itself), settings,
media, and the themes and plugins you added are never touched. When a newer release is out, the owner sees
*Tools (update)* in the admin menu (the site asks at most twice a day, when the owner opens Updates). From a shell:
`php bin/xepress update check` / `update apply`. To switch updating off, add `'updates' => false,` to
`storage/config.php`. A site that's a git checkout, or whose code PHP can't write (a server set up as above, where
your account owns the code), says so and points here instead.

**With bin/deploy** from your computer (see *Without SSH: deploy over FTP*): `git pull`, then `php bin/deploy <target>`.

**With git** on the server:

```bash
cd /var/www/html/xepress
git pull
composer install --no-dev --optimize-autoloader
```

`composer install` recompiles the admin and every theme (or run `php bin/xepress build`, or **Build** in Admin → Tools).
If you forget, the site does it on its first visit after the pull: each build remembers the commit it was made from.
Database changes apply themselves on the next request, after a backup to `storage/backups/` (or run
`sudo -u www-data php bin/xepress schema upgrade`, or **Upgrade the database** in Admin → Tools).

### Backups

Copy `storage/` (the SQLite database, `config.php`, and themes you installed or copied) and `public/uploads/` (your
media). For the content alone, in a form any xepress site can import: Admin → Tools → Import & export → Download, or
`php bin/xepress content export`. Each sub-site keeps its own in `sub/<name>/storage/` and `sub/<name>/uploads/`.

### Sub-sites (blog.example.com next to example.com)

One xepress can run several sites: the main one and sub-sites at its subdomains. Each sub-site has its own articles,
pages, media, menu, settings, themes, plugins and roles; all of them share the main site's **accounts**, and one
sign-in works on every site.

1. On the main site, set its address (Settings → Email → Site address, like `https://example.com`).
2. Admin → **Sites** (the owner): type a name, like `blog`, and your password. xepress makes `sub/blog/`: a small
   front door (`index.php`, `.htaccess`) that runs the main site's code, plus its own `storage/`, `uploads/` and
   `build/`. Or on the command line: `php bin/xepress site new blog "My blog"`.
3. Point the subdomain at that folder. Hostinger: hPanel → Websites → your site → Domains → Subdomains, name
   `blog`, tick *Custom folder for subdomain*, folder `public_html/sub/blog`; then switch on SSL for it. Your own
   server: a virtual host for `blog.example.com` with `DocumentRoot /var/www/html/xepress/sub/blog` and
   `AllowOverride All`.
4. Open `https://blog.example.com/admin`. You own every sub-site; give other people roles there (its People: by the
   email of their account). Everyone else is a member on a sub-site until it gives them a role, whatever they are on
   the main site.

How it fits together:

- **Signing in, joining, passwords, email changes and bans** all happen on the main site: a sub-site's Sign in and
  Join send people there and back. With the first sub-site the sign-in cookie is shared with `.example.com`
  (`cookie_domain` in `storage/config.php`) and sessions are kept in the main site's `storage/sessions/`. Each site
  has its own form token, so one site's pages can't post to another.
- A sub-site keeps a copy of each person who comes by (name, picture, role here; never the password), so its
  articles and logs can show them. It follows the main site's account on each visit.
- **Updating** the main site updates them all: they run the same code, rebuild themselves on their first visit after
  an update or deploy, and upgrade their own databases. Deploys (`bin/deploy`) and updates never touch `sub/`.
- A sub-site's email goes through the main site's mail server until you set its own (its Settings → Email).
- Commands for a sub-site: add `--site=<name>`, like `php bin/xepress --site=blog build`. `php bin/xepress site list`
  lists them.
- Removing one (Admin → Sites) moves its folder to `storage/removed-sites/`, so nothing is lost.

### As a desktop app

xepress also runs as a desktop app with [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) (its
`examples/xepress`). There the code's folder is replaced with each version, so everything it writes goes elsewhere:

| Variable | |
|---|---|
| `XEPRESS_STORAGE` | storage/ (config, database, sessions) |
| `XEPRESS_UPLOADS` | public/uploads/ (the media library; served at /uploads) |
| `XEPRESS_BUILD` | build/ of the main site (compiled themes and admin screens). Built on the first visit when it's empty. |
| `XEPRESS_SOURCE` | Which code this is, where there's no .git: a new value rebuilds build/ once (as a `git pull` does). |
| `XEPRESS_UPDATES=0` | No in-admin updater: a new version of the app is the update. |

**Desktop mode** (`XEPRESS_DESKTOP=1`) makes it an app for the person signed in to the computer, like xe-journal: the
site installs itself on the first start (no form, email off, joining closed) and signs its owner in, so there's no
password to remember; the account pages step aside. It's on only inside phpxe-desktop (it also needs phpxe-desktop's
`PHPXE_DESKTOP=1` and per-run `PHPXE_TOKEN`, and a request from the computer itself), so a web server with the
variable set by mistake never signs anyone in. For the first start the app may set:

| Variable | |
|---|---|
| `XEPRESS_DESKTOP_TITLE`, `XEPRESS_DESKTOP_TAGLINE` | The site's title and tagline. |
| `XEPRESS_DESKTOP_THEME` | The theme it starts with (a slug in themes/). |
| `XEPRESS_DESKTOP_CONTENT` | A content pack in content/<name> to start with. |
| `XEPRESS_DESKTOP_OWNER` | The owner's name (else the computer account's full name). |

**Site → App lock** (the owner) sets an optional passphrase, kept as a hash in storage/config.php (`desktop_lock`,
never exported): then the app asks for it each time it starts and after **Lock** (where Sign out was), and changes to
theme code ask for it instead of a password. Without a lock, being in the app counts as confirmed. Nobody can reset a
forgotten passphrase.

**The drive vault.** With [xe-agent](https://github.com/acidtumbleweed/xe-agent) running, Tools → Import & export
has **Your drive vault**: **Save a copy to the drive** puts everything (the same .zip as Export, up to 20 MB) into the
encrypted vault on a removable drive, and **Bring a copy back…** reads it and shows what importing it would do, like an
uploaded file. xe-agent opens a window of its own for the vault's password (this app never sees it); the first time,
allow the app in xe-agent under Apps. The app's key from xe-agent is kept in storage/xe-agent.key.

**Windows of their own.** A link with `data-window="<name>"` (public/assets/windows.js, on every site and admin
page) opens in another window: an app window in phpxe-desktop (the same name brings that window forward), a named tab
in a browser. The lists have ⧉ (edit in a window of its own), View/Preview open a reading window, and the built-in
themes' Edit links open the editor in one, so you can write in one window and read another article in the next. When
two windows edit the same article or page, saving the older one says so (the form carries `opened_at`, the version it
opened) and only replaces the other's text when saved again; after a save, windows showing it reload and other
editors of it show a note.

## Email

xepress sends email through your host's mail server (SMTP; [Symfony Mailer](https://symfony.com/doc/current/mailer.html)).
Set it up while installing or in **Admin → Settings → Email** (the owner only, with their password). It's kept in
`storage/config.php`, not the database, and the mailbox passwords never go back to a browser.

- **Site address**: links in emails start with it (`https://example.com`). It's a setting, never taken from the
  request, so nobody can make the site email out a reset link to their own server.
- **Mail server**: host, port and encryption, shared by both mailboxes.
- **No-reply mailbox** (email address, user name, password): confirmation links, password resets, and the notice of
  each new contact message.
- **Contact mailbox** (email address, user name, password): answers to contact messages (people reply to it), and
  where new messages are announced. Optional: without it the no-reply mailbox does this.
  Each mailbox signs in as itself; an empty user name means its email address. Keep any personal address out of both:
  they're the only ones the site's emails show.

For **Hostinger** (Emails → your domain → the mailbox's settings): server `smtp.hostinger.com`, port `465`,
SSL/TLS, and for each mailbox its full address and its password (leave the user name empty). Then **Send a test**, and check the spam folder the first time. For mail to arrive
reliably, make sure the domain's SPF, DKIM and DMARC records are set (Hostinger's Emails → DNS settings shows them).

Without email, everything still works: accounts aren't asked to confirm, there's no password reset (an admin can set
a new password in People), and contact messages wait in Admin → Messages. For trying things locally, choose
"Write emails to storage/mail/": each email is saved as a `.eml` file.

## Security and theme code

Themes are code that runs in your visitors' browsers, and their templates are compiled to PHP on the server, so
changing them is guarded more closely than writing articles:

- **No PHP from a theme, ever.** Templates are compiled by phpxe, which refuses PHP tags and escapes all text into
  string literals (tests feed it hostile templates); theme `.zip` files may only contain templates, CSS, scripts,
  images and fonts, and are read entry by entry (no path can escape the theme's folder). Built-in themes are
  read-only in the admin.
- **Your password, again.** Saving a theme file, adding or deleting one, or submitting a theme needs your password
  in the last 15 minutes (signing in counts). A stolen session cookie or a script slipped into the admin isn't enough.
- **A switch only the server can flip.** Add `'theme_code' => false,` to `storage/config.php` (or set
  `XEPRESS_THEME_CODE=0`) and theme code can't be changed from the admin at all; customizing, layouts and switching
  themes still work. It isn't an admin setting on purpose: someone in the admin can't turn it back on.
- **A log of every change.** Admin → Tools lists theme files saved, added and deleted (with fingerprints of the file
  before and after), themes submitted, copied, deleted and activated, and every password confirmation, failed ones
  included, with the address they came from. Each theme's editor shows its own history.
- A theme that doesn't compile never replaces the working one, and the compiler only writes inside `build/themes/`.

Plugins are PHP, and get the same protection plus more: installing or switching one on needs your password, a
server can forbid them (`'plugin_code' => false`), installed plugins whose files change are flagged, a failing plugin
is switched off, and **safe mode** (`'safe_mode' => true` in `storage/config.php`) loads none.
[docs/PLUGINS.md](docs/PLUGINS.md) explains the security model.

## How it's built

```
public/index.php          the only PHP file the web server runs
src/                      the application: routing, controllers, repositories, security
  Theme/                  the theme engine: themes, their settings and layouts, blocks, packages (.zip)
  Database/Schema*.php    the database's baseline + patches (see database/README.md)
  Console/Commands.php    the commands behind bin/xepress and Admin → Tools
  Content/Content*.php    content as data: import (ContentImport), export, packages; Markdown.php (docs/CONTENT.md)
database/                 the schema: baseline.sql, migrations/ (patches since), archive/
views/pages/              admin and installer pages (compiled into build/)
views/components/         admin components built from phpxe's Bulma components
views/site/               the public pages: one line each, the theme draws them
views/site-components/    what every theme can use: <region> and <block>
themes/default/           the default theme; its README is the guide to making themes
themes/broadsheet/        a newspaper-style theme
themes/reference/         a documentation theme (contents tree, outline, notes)
plugins/world-clock/      an example plugin (src/ PHP, components/, admin/, assets/)
plugins/ads/              ads: spots, own ads with counts, network code (its own database, admin forms)
content/                  content packs the installer offers (content/<name>/content.json); xepress-guide = the full guide
src/Sites/                sub-sites: making them (sub/<name>/), the accounts they share with the main site
src/Deploy/               bin/deploy: the package of a commit, the FTP/folder targets, the incremental upload
src/Update/               updating a site from the admin: release signatures (Ed25519), the release feed, installing
src/Plugin/               the plugin system: loading, the API plugins get, packages, the HTTP client
storage/                  created by the installer: database, config, backups/, themes/ (never web-readable)
public/uploads/           media library files, by year/month (PHP is disabled here)
public/assets/            the admin's CSS and scripts; vendor/ = Jodit (article editor) and CodeMirror (theme editor), MIT
build/                    compiled phpxe output: the admin, and build/themes/<theme> for each theme
```

A request goes: `public/index.php` → `App` (router) → a controller loads data → the site's pages render from the
active theme's own build (`build/themes/<theme>/home.php`), with the theme's settings and layout as variables.

The public pages are deliberately thin. `views/site/home.html` is just:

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

After changing anything in `views/` or `themes/` by hand, run `php bin/xepress build` (or `composer build`).

### Making a theme

The easiest way: in **Appearance**, make a copy of a theme and edit it in the browser. Or write one from scratch and
submit it as a `.zip` in **Plugins**. [themes/default/README.md](themes/default/README.md) is the full guide:
`theme.json` (regions, default layout, settings and their types), the templates' variables, blocks, and overrides.

## Development

```bash
composer test
```

The tests run the real application in-process: routing, compiled views, SQLite in a temp folder. They cover
installation, signing in, CSRF, drafts, publishing, scheduling, slugs, editing, deleting, settings, pagination,
HTML sanitizing, uploads (including disguised and SVG files being refused), the media library and cover images,
themes (customizing, layouts, editing, broken templates, copies, previews, assets), theme `.zip` submissions
(including PHP and other files being refused), Tools, and the database schema (fresh installs, adopting 0.1
databases, catching up through the archive, cutting a baseline).

### Making a release

Releases are what sites install from Admin → Tools → Updates. GitHub builds them: pushing a version tag runs
`.github/workflows/release.yml`, which runs the tests, builds the package, signs it with the repository secret
`XEPRESS_RELEASE_KEY` and publishes the GitHub release. Nothing about a release lives on your computer, so you can
make one from any machine you develop on:

```bash
php bin/deploy version 0.2.0
```

```bash
git push origin HEAD v0.2.0
```

`version` sets `Config::VERSION` (`src/Config.php`), commits it and tags `v0.2.0` (it refuses with uncommitted
changes, or a version that isn't newer). A few minutes after the push the release is on GitHub (the Actions tab shows
how it went), and sites offer it within half a day, or at once with **Check now**. A version with a dash (`0.3.0-beta.1`)
becomes a pre-release, which sites don't offer.

**A private repository**: GitHub hides its releases from anyone not signed in, so sites see "No release found" until
they have an access token. Make a fine-grained token (GitHub → Settings → Developer settings → Personal access tokens →
Fine-grained tokens: only the xepress repository, *Contents: Read-only*) and paste it in Admin → Tools → Updates →
Private repository (it goes into `storage/config.php` as `update_token`, or set `XEPRESS_UPDATE_TOKEN` on the server).
The token is only ever sent to api.github.com, never to the storage server GitHub sends downloads from. PHP's sodium
extension isn't needed: `paragonie/sodium_compat` checks signatures where it's missing.

**Once, ever (not per computer): the signing key.** On any computer:

```bash
php bin/deploy release-key
```

```bash
gh secret set XEPRESS_RELEASE_KEY < ~/.xepress/release-signing.key
```

The first adds the key's public half to `src/Update/ReleaseKeys.php` (commit and push it), the second gives the secret
half to GitHub (or paste the file's one line in the repository's Settings → Secrets and variables → Actions →
*New repository secret*). Keep a copy of that line in your password manager, then delete the file: no computer needs
it after that. On another computer `release-key` just says it's already set up. Sites only accept releases signed with
a key they already list, so if the key is ever lost or leaked, `release-key --another` makes a new one and sites must be
updated by hand once (with `bin/deploy` or a .zip) to a version that lists it.

`php bin/deploy release 0.2.0` is the step GitHub runs; you can run it yourself (with `XEPRESS_RELEASE_KEY` set) to
build the signed .zip into `dist/` locally.

#### What lives where

| Thing | Where | On a new computer |
|---|---|---|
| The code | GitHub | `git clone`, `composer install` |
| Release signing key | GitHub secret + your password manager | nothing |
| Releases | GitHub releases, built by Actions | nothing |
| `deploy.json` (FTP targets) | each computer, git-ignored; no passwords in it | `php bin/deploy init` (only to put a *new* site on a host, or update one that can't update itself) |
| Sites' data | each site's `storage/` and `public/uploads/` | nothing |

### Changing the database

The schema lives in `database/` as a baseline plus patches, the same system as Mirage Board and Yellow Brick. Every
structural change is a new patch (`php bin/xepress schema new "what"`, fill it in, `php bin/xepress schema check`),
and right before merging to `main` the patches are cut into a new baseline (`php bin/xepress schema cut`).
[database/README.md](database/README.md) explains the workflow.

To develop against a local phpxe checkout next to this one:

```bash
COMPOSER=composer.local.json composer install
```

`composer.local.json` is git-ignored; copy `composer.json`, then replace the repository with
`{ "type": "path", "url": "../phpxe" }` and require `"acidtumbleweed/phpxe": "*@dev"`.

## Roadmap

- MySQL support (the SQL is already portable; only the connection needs configuring)
- Tags, RSS feed
- Image captions
- A shared directory to find themes and plugins

## License

MIT
