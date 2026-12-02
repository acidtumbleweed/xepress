# Making xepress plugins

A plugin adds to xepress: **components** owners place in articles, pages and theme regions, its own **admin pages**
and **settings**, **public addresses** (APIs, webhooks), **scripts and styles** for the site and the editor, and
**filters** that change what xepress shows. Plugins are PHP, so they can talk to other services (a shop, a payment
provider, Scryfall...) and do real work.

Two plugins ship with xepress as worked examples; switch them on in Admin → Plugins:
- `plugins/world-clock`: a component, settings, an admin page, a script that keeps the clocks ticking.
- `plugins/magic-cards`: Magic: The Gathering from Scryfall: an API with caching, two components (a card, a
  decklist), public routes, an editor toolbar button, a content filter (`[[Card name]]`), hover pictures on the site.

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
    "autoload": { "Vendor\\MyPlugin\\": "src/" }
}
```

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

Owners install a plugin as a `.zip` (the folder, or its contents) in **Admin → Plugins**, then switch it on. Plugins
that ship with xepress live in `plugins/`; installed ones in `storage/plugins/`.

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
reach them without signing in: check `$api->User()` for owner-only things, and verify signatures on webhooks.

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

### The rest

- `$api->Url('/')`, `$api->AssetUrl('x.png')`, `$api->AdminUrl('settings')`: addresses.
- `$api->User()`: the signed-in owner's name and email, or null.
- `$api->Rebuild()`: recompile the themes and the plugin's admin pages (the admin compiler), e.g. after writing
  templates. Switching a plugin on does it for you.
- `$api->Log('…')`: the server's error log, marked with the plugin's id.

## Security

Plugins run PHP on the owner's server, and that can't be fenced in from inside PHP: a plugin could read any file the
web server can. xepress's answer has three parts.

**1. A contract: everything a plugin needs is in `$api`, and nothing sensitive is.** It hands out no database
connection, no sessions, no passwords or hashes, no configuration or keys, and no way to write xepress's own files or
recompile anything but the themes and the plugin's own pages. Signed-in owners appear as a name and an email. Values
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

- A plugin's own database tables (patches applied with the plugin, like xepress's own `database/`).
- Pages made by plugins (a shop, a gallery) and blocks inside pages.
- A shared directory to find plugins and themes, with authors' signatures.
