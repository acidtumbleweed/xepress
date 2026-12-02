The built-in themes are good starting points, but a site with a character of its own deserves a theme of its own. This article covers what a theme is made of, how its templates work, how to offer settings and regions to the owner, and how to share a finished theme as a `.zip`. It assumes you know HTML and CSS. No PHP is needed, and none is allowed.

## Where to start

Start from a copy. **Appearance → New theme** makes a copy of *xepress Default* under a name you choose, ready to edit in the browser. Or copy a theme folder on disk into `storage/themes/<your-theme>` and run `php bin/xepress build`. Both built-in themes are complete examples. *Default* uses every feature in the simplest way, and *Broadsheet* shows how different a theme can be with the same data.

## The folder

```
my-theme/
  theme.json          name, version, regions, starting layout, settings
  components/
    home.html         required: the front page
    article.html      required: one article
    not-found.html    required: the "not found" page
    page.html         recommended: pages, feeds and category pages
    layout.html       your own: the frame around every page (any name)
    …                 any other parts you want
  overrides/          optional: draw blocks or regions your own way
  assets/             CSS, scripts, images, fonts
```

The folder's name is the theme's id (lower-case letters, digits and dashes). That id appears in `?preview=my-theme` and in content files.

## theme.json

```json
{
    "name": "Field Notes",
    "version": "1.0.0",
    "author": "You",
    "description": "A notebook for a naturalist: paper tones, a narrow column, sketches in the margin.",
    "screenshot": "assets/screenshot.png",
    "regions": {
        "menu": { "label": "Header menu", "help": "Beside the title." },
        "margin": "Margin notes"
    },
    "layout": {
        "menu": [ { "type": "menu", "style": "inline" } ]
    },
    "settings": [
        { "group": "Colours", "key": "paper", "label": "Paper", "type": "color", "default": "#f5efe0" },
        { "group": "Colours", "key": "ink", "label": "Ink", "type": "color", "default": "#2b2620" },
        { "group": "Type", "key": "body_font", "label": "Text", "type": "font", "default": "old-style" },
        { "group": "Front page", "key": "intro", "label": "Introduction", "type": "textarea" },
        { "group": "Articles", "key": "show_dates", "label": "Show dates", "type": "toggle", "default": true }
    ]
}
```

- **regions** (up to 12) become the boxes in **Appearance → Layout**.
- **layout** is the starting arrangement: per region, a list of blocks with their type and fields, and an optional `show`.
- **settings** (up to 60) become the **Customize** form, grouped by `group`. The types are `text`, `textarea`, `html`, `url`, `links`, `color`, `select`, `toggle`, `number` (with `min`, `max`, `step` and `unit`), `image` and `font`. Each has a `key`, a `label`, and optionally a `default`, `help` and `placeholder`.

## Templates

Templates are HTML with a little [phpxe: the compiler underneath](article:phpxe-the-template-compiler) syntax:

```html
<h1>{site[title]}</h1>                         a value, HTML-escaped
<p>{theme[intro?]}</p>                          ? = fine if it's missing
<if cond="{theme[show_dates]}">…<else />…</if>  conditions
<foreach collection="{articles}" as="a">…<else />Nothing yet.</foreach>
<a class="nav" class:active="{item[current]}">  a class only when true
<theme-card article="{a}" />                    your components/card.html
```

A component is any file in `components/`, used by its name with `theme-` in front. Attributes become its variables, and `<children />` marks where whatever was written between its tags goes. Named `<slot>`s let a page fill several places in a frame. The default theme's article fills its layout's `head` and `hero`.

### The frame

Most themes put the page's frame, the `<html>`, header, regions and footer, in one component and wrap each page in it:

