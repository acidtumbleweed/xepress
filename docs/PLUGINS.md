# Making xepress plugins

A plugin adds to xepress: **components** owners place in articles, pages and theme regions, its own **admin pages**
and **settings**, **public addresses** (APIs, webhooks), **scripts and styles** for the site and the editor, and
**filters** that change what xepress shows. Plugins are PHP, so they can talk to other services (a shop, a payment
provider, Scryfall...) and do real work.

Two plugins ship with xepress as worked examples; switch them on in Admin → Plugins:
- `plugins/world-clock`: a component, settings, an admin page, a script that keeps the clocks ticking.
- `plugins/ads`: its own database, a component, content and head filters, a public address (counted clicks), admin
  pages with forms and the media picker, and owner-entered code through `$api->CheckCode`.
- [acidtumbleweed/xepress-highlight](https://github.com/acidtumbleweed/xepress-highlight) (in the official
  marketplace): an editor toolbar button with a dialog and a live preview from a route of its own, and a content filter
  that redraws what's stored (code blocks) on the way out, leaving the stored HTML plain.
- [acidtumbleweed/xepress-mtg](https://github.com/acidtumbleweed/xepress-mtg) (installed separately): Magic: The
  Gathering from Scryfall: an API with caching, two components (a card, a decklist), public routes, an editor toolbar
  button, a content filter (`[[Card name]]`), hover pictures on the site. A plugin in a repository of its own, with its
  tests run inside an xepress checkout.

## A plugin

```
my-plugin/                 the folder name is the plugin's id (lower-case letters, digits, dashes)
  plugin.json
  src/                     PHP, autoloaded (PSR-4) as plugin.json says
    MyPlugin.php           the main class
  components/              phpxe templates: a component "card" is components/card.html (<my-plugin-card>)
  admin/                   phpxe templates of its admin pages (use <admin-layout> and the Bulma components)
  assets/                  CSS, scripts, images, fonts: served at /plugin/<id>/<version>/<file>
  README.md
```

```json
{
    "name": "My Plugin",
    "version": "1.0.0",
    "author": "You",
    "homepage": "https://example.com",
    "description": "What it does, in a sentence or two.",
    "main": "Vendor\\MyPlugin\\MyPlugin",
    "autoload": { "Vendor\\MyPlugin\\": "src/" },
    "requires": { "xepress": ">=0.3.0", "php": ">=8.2" }
}
```

**`version`** is the plugin's own version (`1.2.0`; a suffix like `1.3.0-beta` marks a test version). **`requires`**
says what it needs to run: xepress and PHP versions, each a range. A site that doesn't fit refuses to install or
switch it on, saying why, and if a site stops fitting (an older PHP, a major xepress update) the plugin is switched
off with the reason instead of failing. Say what you test against: it saves owners from errors you already know of.

| Range | Means |
|---|---|
| `>=0.3.0` (or just `0.3`) | this or newer |
| `>0.2.0`, `<1.0`, `<=1.4`, `=0.3.1` | newer than, older than, up to, exactly |
| `^0.3` / `^1.2` | 0.3.x only / 1.2 or newer below 2.0 |
| `>=0.3 <1.0` | both (a comma works too) |
| `^1.0 \|\| ^2.0` | either |

Versions compare number by number (`0.3` = `0.3.0`); `0.3.0-beta` comes before `0.3.0`.

```php
<?php

namespace Vendor\MyPlugin;

use Xepress\Plugin\Api;
use Xepress\Plugin\Plugin;

final class MyPlugin implements Plugin
{
    public function Register(Api $api): void
    {
        // Runs on every request while the plugin is on: say what the plugin adds. Keep it quick.
    }
}
```

Owners install a plugin as a `.zip` (the folder, or its contents) in **Admin → Plugins**, or from a marketplace in
**Admin → Plugins → Find plugins** (below), then switch it on. Plugins that ship with xepress live in `plugins/`;
installed ones in `storage/plugins/`.

## Marketplaces

Anyone can host a marketplace: a list of plugins at an https:// address. Every site starts with the **official
marketplace** (`marketplace/` in xepress's repository: the forums, code highlighting, Magic cards; its README says how to publish a
version there); owners can remove it and add it back. Owners add the marketplaces they trust in
**Admin → Plugins → Find plugins** (up to 20), search them, and install a plugin or update it in one click. The
Plugins page says when a newer version is out (from what the marketplaces said last time; they're asked again every
few hours, or with *Check again*).

- **What's offered**: each plugin's newest **stable** version that runs on that site (its `requires`). Test versions
  (`"stable": false`, or a version with a suffix) aren't offered. When the newest needs a newer xepress or PHP, the
  page says so and offers the newest one that fits.
- **Safety**: the download must match the `sha256` the list gives, must be the plugin the listing names, and is then
  installed exactly like an uploaded .zip: the same file checks, the owner's password, the admin log
  (`plugin.install`; adding and removing marketplaces is `plugin.source`). A marketplace can't push anything: nothing
  is installed or updated until the owner clicks. Only add marketplaces you trust; they offer code that runs on your
  server.

### Hosting one

Put your plugin .zips in a folder and run

```bash
php bin/xepress plugin market path/to/folder --name="Acme plugins"
```

It writes `plugins.json` there: every zip's name, version, `requires` and sha256. Upload the folder anywhere that
serves https (GitHub Pages, a release's files, any web host) and give people the address of its `plugins.json`. For a
new version, add its .zip and run it again: what you wrote by hand in `plugins.json` (notes, `"stable": false`,
`homepage`) stays. The format, if you'd rather write it yourself:

```json
{
    "xepress-plugins": 1,
    "name": "Acme plugins",
    "homepage": "https://acme.example/plugins/",
    "plugins": [
        {
            "slug": "boards",
            "name": "Boards",
            "description": "A forum.",
            "author": "Acme",
            "homepage": "https://github.com/acme/boards",
            "versions": [
                { "version": "1.1.0", "stable": true, "requires": { "xepress": ">=0.3.0" },
                  "download": "boards-1.1.0.zip", "sha256": "…64 hex digits…",
                  "released": "2026-12-01", "notes": "What's new, in a sentence." }
            ]
        }
    ]
}
```

`download` is an https:// address, or a path next to the list (`boards-1.1.0.zip`) or from its site's root
(`/files/boards-1.1.0.zip`). Listings that are incomplete (no name, a slug that isn't lower-case letters, digits and
dashes, no version with a download and a sha256) are left out, and the page counts them.

## What `$api` offers

### Components

```php
$api->Component('clock', 'World clock', [
    ['key' => 'zone', 'label' => 'Time zone', 'type' => 'select', 'options' => $zones, 'default' => 'UTC'],
    ['key' => 'label', 'label' => 'Label', 'type' => 'text'],
    ['key' => 'seconds', 'label' => 'Show seconds', 'type' => 'toggle'],
], fn(array $values, Api $api) => ['time' => ..., 'city' => ...],   // extra variables for the template
   'The time anywhere in the world.', '🕑');
```

- Owners put it **in an article or a page** with the editor's 🧩 **Component** button (as many as they like, each with
  its own values; double-click one to change it), and **in any theme region** under Appearance → Layout.
- **The editor draws it for real**, from your template, as the site will (so load your component's CSS with
  `EditorAsset` as well as `SiteAsset`). Clicking one gives the owner its toolbar: **where it sits** (its own line,
  centred, left or right with the text around it, or side by side with the next one), **how wide** (its own width,
  ¼, ⅓, ½, ⅔, full: of the text column), move up/down, add another next to it, change, remove. xepress does the
  placing (public/assets/components.css), so your component should simply fill the width it's given: no outer
  margins, no floats of its own. `:is(.xp-component, figure.xp-embed):not(.xp-width-auto) .my-thing` targets it when
  the owner chose a width.
- The fields are the same as theme settings (`text`, `textarea`, `html`, `url`, `links`, `color`, `select`,
  `toggle`, `number`, `image`, `font`: see themes/default/README.md; themes' `categories` type isn't open to plugins). Whatever an owner enters is checked against
  them before your template sees it.
- `components/clock.html` draws it, with each field's value (`{zone}`), whatever your callback returns (`{time}`),
  `{id}` (unique on the page) and `{plugin[assets]}`. It's compiled into every theme's build by the admin compiler, so
  it's as fast as the theme itself.
- In the text, a component is stored as an empty placeholder (`<figure class="xp-embed xp-place-left xp-width-33"
  data-embed="my-plugin/clock" data-config="…"></figure>`). Switch the plugin off and the components disappear from
  the site; the articles keep their places for them, so switching it back on brings them back.
- Values are escaped in templates. To print markup you built (mana symbols, say), escape what came from outside
  yourself and return `$api->Html($markup)` from your data callback.

### Settings and storage

```php
$api->Settings([
    ['key' => 'hour12', 'label' => 'Use a 12-hour clock', 'type' => 'toggle'],
]);
$api->Setting('hour12');          // the owner's value (or the default)

$api->Set('last-sync', time());   // anything JSON, kept for the plugin
$api->Get('last-sync', 0);
```

Settings get a page of their own: Admin → Plugins → (plugin) → Settings.

### Admin pages

```php
$api->AdminPage('World Clock', 'index', function (Request $request, Api $api) {
    return ['clocks' => ...];      // variables for admin/index.html (or return a Response)
});
$api->AdminPage('Import', 'import', fn($request, $api) => [...], 'import');   // /admin/plugins/<id>/import
```

`admin/index.html` is a phpxe template compiled with the admin's own components:

```html
<admin-layout title="World Clock">
    <bulma-title size="3">World Clock</bulma-title>
    <form method="post"><csrf-field /> … </form>
    <my-plugin-card … />
</admin-layout>
```

It also gets `{plugin[name]}`, `{plugin[assets]}`, `{plugin[settingsUrl]}`. Only the signed-in owner reaches it, and
POSTs are checked for the CSRF token before your handler runs.

### Public addresses (APIs, webhooks, shops)

```php
$api->Route('GET', '/card/{name}', fn(Request $request, array $params, Api $api) => ['name' => $params['name']]);
$api->Route('POST', '/webhook', function ($request, $params, $api) { ... });
```

They answer at `/p/<id>/card/black-lotus`. Return an array (sent as JSON), a string (HTML) or a `Response`. Visitors
reach them without signing in, and anyone can make an account: check `$api->Can('site')` (or another permission from
`src/Security/Roles.php`) for staff-only things, and verify signatures on webhooks.

### Pages of your own (a forum, a shop, a gallery)

A route can answer with a whole page drawn **inside the site's theme**, with its header, menu and footer, like the
site's own pages:

```php
$api->Route('GET', '/', fn($request, $params, $api) => $api->Page('Community', 'index', ['forums' => $forums],
    ['description' => 'Talk about anything', 'parent' => ['Home', $api->Url('/')]]));
$api->Route('GET', '/topic/{id}', function ($request, $params, $api) {
    $topic = ...;
    return $topic === null ? $api->NotFound() : $api->Page($topic['title'], 'topic', ['topic' => $topic]);
});
```

- The body is `components/<view>.html` from your plugin (`components/index.html` above), a phpxe template compiled into
  every theme with your other components, given your variables plus `{plugin[assets]}`. Load its CSS with `SiteAsset`.
- Options: `description` (the lead line under the title, and the page's description for search engines), `parent`
  (`[name, url]`: the small link above the title), `status` (e.g. 403), `manage` (where staff's "Edit this page"
  link goes; your main admin page by default).
- `$api->NotFound()` is the site's own "not found" page.

**An address of its own.** Routes always answer at `/p/<slug>/...`. A plugin can also claim a top-level address the
owner chooses, usually from a setting:

```php
$api->Settings([['key' => 'address', 'label' => 'Address', 'type' => 'text', 'default' => 'forum']]);
$problem = $api->Address((string)$api->Setting('address'));   // null = /forum and /forum/... now reach your routes
$api->Link('/topic/12');                                      // "/forum/topic/12" (or "/p/<slug>/topic/12")
```

Use `Link()` for every address of yours, so links follow the owner's choice. `Address()` refuses names xepress uses
(admin, article, category, author, p …), one another plugin took, and one a page already has (it returns why: show
it in your admin page); once you have it, new pages can't take it.

**Forms on your pages.** Put `$api->CsrfToken()` in a hidden field named `_token` (or send it with a `fetch()`), and
check `$api->CsrfValid($request)` before changing anything on a POST. Send visitors to `$api->SignInUrl()` (they come
back to the page they were on).

**What members write.** `$api->Markdown($text, $images)` turns what someone typed (Markdown, line breaks kept) into
HTML that's safe to print with `{...}` (it returns `Html`): no scripts, styles, frames or components, links marked
`rel="nofollow ugc"`, headings no bigger than h3. `$images`: `'all'` (any http(s) picture), `'local'` (only the site's
own uploads: nothing loaded from other servers) or `'none'` (pictures become links).

**Members' pictures.** `$api->StoreImage($request->files[0])` saves an uploaded picture for your plugin (JPEG, PNG,
GIF, WebP or AVIF, read from the file itself; at most `$maxBytes`; made smaller when wider than `$maxWidth`) in
`uploads/plugins/<slug>/`, counted in the site's storage limit. It returns `name` (keep it), `url`, `width`, `height`,
`bytes`, or throws a `PluginException` whose message is for the person. `$api->ImageUrl($name)` is its address again,
`$api->RemoveImage($name)` removes it (when the post goes, say).

**Roles to choose from.** `$api->Roles()` is the site's roles, highest first (`slug => [name, rank]`, `member` = no
role), for settings like "who may post here"; `$api->Rank($role)` compares them. A profile's `role` says whose is
whose.

