If you know a little PHP, you can teach xepress new tricks. This article builds a small plugin from an empty folder: a **quote** component that shows a pull quote with an attribution, with a setting for its style. Along the way it covers the plugin's manifest, its main class, components and their templates, settings, admin pages, public addresses, calling other services, and the rules every plugin should follow. The complete reference is `docs/PLUGINS.md` in the repository.

## The folder

```
pull-quote/
  plugin.json        what the plugin is, and where its code lives
  src/
    PullQuote.php    the main class
  components/
    quote.html       how the quote is drawn (a phpxe template)
  assets/
    quote.css        its styles
  README.md
```

The folder's name is the plugin's id. Bundled plugins live in `plugins/`, and installed ones in `storage/plugins/`. While developing, put yours in `storage/plugins/pull-quote/` and switch it on in **Admin → Plugins**.

## plugin.json

```json
{
    "name": "Pull quote",
    "version": "1.0.0",
    "author": "You",
    "description": "A pull quote with an attribution, for articles and theme regions.",
    "main": "Example\\PullQuote\\PullQuote",
    "autoload": { "Example\\PullQuote\\": "src/" }
}
```

`main` is the class xepress starts, and `autoload` tells it where to find your classes (PSR-4: the namespace maps to the folder).

## The main class

```php
<?php

namespace Example\PullQuote;

use Xepress\Plugin\Api;
use Xepress\Plugin\Plugin;

final class PullQuote implements Plugin
{
    public function Register(Api $api): void
    {
        $api->Settings([
            ['key' => 'style', 'label' => 'Look', 'type' => 'select',
             'options' => ['rule' => 'A rule on the left', 'marks' => 'Big quotation marks']],
        ]);

        $api->Component('quote', 'Pull quote', [
            ['key' => 'text', 'label' => 'Quote', 'type' => 'textarea'],
            ['key' => 'who', 'label' => 'Who said it', 'type' => 'text'],
            ['key' => 'link', 'label' => 'Source link', 'type' => 'url'],
        ], fn(array $values, Api $api) => ['style' => $api->Setting('style')],
           'A quotation set apart from the text.', '❝');

        $api->SiteAsset('quote.css');
        $api->EditorAsset('quote.css');
    }
}
```

`Register()` runs on every request while the plugin is on. It should only **declare** what the plugin adds, and do it quickly. Slow work belongs in the callbacks, which run only when needed.

- **`Settings()`** gives the plugin a settings page, with fields of the same types as theme settings. `Setting('style')` reads the owner's choice, or the default.
- **`Component()`** declares a component: its key, its name, its fields, an optional **data callback** returning extra values for the template, a description and an icon. The owner's values are checked against the fields before your callback or template sees them.
- **`SiteAsset()`** adds a file from `assets/` to every page of the site, and **`EditorAsset()`** adds it to the editor, so the component looks the same while writing.

## The template

```html
<!-- components/quote.html -->
<blockquote class="pq pq-{style}">
    <p class="pq-text">{text}</p>
    <if cond="{who}">
        <footer class="pq-who">
            <if cond="{link}"><a href="{link}">{who}</a><else />{who}</if>
        </footer>
    </if>
</blockquote>
```

It gets each field's value, whatever the callback returned, `{id}` (unique on the page) and `{plugin[assets]}`. Everything printed is escaped, so a quote containing `<script>` is shown as text. The template is compiled into every theme's build when the plugin is switched on, so it costs no more to draw than the theme's own parts.

### Fill the width you're given

xepress places components itself: on their own line, floated, side by side, at ¼ to full width. So keep your outer element free of margins and floats, and let it fill its box:

```css
.pq { margin: 0; padding: .5rem 1rem; font-size: 1.25em; }
.pq-rule { border-left: 4px solid currentColor; }
.pq-marks .pq-text::before { content: "“"; font-size: 2.5em; line-height: 0; vertical-align: -.4em; }
.pq-who { font-size: .8em; opacity: .75; margin-top: .5rem; }
```

## Try it

Switch the plugin on (it asks for your password), open an article, press the puzzle-piece button, choose **Pull quote**, fill it in and insert it. It's drawn in the editor from your template. Float it right at ⅓ wide and save. Change **Look** in the plugin's settings and reload the article.

## Going further

### An admin page

```php
$api->AdminPage('Quotes', 'index', fn($request, Api $api) => ['count' => $api->Get('count', 0)]);
```

`admin/index.html` is a phpxe template that uses the admin's own components, so it looks like part of xepress:

```html
<admin-layout title="Quotes">
    <bulma-title size="3">Quotes</bulma-title>
    <p>Quotes shown so far: {count}</p>
</admin-layout>
```

Only the signed-in owner reaches it, and forms posted to it are checked for the CSRF token before your code runs.

### Storage

`$api->Set('key', $value)` and `$api->Get('key', $default)` keep anything JSON-shaped for the plugin. There's no database access, by design.

### Public addresses

```php
$api->Route('GET', '/random', fn($request, array $params, Api $api) => ['quote' => '…']);
```

It answers at `/p/pull-quote/random`. Return an array (sent as JSON), a string (HTML) or a response. Visitors reach routes **without signing in**, so check `$api->User()` for owner-only things, and verify signatures on webhooks.

### Calling other services

```php
$r = $api->Http()->Get('https://api.example.com/quote-of-the-day', ['cache' => 3600]);
if ($r['ok']) { $quote = $r['json']['text']; }
```

The HTTP client never throws: every call returns `ok`, `status`, `body`, `json`, `headers`, `error` and `cached`. With `cache`, answers are kept for that many seconds. Use it: it keeps your site fast and other people's APIs happy.

### Editor buttons and filters

An editor script can add toolbar buttons with `window.xepressEditor.addButton({...})`. A **filter** changes HTML on its way out: `$api->Filter('content', fn($html, $context) => …)` for article and page bodies, and `$api->Filter('head', …)` for every page's `<head>`. [World Clock and Magic: The Gathering](article:the-bundled-plugins) use both.

## The rules

1. **Stay inside the API.** Everything a plugin needs is in `$api`, and nothing sensitive is: no database, sessions, passwords or configuration. Don't reach around it. A plugin that reads `storage/config.php` or the users table breaks the trust owners place in plugins.
2. **Be quick in `Register()`.** It runs on every page.
3. **Fail quietly.** A failing component draws nothing, and a plugin that throws in `Register()` is switched off. Don't count on either: handle errors from other services and show something sensible.
4. **Cache other people's data.**
5. **Escape what you build.** Templates escape for you. If you build markup in PHP, escape what came from outside, then return it with `$api->Html($markup)`.
6. **Write tests.** The bundled plugins' tests replace the network with a fake (`Http::$transport`), so they run offline.

## Sharing it

Zip the folder (or its contents) and share the `.zip`. Owners add it with **Install a plugin**: it's read entry by entry, checked for allowed kinds of file, installed switched off, and logged with its fingerprint.

Next chapter: [Content as data](category:xepress-content), starting with [Importing and exporting content](article:importing-and-exporting-content).
