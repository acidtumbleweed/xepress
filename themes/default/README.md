# Making an xepress theme

A theme is a folder that decides how the public site looks: its HTML structure, its CSS, which **regions** the owner
can fill with blocks, and which **settings** the owner can change without touching code. This folder (the default
theme), `themes/broadsheet` and `themes/reference` are complete examples.

```
my-theme/
  theme.json          name, version, regions, default layout, settings
  components/         the templates (phpxe HTML): used as <theme-NAME>
    home.html         required: the front page
    article.html      required: one article
    not-found.html    required: the 404 page
    page.html         recommended: a page (Admin → Pages); without it, pages use article.html / home.html
    layout.html       your own: the page around them (any name you like)
    ...
  overrides/          optional: replace xepress's own <region> or <block> components
  assets/             CSS, scripts, images, fonts (served at {theme[assets]}/...)
  README.md           optional
```

Owners get themes three ways: the built-in ones (`themes/`), copies they make in **Appearance** (then edit in the
browser), and `.zip` files submitted in **Plugins**. A `.zip` may hold the folder or its contents, and may contain only
the files above: anything else (any PHP, `.htaccess`, other folders) is refused, and the theme must build before it's
added.

## theme.json

```json
{
    "name": "My Theme",
    "version": "1.0.0",
    "author": "You",
    "homepage": "https://example.com",
    "description": "One or two sentences for the theme grid.",
    "screenshot": "assets/screenshot.svg",

    "regions": {
        "menu": { "label": "Header menu", "help": "Beside the site name." },
        "sidebar": "Sidebar"
    },
    "layout": {
        "menu": [ { "type": "links", "links": "Home | /", "style": "inline" } ]
    },
    "settings": [
        { "group": "Colours", "key": "accent", "label": "Accent", "type": "color", "default": "#c2410c" },
        { "group": "Front page", "key": "banner", "label": "Banner image", "type": "image" }
    ]
}
```

- **name** is required. The folder name is the theme's id (`slug`: lower-case letters, digits, dashes); a submitted
  `.zip` can set `"slug"` itself.
- **regions** are the places where the owner arranges blocks in **Appearance → Layout** (up to 12).
- **layout** is the starting arrangement, per region: blocks with a `type` and the type's fields (below), plus
  `"show": "everywhere" | "home" | "article" | "not-home"`.
- **settings** become the theme's **Customize** page (up to 60), grouped by `group`.

### Setting types

Every setting has a `key` (lower-case, digits, `_`), a `label`, a `type`, and optional `default`, `help`,
`placeholder` and `group`. What the owner enters is checked against the type before it's saved.

| type | the owner gets | templates get `{theme[key]}` as | CSS variable |
|---|---|---|---|
| `text` | one line | text | |
| `textarea` | several lines | text | |
| `html` | rich text (cleaned like articles) | HTML, printed as-is | |
| `url` | a link (`https://`, `/page`, `#anchor`, `mailto:`) | the URL, `/page` with the site's base | |
| `links` | "Label \| URL" per line | a list of `{label, url, active}` | |
| `color` | a colour picker | `#rrggbb` | `--theme-key` |
| `select` | a list; `"options": {"value": "Label"}` | the value | |
| `toggle` | a checkbox | true / false | |
| `number` | a slider; `min`, `max`, `step`, `unit` (`px`, `rem`, `%`...) | the number | `--theme-key: 17px` |
| `image` | a picture from the media library | its URL (and `{theme[key_alt]}`, `{theme[key_thumb]}`, `{theme[key_srcset]}`) | |
| `font` | one of [the built-in font stacks](../../src/Theme/Fields.php) | the font stack | `--theme-key` |
| `categories` | checkboxes of the site's categories (kept by slug; a default is a list or `"a, b"`) | a list of `{name, slug, url}`, the ones that exist | |

**Pictures:** large library images have smaller copies. Wherever a template gets an image (`cover`, a block's
`image`), `thumb` is the URL of a copy about 480 px wide (for cards and lists), `medium` about 1600 px, and `srcset` +
`sizes` let the browser pick: `<img src="{article[cover][url]}" srcset="{article[cover][srcset]}"
sizes="{article[cover][sizes]}" …>` (write your own `sizes` when the picture is shown smaller than the page, like
`sizes="(max-width: 700px) 100vw, 400px"` on a card). Without copies they're the image itself and an empty `srcset`.
Pictures inside article and page text get `srcset` and `loading="lazy"` by themselves.

The keys `name`, `slug`, `version`, `assets`, `style` and `settings` are reserved: templates get them as the theme's
name, id, version, the URL of `assets/`, and `{theme[style]}`. Print `{theme[style]}` in your `<head>`: it's a
`<style>` with every colour, font and number setting as a CSS variable (`_` becomes `-`: `heading_font` →
`--theme-heading-font`) followed by the owner's **Additional CSS**. Then your CSS only needs `var(--theme-accent, #c2410c)`.

