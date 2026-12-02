Themes change how a site looks. **Plugins** change what it can do. A plugin can add new kinds of content to your writing (a clock, a playing card, a product, a map), its own pages in the admin, its own settings, public addresses for other services to call, and scripts and styles for the site and the editor. This article explains what plugins are, how to install and manage them, and how xepress keeps them from hurting your site.

## What a plugin can add

- **Components**: small pieces of content with their own settings, placed **in articles and pages** with the editor's 🧩 button and **in theme regions** as blocks. The bundled *World clock* is a component. See [Placing components in articles and pages](article:components-in-your-writing).
- **Settings**: a page of options under **Plugins → (the plugin) → Settings**, checked like theme settings.
- **Admin pages**: whole screens in the admin, built with the same components as xepress's own. The *Magic cards* plugin has one for searching cards.
- **Public addresses** under `/p/<plugin>/…`, which answer visitors, scripts or webhooks with JSON or HTML. Use them for a search box's suggestions, a payment provider's notifications, a small API.
- **Scripts and styles** on every page of the site, or in the editor. An editor script can add toolbar buttons.
- **Filters** that adjust what xepress shows, such as an article's HTML before it's displayed or extra tags in every page's `<head>`. *Magic cards* turns `[[Card name]]` in your text into a card link this way.
- **Things built on the site's accounts**, like a forum or a members' area: a plugin sees people's public profiles (never their email) and keeps its own data in a database of its own.
- **Calls to other services** through a built-in HTTP client with caching, so a plugin can show live data without slowing every page.

Plugins are written in PHP, so they can do real work. Two ship with xepress, described in [World Clock and Magic: The Gathering](article:the-bundled-plugins), and [Writing a plugin](article:writing-a-plugin) shows how to make your own.

## The Plugins page

**Plugins** lists every plugin on the site, with its name, version, author and description, and:

- **Switch on** or **Switch off**;
- **Settings**, if it has any;
- links to its **admin pages**;
- **Delete**, for plugins you installed (bundled ones stay, but can be switched off).

Below the list is **Install a plugin** (a `.zip`). A second tab, **Themes**, is where themes are shared: **Submit a theme** as a `.zip`, and a directory of every theme on the site with a download for each.

## Installing

Get a plugin as a `.zip` and choose **Install a plugin**. xepress:

1. reads the `.zip` entry by entry, so nothing can be written outside the plugin's own folder, and accepts only the kinds of file a plugin is made of (PHP, templates, styles, scripts, images, fonts, data). `.htaccess` files, `.phar` archives and hidden files are refused;
2. puts it in `storage/plugins/<id>/`, **switched off**. Installing never runs anything;
3. records the install in the admin log, with the `.zip`'s fingerprint.

Then switch it on. Switching on **loads the plugin's code first** and refuses it, with the reason, if it doesn't load. It also rebuilds every theme, so the plugin's components are compiled into them.

Both installing and switching on ask for your password if you haven't confirmed it in the last fifteen minutes. A plugin is code that runs on your server, so it gets the same care as theme code.

## Switching off and removing

Switching a plugin off takes effect at once. Its components disappear from the site, its pages and addresses stop answering, and its scripts are no longer loaded. **Your articles keep their places for its components**, so switching it back on brings them back exactly where they were.

Deleting an installed plugin removes its files and its compiled pages.

## When a plugin misbehaves

xepress is built to keep going:

- A plugin that fails while starting up is **switched off automatically**, with the reason shown on the Plugins page, and the page that was loading carries on.
- A component or filter that fails draws **nothing** in its place instead of breaking the page.
- An installed plugin whose files change after it was installed is **flagged** on the Plugins page. Plugins shouldn't change themselves, so it's worth a look.

If the admin itself can't be reached because of a plugin, use **safe mode**: add `'safe_mode' => true` to `storage/config.php` (or set the environment variable `XEPRESS_SAFE_MODE=1`). No plugin is loaded at all. Fix or remove the culprit, then take safe mode out again. The list of switched-on plugins is a plain file, `storage/plugins.json`, which you can also edit on the server.

## What plugins can't reach

A plugin runs PHP on your server, and nothing inside PHP can completely fence that in. xepress's approach is a **contract**: everything a plugin needs comes through one object, the plugin API, and nothing sensitive is in it.

- **No database connection.** A plugin gets its own key-value storage, not your tables.
- **No passwords, password hashes, sessions or configuration.** A signed-in owner appears to a plugin as a name and an email, nothing more.
- **No writing xepress's files and no recompiling** anything except the themes and its own pages.
- Everything an owner enters in a plugin's fields is checked by xepress, and its templates are compiled by phpxe: no PHP in them, and everything printed is escaped.

A plugin that reaches around the API anyway (by opening `storage/config.php` directly, say) is breaking the contract, and won't be listed in a plugin directory. Install plugins from people you trust, as you would any software.

On a server where nobody should add code from the admin, `'plugin_code' => false` in `storage/config.php` turns installing and switching on off entirely. See [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe).

Next: [Placing components in articles and pages](article:components-in-your-writing).