**Opening your admin page to more people.** By default only people whose role has *Plugins* reach your admin pages.
`AdminPage(..., $allow)` lets others in too: `fn(Api $api) => in_array($api->User()['role'], $chosenRoles)`. Your
settings and switching the plugin on and off stay with Plugins. `$api->AdminMenu('Forum', 'Community')` puts a link
to it in the admin bar (groups: Content, Community, Analytics, Site) for whoever may open it.

### Other services

```php
$r = $api->Http()->Get('https://api.scryfall.com/cards/named?exact=Black%20Lotus', ['cache' => 86400]);
if ($r['ok']) { $card = $r['json']; }
$api->Http()->Post('https://shop.example/api/orders', ['id' => 1], ['headers' => ['Authorization' => 'Bearer …']]);
```

Every call returns `ok`, `status`, `body`, `json`, `headers`, `error`, `cached`, and never throws. With `cache`,
answers are kept on disk for that many seconds ("not found" ones for at most an hour; errors never): be kind to other
people's APIs. POSTs that only read (a search, a lookup of many things at once, like Scryfall's `/cards/collection`)
can be cached the same way, by address and body.

### Scripts, styles, the editor, filters

```php
$api->SiteAsset('clock.css');      // on every page of the site (in the theme's <head>)
$api->SiteAsset('clock.js');
$api->EditorAsset('cards.js');     // in the article and page editors
$api->Filter('content', fn(string $html, array $context) => ...);   // an article's or page's HTML before it's shown
$api->Filter('head', fn(string $html) => $html . '<meta …>');       // extra HTML in every page's <head>
```