## Templates

Templates are HTML with [phpxe](https://github.com/acidtumbleweed/phpxe) syntax, compiled to PHP when the theme is
built (PHP itself isn't allowed in templates):

```html
<h1>{site[title]}</h1>                                  values are HTML-escaped; {a[b]} indexes; {x?} is optional
<if cond="{user?}">…<elseif cond="{x}" eq="2" />…<else />…</if>
<foreach collection="{articles}" as="article">…<else />nothing yet</foreach>
<a class="nav" class:active="{path} eq {home}">…</a>
<theme-card article="{article}">inside</theme-card>     a component: components/card.html, with <children />
```

### What every template can use

| | |
|---|---|
| `{site[title]}`, `{site[tagline]}` | the site's settings |
| `{theme[...]}` | the theme's settings (see above), `name`, `version`, `assets`, `style` |
| `{layout[region]}` | the blocks of a region that show on this page: draw them with `<region blocks="{layout[region]}" />`; `<if cond="{layout[sidebar]}">` is true when there are any |
| `{page}` | `home`, `article`, `page` or `not-found` (a page that is the front page counts as `home`) |
| `{menu}` | the site menu (Admin → Pages → Menu): each item has `label`, `url`, `active` (this page, or one under it), `current` and `children` (the same, one level) |
| `{base}`, `{home}`, `{path}` | the link prefix, the front page URL, this page's URL |
| `{account}` | who's signed in and the account links (below) |
| `{user?}` | the signed-in person's row, if any (prefer `{account}`: it knows what their role allows) |
| `{year}`, `{today}`, `{version}` | the year, today's date, xepress's version |
| `{preview?}` | the theme's name while the owner previews it (`?preview=slug`) |

### Sign in, Join and the user menu

`{account}` has what a header needs to draw them its own way:

| | |
|---|---|
| `signedIn` | true when someone is signed in |
| `name`, `initials`, `avatar`, `roleLabel` | the signed-in person (`avatar` is a picture URL or empty: draw `initials` then) |
| `signinUrl`, `joinUrl` | where to sign in and join; both come back to this page. `joinUrl` is empty while the site takes no new accounts |
| `accountUrl` | their account page |
| `adminUrl`, `writeUrl` | the dashboard and a new article: empty unless their role may use them (members get neither) |
| `canEdit` | true when they may edit anyone's articles and pages: show `editUrl` links behind it |
| `items` | the menu's links for this person (`label`, `url`): Dashboard, Write, Your account, as allowed |
| `signoutAction`, `token`, `next` | signing out is a POST: `<form method="post" action="{account[signoutAction]}"><input type="hidden" name="_token" value="{account[token]}"><input type="hidden" name="next" value="{account[next]}"><button>Sign out</button></form>` (it comes back to this page) |

Or use the ready-made `<account-menu />`: Sign in and Join for visitors, the person's name with a pop-up menu once
signed in (a `<details>`: no script). Attributes, all optional: `style="links"` (a row of links instead of the menu),
`join="no"`, `signin="Log in"`, `joinLabel="Sign up"`. Its classes start with `xp-account` (`.xp-account-link`,
`.xp-account-join`, `.xp-account-who`, `.xp-account-avatar`, `.xp-account-panel`, `.xp-account-item`); its base styles
are in a CSS layer, so any rule in your theme wins. Set `--xp-account-bg` and `--xp-account-text` on
`.xp-account-panel` for the pop-up's colours. The owner can also place it anywhere with the **Account** block. The
built-in themes have a setting (`account`: menu, links or off) for the one in their header.

### Each page

| component | variables |
|---|---|
| `home` | `articles`: a list, each with `title`, `url`, `excerpt`, `body` (HTML), `author`, `authorUrl` (their author page, or empty), `comments` (how many it shows; 0 while comments are off) and `commentsUrl`, `date`, `datetime`, `minutes`, `words`, `cover` (`url`, `alt`, `width`, `height`, `thumb`, `medium`, `srcset`, `sizes`, or empty), `category` (`name`, `slug`, `url`, or empty); `pagination`: `current`, `total`, `prev`, `next` |
| `article` | `article` (as above, plus `editUrl`), `newer?` and `older?` (`title`, `url`; in the article's category when it has one), `hasNeighbours`, `comments` (the comments section as HTML: see below) |
| `page` | `content`: `title`, `description`, `body` (HTML), `hasBody`, `feed` (true for an article feed), `url`, `editUrl`, `updated`; for a feed also `articles` and `pagination`, as on `home` |
| `page`, for a category | A category's page (`/category/<slug>`) is drawn with `page` too, as a feed: `content[title]` is its name, `content[description]` its description, `content[body]` its sub-categories as `ul.category-children` links, `content[isCategory]` is true, `content[category]` (`name`, `slug`, `url`), and `content[parentName]` / `content[parentUrl]` the category it's in (empty for a top-level one). `{page}` is `page`. |
| `page`, for an author | A person's page (`/author/<slug>`) is drawn with `page` too, as a feed of their articles: `content[title]` is their name, `content[body]` their picture, bio and website (`div.author-profile`: `img.author-avatar`, `div.author-bio`, `p.author-website`), `content[isAuthor]` is true and `content[author]` has `name`, `slug`, `url`, `avatar`, `bio`, `website` and `articles` (how many). Everyone with the author role or above has one, and anyone else with a published article. |
| `page`, sign in to see | Something a visitor may not see (Who can see it) is drawn with `page` too, status 403: `content[title]` "Sign in to see this", `content[body]` the sign-in (and join) links. Lists, blocks and the menu leave such things out by themselves. |
| `not-found` | nothing extra |

### Windows of their own

A link with `data-window="<name>"` opens in a window of its own: another app window when the site runs as a desktop
app (phpxe-desktop; a second click on the same name brings that window forward), a tab of that name in a browser.
Every site page loads the small script that does it. Name windows by what they show, like
`<a href="{article[editUrl]}" data-window="edit-article-{article[id]}">`; `data-window-size="900x700"` sizes an app
window. After an article or page is saved, a window showing it reloads by itself (in the desktop app).

### Comments

While comments are on (Settings → Comments), an article's page gets `{comments}`: the whole section, drawn by xepress
(the list with one level of replies, the form or a sign-in link, "Comments are closed"). Put `{comments}` where it
belongs in `components/article.html`, usually after the article; a theme that doesn't mention `{comments}` anywhere
gets it after the article's text. Its classes start with `xp-comment` (`.xp-comments`, `.xp-comments-title`,
`.xp-comment-list`, `.xp-comment`, `.xp-comment-head`, `.xp-comment-avatar`, `.xp-comment-name`, `.xp-comment-badge`
(the article's author), `.xp-comment-body`, `.xp-comment-actions`, `.xp-comment-replies`, `.xp-comment-form`,
`.xp-comment-send`); its base styles are in a CSS layer that follows your text colour, so any rule in your theme wins.

## Blocks

`<region blocks="{layout[name]}" />` draws each block with xepress's `<block>` component
(`views/site-components/block.html`): a `<section class="block block-TYPE">` with an optional `<h2 class="block-title">`.
Style those classes, or ship `overrides/block.html` (or `overrides/region.html`) to draw them your own way: every
block has `id`, `type`, `title`, `html`, `text`, `items` (`label`, `url`, `active`, `date`, `datetime`), `image`
(`url`, `alt`, `width`, `height`, `thumb`, `medium`, `srcset`, `sizes`), `caption`, `link`, `label`, `url`, `wide`, `style`, `dates` and `articles`.

| type | fields | markup |
|---|---|---|
| `menu` | `title`, `style` (`inline`, `list`): the site menu, with sub-menus | `ul.block-menu` > `li.has-children` > `ul.block-submenu` |
| `text` | `title`, `body` (HTML) | `.block-text` |
| `links` | `title`, `links` ("Label \| URL" lines), `style` (`list`, `inline`, `buttons`) | `ul.block-links.block-links-STYLE` |
| `recent` | `title`, `count` (1–10), `dates` | `ul.block-recent` |
| `categories` | `title`, `counts` (show how many articles), `empty` (show categories with nothing published) | `ul.block-categories.block-links` > `li.has-children` > `ul.block-submenu`; counts in `span.block-count` |
| `contents` | `title`, `categories` (slugs; none = every category, and a site with one top-level category reads as if it were ticked), `open` (every branch open) | `nav.block-contents` > `ul.contents-articles` (`block[articles]`: a lone chosen category's own articles) + `ul.contents-tree` > `li` > `details.contents-branch[open]` > `summary` > `a` + `ul.contents-articles` (+ one level of `ul.contents-tree`); items have `label`, `url`, `current`, `active` (holds this page), `open`, `articles`, `children` |
| `image` | `image` (media id), `caption`, `link`, `wide` | `figure.block-figure` |
| `button` | `title`, `text`, `label`, `url` | `.block-cta-text`, `a.block-button` |
| `account` | `title`, `style` (menu, links), `join`, `signin`, `join_label` | `<account-menu>` (above): `div.xp-account` |

## Building and testing

The owner's browser does this for them (Appearance builds a theme when it's saved, copied, submitted or activated).
By hand: `php bin/xepress build` builds the admin and every theme, `php bin/xepress themes` lists them. A theme that
uses a setting its `theme.json` doesn't define (`{theme[x]}` with no `x`; write `{theme[x?]}` if it's optional), or
doesn't compile, never replaces its last good build: the site keeps working while you fix it, and the error (file and
line) shows in Appearance.

While signed in, add `?preview=slug` to any page of the site to see it with another theme.
