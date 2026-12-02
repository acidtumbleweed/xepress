You don't need to know how xepress works inside to use it. But if you're going to write themes or plugins, host it carefully, or work on it, it helps to follow one visit from the moment it arrives to the moment the page leaves. This article does exactly that, for a visitor opening an article. Along the way it shows why xepress is fast, and where each part of its design fits.

## 1. The web server hands over

A visitor asks for `https://example.com/article/hello`. Apache (or PHP's built-in server) looks for a file with that name in `public/`. There isn't one, so the rewrite rules hand the request to **`public/index.php`**, the single front door for everything that isn't a static file. Pictures in `public/uploads/` and the admin's CSS are served by the web server directly, without PHP.

`index.php` is a few lines long. It loads Composer's autoloader, builds a `Request` from what PHP received (method, path, query, form fields, whether it's HTTPS), loads the configuration from `storage/config.php`, starts a session, and asks the application to handle the request.

## 2. Is it built? Is it installed?

`App::Handle` first checks that the admin and the default theme have been **built**. Without compiled templates there's nothing to draw. If not, it says how to fix that. Then, if `storage/config.php` doesn't exist yet, every request goes to **the installer**.

Two kinds of request are answered right away, with no database or session at all: **theme assets** (`/theme/<theme>/<version>/theme.css`) and **plugin assets**. They're files copied from a theme's or plugin's `assets/` folder, and they're sent with headers telling browsers to keep them for a year. The version in the address changes when the theme does, so visitors never see a stale stylesheet.

## 3. The database, and any upgrade

Next, xepress opens the SQLite database. The first time per request, it asks the schema system a cheap question: **is the database behind the code?** After an update, the answer is yes once. xepress backs the database up to `storage/backups/` and applies the new patches before going on. Every other time, it's a quick check of one small table. See [The database: baselines and patches](article:the-database-schema).

## 4. Plugins register

Each plugin that's switched on (the list is in `storage/plugins.json`) is loaded, and its `Register()` method runs. Each one **declares** what it adds into a shared registry: components, routes, filters, scripts, admin pages. A plugin that fails here is switched off, with the reason saved for the Plugins page, and the request carries on without it. In safe mode, this step is skipped. See [Writing a plugin](article:writing-a-plugin).

## 5. Routing

The router matches the path against xepress's routes, in order:

- `/` is the home page (or the chosen front page);
- `/article/{slug}`, `/category/{slug}`;
- `/admin/…`: every admin screen and action;
- `/p/{plugin}/…`: plugins' public addresses;
- `/{slug}`: a page. This route is registered **last**, so a page can never hide another address. Words the site uses are reserved and can't become page addresses.

Every `POST` to the admin checks the **CSRF token** before the controller does anything. Every admin route checks that someone is signed in.

## 6. The controller gathers data

For `/article/hello`, `SiteController::Article`:

1. asks `ArticleRepository` for the **published** article with that slug, dated now or earlier. A draft, a scheduled article or a typo all get the theme's "not found" page;
2. passes its body through **plugin components** (each empty placeholder is drawn with its plugin's template) and through **plugin filters**;
3. asks for its **neighbours**, the older and newer articles in its category;
4. shapes everything for templates with `Present`: dates as text and as machine-readable dates, reading time, the cover picture's address and size, the category's name and link.

## 7. The theme draws it

`SiteTheme` adds what every page needs:

- `{site}`: title, tagline;
- `{theme}`: the active theme's settings, already checked against their types, and `{theme[style]}`, the CSS variables plus the owner's Additional CSS;
- `{layout}`: each region's blocks, filtered for this kind of page (front page, article, page) and drawn into HTML;
- `{menu}`: the site menu, with the current item marked;
- `{page}`, `{base}`, `{home}`, `{path}` and `{user?}`.

Then it runs the theme's **compiled `article` assembly** from `build/themes/<theme>/`, with those values. With `?preview=<theme>` and a signed-in owner, it uses that theme's build instead.

## 8. The assembly runs

This is where xepress's speed comes from. The theme's templates were compiled by [phpxe: the compiler underneath](article:phpxe-the-template-compiler) when the theme was saved, into flat lists of instructions: write this markup, print this value (escaped), repeat this part for each item, include this component. Running one is a straight walk through an array, held in PHP's opcode cache. There's no template to read, no tags to parse, no files to find. Rendering takes about a tenth of a millisecond, and the whole request, database included, comes in under one.

If a value a template needs is missing, the assembly stops before writing anything, so a broken page is never half-sent.

## 9. The response leaves

The page goes back through `App::Handle`, which adds security headers to every response (`X-Content-Type-Options: nosniff` and a strict referrer policy, plus frame and cache protection on admin pages) and sends it.

## The admin works the same way

An admin screen follows the same path. The only differences are that a controller in `src/Controller/` gathers the data, and the template is one of xepress's own in `views/pages/admin/`, compiled with the Bulma components. Everything printed is escaped there too.

## Where to look in the code

| Step | File |
|---|---|
| Front door | `public/index.php` |
| Wiring, routes, headers | `src/App.php` |
| Routing | `src/Http/Router.php` |
| Site pages | `src/Controller/SiteController.php` |
| Data | `src/Repository/` |
| Shaping for templates | `src/View/Present.php` |
| Themes, regions, blocks | `src/Theme/` |
| Plugins | `src/Plugin/` |
| Rendering | `src/View/View.php` |

Next: [phpxe: the compiler underneath](article:phpxe-the-template-compiler).