```html
<!-- components/layout.html -->
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{title?} · {site[title]}</title>
    <link rel="stylesheet" href="{theme[assets]}/notes.css">
    {theme[style]}
</head>
<body class="page-{page}">
    <header>
        <a href="{base}/">{site[title]}</a>
        <nav><region blocks="{layout[menu]}" /></nav>
    </header>
    <main><children /></main>
    <if cond="{layout[margin]}"><aside><region blocks="{layout[margin]}" /></aside></if>
</body>
</html>
```

**Always print `{theme[style]}` in the `<head>`.** It's a `<style>` holding every colour, font and number setting as a CSS variable (`paper` becomes `--theme-paper`, `body_font` becomes `--theme-body-font`), followed by the owner's Additional CSS. Your stylesheet then only needs `background: var(--theme-paper, #f5efe0)`, and Customize's live preview works with no extra effort.

### Each page

```html
<!-- components/home.html -->
<theme-layout title="{site[tagline]}">
    <foreach collection="{articles}" as="article">
        <h2><a href="{article[url]}">{article[title]}</a></h2>
        <p>{article[excerpt]}</p>
    <else />
        <p>Nothing published yet.</p>
    </foreach>
    <if cond="{pagination[next]?}"><a href="{pagination[next]}">Older</a></if>
</theme-layout>
```

What each page receives:

- **Everywhere**: `{site[title]}`, `{site[tagline]}`, `{theme[…]}`, `{layout[region]}`, `{menu}` (items with `label`, `url`, `active`, `current` and `children`), `{page}` (`home`, `article`, `page` or `not-found`), `{base}`, `{home}`, `{path}`, `{user?}` (the signed-in owner: show an "Edit" link), `{year}` and `{today}`.
- **home**: `articles` (each with `title`, `url`, `excerpt`, `body`, `author`, `date`, `datetime`, `minutes`, `words`, `cover` and `category`) and `pagination` (`current`, `total`, `prev`, `next`).
- **article**: `article` (the same, plus `editUrl`), `newer?` and `older?` (in its category when it has one).
- **page**: `content`, with `title`, `description`, `body`, `feed` and, for a feed, `articles` and `pagination`. **Category pages** use `page` too, with `content[isCategory]`, `content[category]` and `content[parentName]`/`content[parentUrl]` for a sub-category's parent.

Values are escaped, so a title with `<` in it shows as text. Article bodies are cleaned HTML and are printed as HTML.

## Blocks and overrides

`<region blocks="{layout[margin]}" />` draws a region's blocks. Each block is a `<section class="block block-TYPE">` with an optional `<h2 class="block-title">`, and a predictable structure inside (`ul.block-menu`, `.block-text`, `ul.block-links`, `figure.block-figure`, `a.block-button`…). Style those classes in your CSS. Or, for full control, add `overrides/block.html` and draw every block yourself from its values (`type`, `title`, `html`, `items`, `image`, `label`, `url` and the rest).

## Testing

- **Save & build** in the browser, or `php bin/xepress build` on disk, compiles the theme and reports the first error with its file and line.
- `?preview=my-theme` on any page shows the theme without activating it.
- Try it **with and without** a sidebar, a banner and a cover image. Try long titles, an empty site, a category with sub-categories, a feed page and the "not found" page.
- Check **phones**, and check **dark mode** if your theme has one.

A template that uses a setting `theme.json` doesn't define (`{theme[x]}` with no `x`) fails to build, so a typo is caught at once. Write `{theme[x?]}` when a value is really optional.

## Sharing it

**Download .zip** on the theme's card packs it up. Anyone can add it with **Upload a theme…**. On their site, xepress:

1. opens the `.zip` file by file and accepts only `theme.json`, a README, a LICENSE, `components/`, `overrides/` and `assets/` with ordinary web files. Any PHP, `.htaccess` or other folder means the whole `.zip` is refused;
2. builds it, and adds it only if it builds;
3. asks for the owner's password (theme code), and records the upload in the admin log.

So a theme is safe to share, and safe to accept.

Next chapter: [Plugins](category:xepress-plugins), starting with [What plugins are and what they can do](article:what-plugins-do).