An editor script can add toolbar buttons (it runs before the editor starts):

```js
window.xepressEditor.addButton({
    name: 'mtg-card', icon: '<svg viewBox="0 0 24 24">…</svg>', tooltip: 'Link a Magic card',
    exec: function (editor) { editor.s.insertHTML('<a class="mtg-card" href="https://scryfall.com/search?q=…">Black Lotus</a>'); }
});
window.xepressEditor.onReady(function (editor) { /* the Jodit editor, once it exists */ });
```

### People and your own database (a forum, a members' area...)

Anyone can make an account on an xepress site (when the owner allows it), and admins give people roles: owner, admin,
editor, author, contributor, or none (a *member*). A plugin can build on those accounts without ever touching them:

- `$api->User()`: the signed-in person's **public profile**, or null for visitors. Banned people are signed out, so
  they're null too.
- `$api->Users([3, 7, 12])`: public profiles by id (`id => profile`); deleted accounts are simply missing (show "a
  former member").
- `$api->UserBySlug('ada-lark')`: one profile by its address name, or null.
- `$api->Can($what)`: whether the signed-in person's role allows `$what`: a section (`site`, `plugins` …), a
  `kind.action` from the roles grid (`comments.update`, `people.ban`, `reports.update`, `pages.delete` …) or an older
  name (`articles.all`, `media.upload`, `comments.all`); the lists are `MATRIX`, `POWERS` and `CAN` in
  `src/Security/Roles.php`. Roles are the owner's to change (People → Roles), so ask about the power you need (a forum
  plugin's moderators: `comments.update` or `reports.update`) rather than a role's name. Anyone can sign up, so check
  before doing anything only staff should.

A profile is `id`, `name`, `slug`, `role` and `roleLabel`, `staff` (has any role), `banned`, `bio`, `website`,
`avatar` (a URL or null), `initials` (for a placeholder), `joined` (UTC) and `authorPage` (a URL for authors and up,
else null). **Never an email, a password hash or a session**: if your plugin needs to write to people, that will go
through xepress's mail (planned), not addresses handed to plugins.

**Your own database.** `$api->Database()` is a SQLite file of the plugin's own
(`storage/plugin-data/<plugin>.sqlite`), whatever database the site uses. It's kept when the plugin is switched off
and removed when it's deleted. Refer to people by their user id. Make tables with numbered steps, each run once:

```php
$db = $api->Database();
$db->Migrate([
    1 => 'CREATE TABLE boards (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
          CREATE TABLE posts (id INTEGER PRIMARY KEY, board_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
                              body TEXT NOT NULL, created_at TEXT NOT NULL)',
    2 => 'CREATE INDEX posts_board ON posts (board_id, created_at)',
]);
$id = $db->Insert('INSERT INTO posts (board_id, user_id, body, created_at) VALUES (?, ?, ?, ?)', [$board, $api->User()['id'], $body, gmdate('Y-m-d H:i:s')]);
$posts = $db->All('SELECT * FROM posts WHERE board_id = ? ORDER BY created_at', [$board]);
$people = $api->Users(array_column($posts, 'user_id'));
```

`All`, `One`, `Value`, `Run`, `Insert` and `Transaction(fn($db) => …)` take `?` parameters: never build SQL from
what people typed. It can't `ATTACH` other database files or change `PRAGMA` settings.

**Hearing about accounts.** `$api->On($event, $listener)`:

| Event | The listener gets | Do |
|---|---|---|
| `user.deleted` | `int $userId, ?int $heirId` | remove or anonymise what you kept about them |
| `user.banned` | `int $userId, ?string $until` (UTC, null = for good) | hide their posts, if you like |
| `user.unbanned` | `int $userId` | |
| `user.joined` | `int $userId` | a welcome, a default profile row |

A listener that throws is logged and skipped: it never stops the deletion or the ban.

**Letting people report your things.** A forum's posts can be reported like comments, without a system of your own:

```php
$api->Reportable('post', 'Forum post',
    // What one post is: title (a line), url (where it is), owner (whose: a user id or null). null = it's gone.
    function (string $id, Api $api) {
        $post = $api->Database()->One('SELECT * FROM posts WHERE id = ? AND hidden = 0', [(int)$id]);
        return $post === null ? null : ['title' => 'Post: ' . mb_substr($post['body'], 0, 60), 'url' => $api->Url("/p/forum/posts/$id"), 'owner' => (int)$post['user_id']];
    },
    // Buttons for moderators in Admin → Reports: key => [label, fn(string $id, Api $api)].
    ['hide' => ['Hide the post', fn(string $id, Api $api) => $api->Database()->Run('UPDATE posts SET hidden = 1 WHERE id = ?', [(int)$id])]]);

$link = $api->ReportUrl('post', (string)$id);           // the site's report form for it (asks visitors to sign in)
$sent = $api->Report('post', (string)$id, 'spam', '');  // or file one from your own form: false = not signed in,
                                                        // gone, their own, or too many reports lately
```

Reports are grouped by the thing in **Admin → Reports**, for people whose role has *reports* (moderators, editors);
they resolve (optionally with one of your actions) or dismiss them all at once. Reasons: `spam`, `abuse`, `hate`,
`sexual`, `illegal`, `false`, `other`. Events `report.created` (`int $reportId, string $kind, string $target`, kind =
"<plugin>/<type>" for yours) and `report.closed` (`string $kind, string $target, string $status, string $outcome`: resolved|dismissed, what they did).

### Images, code from owners, robots

- `$api->Media($id)`: an image from the media library by id (what an `image` field holds): `url`, `alt`, `width`,
  `height`, `thumb`, `medium`, `srcset`. Null when it isn't an image or was deleted. Admin pages can offer the media
  picker: a `<setting-field>` with an image field in a form carrying `data-library`, `data-upload` and `data-token`,
  plus `<media-picker />` and the admin's `appearance.js` (see plugins/ads/admin/edit.html).
- `$api->CheckCode($what)`: before saving HTML or JavaScript an owner typed that visitors' browsers will run (an ad
  network's code, an embed): the door theme code goes through. Null = go ahead; otherwise a message to show (the server
  forbids it with `'theme_code' => false`, or the password wasn't confirmed in the last 15 minutes: a `password` field
  in the same POST confirms it). `$api->CodeNeedsPassword()` says whether to put that field in the form.
