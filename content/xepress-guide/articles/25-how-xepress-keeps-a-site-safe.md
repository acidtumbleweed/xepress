Security in xepress isn't a feature you switch on. It's the way each part is built, so that the safe thing happens without anyone having to remember it. This article goes through the protections layer by layer: what each one guards against, how it works, and what (if anything) you need to do. It ends with a checklist for a public server.

## Everything printed is escaped

The most common hole in websites is printing something a person typed (a title, a name, a search) straight into a page, where a `<script>` in it would run. In xepress, every value a template prints is **HTML-escaped by the compiler**, by default, everywhere: in the admin, in themes, in plugins' components. A title such as `<script>alert(1)</script>` appears as exactly that text.

The only HTML printed as HTML is HTML that has already been cleaned: article and page bodies, and rich-text settings. That's the next layer.

## Every article is cleaned on save

Article and page bodies, rich-text blocks and settings, and imported content all pass through an **allowlist sanitizer** before they're stored. Ordinary markup survives: paragraphs, headings, lists, tables, links, images, figures, quotes, code. Everything else is removed: scripts, event handlers like `onclick`, forms, `javascript:` links, `<iframe>`s except YouTube and Vimeo players, and inline styles beyond the formatting properties the editor uses. Links get `rel="noopener noreferrer"`.

Because cleaning happens on the way **in**, what's in the database is already safe, whoever or whatever wrote it: you, the editor, a paste from a web page, a content file or a script.

## Every form is protected

Each form in the admin carries a **CSRF token**, a secret tied to your session. A form posted from another site (a booby-trapped page that tries to make your browser delete an article) doesn't have it, and xepress refuses the request before doing anything. Plugin admin pages get the same check, before the plugin's code runs.

The admin's pages also tell browsers never to show them inside another site's frame (which stops click-tricking) and never to cache them.

## Sessions and passwords

- Passwords are stored with PHP's `password_hash`. The database holds a one-way hash, never the password.
- Signing in gives you a **new session id**, so a session id planted before you signed in is useless afterwards.
- The session cookie is **HTTP-only** (scripts can't read it), **SameSite=Lax** (other sites can't use it for form posts), marked **secure** on HTTPS, and lasts until the browser closes.
- Every failed sign-in, and every failed password confirmation, is answered **slowly on purpose**, so guessing by machine is impractical.

## Uploads are data, never code

- A file's type is decided by **its contents**, not its name, and only the library's types are accepted (images, PDFs, office documents, audio, video, ZIP and text).
- Each saved file gets the extension of its real type, and a random part in its name.
- `public/uploads/` has its own `.htaccess` that switches PHP off there and refuses scripts, HTML and SVG outright: a **second line of defence**, in case anything ever lands there another way.
- The site sends `X-Content-Type-Options: nosniff`, so browsers don't second-guess a file's type.

## Code changes need more than a session

Themes contain templates and scripts that run in visitors' browsers, and plugins run PHP on your server. So adding or changing either asks for more than being signed in. This is xepress's **code gate**:

1. **The server must allow it.** In `storage/config.php`, `'theme_code' => false` switches off every change to theme code from the admin, and `'plugin_code' => false` switches off installing and enabling plugins. These are lines in a file on the server, never settings in the admin, so someone with a stolen session can't turn them back on.
2. **You must confirm your password** within the last fifteen minutes. Signing in counts, and so does a password typed into the same form.
3. **It's logged**: every change, with fingerprints, the time and the address it came from, failed confirmations included. See [Tools and the command line](article:tools-and-commands).

Changing data (customizing a theme, arranging its layout, activating it, writing articles) doesn't need the gate. It can't add code.

## Templates can't run code

Themes are compiled by [phpxe: the compiler underneath](article:phpxe-the-template-compiler), which **refuses `<?php`** in a template and escapes everything it prints. A theme can arrange what xepress hands it and style it however it likes, but it can't read files, query the database or reach your password. Every value an owner enters for a theme (settings, layouts, blocks) is checked against its declared type, and links go through a safe-URL check that refuses `javascript:` and its relatives.

## Uploaded themes and plugins are checked at the door

A theme `.zip` is read **entry by entry**: only `theme.json`, a README, a LICENSE, `components/`, `overrides/` and `assets/` with ordinary web files are accepted. Any PHP, `.htaccess`, hidden file or path that tries to climb out of its folder means the whole `.zip` is refused. Then it must **build** before it's added.

A plugin `.zip` is read the same way, with plugin files allowed (PHP among them) and `.htaccess`, `.phar` and hidden files refused. It's installed **switched off**, and switching it on loads its code first and refuses it if it fails. An installed plugin whose files later change is flagged.

## Plugins get a contract, not the keys

Everything a plugin may do goes through one object, the plugin API, and nothing sensitive is in it: no database connection, no sessions, no passwords or hashes, no configuration, no writing xepress's own files. A plugin sees the signed-in owner as a name and an email. If a plugin fails, it's switched off and the page carries on. **Safe mode** (`'safe_mode' => true`, or `XEPRESS_SAFE_MODE=1`) loads none. See [What plugins are and what they can do](article:what-plugins-do).

## Private files stay private

`storage/` (the database, the configuration, backups) lives **outside the folder the web server publishes**. The top-level `.htaccess` sends every request into `public/` and refuses the rest, so even a misconfigured server doesn't serve `storage/`, `src/` or `vendor/`. The database file's name also has a random part.

## Errors don't leak

Unexpected errors are written to the server's log, and visitors see a plain "Something went wrong". Details appear on screen only when debug mode is switched on in `storage/config.php`, which belongs on your laptop, never on a public server.

## A checklist for a public server

- **HTTPS**, with a real certificate.
- A **strong, unique password**, at least ten characters.
- The web server's **document root** set to `public/`, or `AllowOverride All` so the `.htaccess` files work.
- Only `storage/`, `public/uploads/`, `public/plugins/` and `build/` **writable** by the web server.
- **Debug off**.
- Decide on the **code gate**: `'theme_code' => false` and `'plugin_code' => false` if nobody should change code from the browser.
- **Backups** of `storage/` and `public/uploads/`, kept off the server. See [Updates, backups and moving a site](article:updates-backups-and-moving).
- **Update** regularly.
- Glance at the **admin log** now and then.

Next chapter: [Under the hood](category:xepress-inside), starting with [How xepress works: one request, start to finish](article:how-a-request-works).