- `$api->AdminLog($detail)`: a line in the admin log (Tools), as your plugin and the signed-in person. Log every
  change an owner makes.
- `$api->Robot()`: the request comes from a robot, a link preview or a prefetch, not a person; `$api->Previewing()`:
  the admin is drawing a preview. Don't count views then.

### The rest

- `$api->Url('/')`, `$api->AssetUrl('x.png')`, `$api->AdminUrl('settings')`: addresses.
- `$api->Rebuild()`: recompile the themes and the plugin's admin pages (the admin compiler), e.g. after writing
  templates. Switching a plugin on does it for you.
- `$api->Log('…')`: the server's error log, marked with the plugin's id.

## Security

Plugins run PHP on the owner's server, and that can't be fenced in from inside PHP: a plugin could read any file the
web server can. xepress's answer has three parts.

**1. A contract: everything a plugin needs is in `$api`, and nothing sensitive is.** It hands out no database
connection, no sessions, no passwords or hashes, no configuration or keys, and no way to write xepress's own files or
recompile anything but the themes and the plugin's own pages. People appear as public profiles (never emails), and
a plugin's tables live in a database file of its own. Values
owners enter go through the same checks as everywhere else; templates are compiled by phpxe (no PHP in them, all
output escaped). **Plugin authors: stay inside the API.** A plugin that reaches past it (reading `storage/config.php`,
querying the users table) won't be listed in a plugin directory.

**2. Guarded doors.**
- Installing or switching on a plugin needs the owner's password (in the last 15 minutes).
- A server can forbid both: `'plugin_code' => false` in `storage/config.php` (not an admin setting, so a stolen
  session can't turn it back on).
- Installing never runs anything; switching on loads the code first and refuses it if it doesn't load.
- `.zip` files are read entry by entry (nothing can land outside the plugin's folder) and only hold known kinds of
  files (PHP, templates, assets, data; no `.htaccess`, `.phar` or hidden files).
- Every install, switch, settings change and deletion goes into the admin log (Admin → Tools), with the `.zip`'s
  fingerprint; an installed plugin whose files later change is flagged on the Plugins page.

**3. Staying up.**
- A plugin that throws while registering is switched off, with the reason shown, and the page carries on.
- A component or filter that fails draws nothing instead of stopping the page.
- **Safe mode** loads no plugin at all: `'safe_mode' => true` in `storage/config.php` or `XEPRESS_SAFE_MODE=1`. The
  list of plugins that are on is a plain file, `storage/plugins.json`, editable on the server when the admin can't be
  reached.

## Plans

- Email from plugins (to a user id; xepress sends it, respecting each person's choices).
- Marketplaces: signed lists (authors' keys), themes in them too.
