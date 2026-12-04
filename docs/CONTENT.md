# Content as data

xepress can import a whole site's content from one file, and export it back to the same format. Use it to:

- start a new site with content (the installer's **Start with**);
- write pages and articles outside the admin (by hand, with a script, with an AI, in a team, in git) and import them
  (**Admin → Tools → Import & export**, or `php bin/xepress content import`);
- back a site up, move it, or copy its content to another xepress site (**Export**).

What's in a content file: site settings, the theme's settings and layout, media files (with folders), article
categories, pages, articles and the menu. What's never in it: users, passwords, plugins and theme code.

## Shapes

A content file is one of:

| Shape | What's in it |
|---|---|
| `content.json` on its own | Everything; media files inline as base64 `data`. |
| a `.zip` | `content.json` at the top (or in one folder), and the files it names beside it: pictures, Markdown. |
| a folder in `content/` | The same as a .zip, unpacked: a **content pack** that ships with xepress. The installer and Admin → Tools list every `content/<name>/content.json`. |

A .zip or folder is the comfortable way to write content: one Markdown file per page or article, pictures in a
folder, and a short `content.json` that lists them.

```
my-site/
  content.json
  pages/about.md
  articles/hello.md
  media/logo.png
```

## content.json

```json
{
    "format": "xepress-content",
    "version": 1,
    "title": "My site's content",
    "summary": "Shown when choosing a content pack.",

    "site": { "title": "My site", "tagline": "Notes and guides", "per_page": 6, "front_page": "welcome" },

    "theme": {
        "active": "default",
        "settings": { "accent": "#2563eb", "banner": "media:banner" },
        "layout": { "sidebar": [ { "type": "text", "title": "About", "text": "Hello." } ] },
        "css": ".site-title { letter-spacing: .02em; }"
    },

    "folders": ["Guides/Screens"],

    "categories": [
        { "slug": "guide", "name": "The guide", "description": "Read it in order.", "sort": "oldest" },
        { "slug": "basics", "name": "Basics", "parent": "guide" },
        { "slug": "news", "name": "News" }
    ],

    "media": [
        { "key": "logo", "file": "media/logo.png", "alt": "The logo", "folder": "Guides/Screens" },
        { "key": "notes", "data": "SGVsbG8K", "name": "notes.txt" }
    ],

    "pages": [
        { "slug": "welcome", "title": "Welcome", "file": "pages/welcome.md", "front": true },
        { "slug": "about", "title": "About", "markdown": "# About\n\nWho we are.", "menu": "About us" },
        { "slug": "blog", "title": "Blog", "kind": "feed", "per_page": 5, "html": "<p>The latest.</p>" },
        { "slug": "start", "title": "Start here", "kind": "feed", "category": "guide", "markdown": "Every chapter, in order." },
        { "slug": "updates", "title": "Updates", "kind": "feed", "categories": ["news", "releases"] }
    ],

    "articles": [
        { "slug": "hello", "title": "Hello", "file": "articles/hello.md", "published_at": "2026-12-01 09:00", "cover": "logo", "category": "news" },
        { "title": "Coming soon", "status": "draft", "markdown": "Not yet." }
    ],

    "menu": [
        { "home": true, "label": "Home" },
        { "page": "about", "children": [ { "page": "blog" } ] },
        { "category": "guide", "children": [ { "category": "basics" } ] },
        { "label": "Source", "url": "https://github.com/acidtumbleweed/xepress" }
    ]
}
```

Every section is optional; leave out what you don't want to change.

### site

| Key | |
|---|---|
| `title`, `tagline` | Text. (At install, what's typed in the form wins over the file's title; its tagline wins when one is typed.) |
| `per_page` | Articles per page on the home page, 1–100. |
| `front_page` | A page's slug (from the file or already on the site). The page must be published. |
| `contact_page` | A page's slug: the contact form is drawn after its text (Settings → Contact form). |
| `visibility` | Who can see the site: `public` (everyone), `member` (signed in), `contributor`, `author`, `editor` or `admin` (that role and up). Default `public`. Categories, pages and articles without their own follow it. |
| `comments` | `on`: people signed in can comment on articles; `off` (the default) hides comments. |
| `comments_moderation` | Before a comment is shown: `none` (shown at once), `first` (a person's first waits for approval; the default) or `all` (every one waits). |

### theme

`active` is a theme's folder name (`default`, `broadsheet`, or one installed on the site); a theme that isn't there
is a warning, and its settings are left out. `settings`, `layout` and `css` apply to that theme (or the site's active
theme when `active` isn't given). Settings are the keys in the theme's `theme.json` (see themes/default/README.md);
the layout is `{region: [block, …]}` with the block types from the theme README. Everything is cleaned the same way
as in Appearance → Customize / Layout. **Image settings and image blocks take `"media:<key>"`.** Layout blocks of a
plugin that isn't switched on (or from the command line or the installer, where plugins don't run) are left out.

### folders and media

`folders` lists media-library folders to create, as paths (`"Guides/Screens"`). A media file's `folder` creates its
folder too.

| Key | |
|---|---|
| `key` | Required. How the rest of the file refers to it: `media:<key>`. Letters, digits, `- _ .` |
| `file` | A path in the .zip / folder. Or: |
| `data` | The file as base64 (a `data:` URL is fine too). |
| `name` | The file's name in the library (default: the file's own name, or the key). |
| `alt` | The description (alt text for images). |
| `folder` | A folder path. |

Files go through the same checks as uploads: the type is decided by the content, only the library's types are
allowed (images, PDF, office documents, audio, video, ZIP, text), at most 25 MB each. A file that's already in the
library with the same name and content is reused, not stored again.

### categories

Articles can be filed under a category, one each. Categories go one level deep (a category, and sub-categories in
it), and each has its own page at `/category/<slug>` listing its articles and its sub-categories' articles.

| Key | |
|---|---|
| `name` | Required. |
| `slug` | The address (`/category/news`); made from the name when missing. |
| `description` | Shown at the top of its page. |
| `parent` | The slug of the category it's in (in the file or already on the site). That one can't be a sub-category itself. |
| `sort` | How its page orders articles: `newest` (default), `oldest` (a guide, read in order) or `title`. |
| `position` | The order categories are listed in (lower first, then by name). Default 0. |
| `visibility` | Who can see it and its articles: a level like the site's `visibility`. Missing = like its parent category, else the site. |

A category that's already on the site (same slug) is left as it is, or replaced with the file's (**Replace them with
the file's** / `--update`). Categories are what make a content file easy to take apart: see
[Importing only some categories](#importing-only-some-categories).

### pages and articles

| Key | Pages | Articles | |
|---|---|---|---|
| `title` | ✓ | ✓ | Required. |
| `slug` | ✓ | ✓ | The address (`/about`, `/article/hello`); made from the title when missing. |
| `markdown`, `html` or `file` | ✓ | ✓ | The body, one of them. `file` is a `.md` or `.html` file in the package. |
| `status` | ✓ | ✓ | `published` (default) or `draft`. |
| `kind` | ✓ | | `content` (default) or `feed` (the body, then the latest articles). |
| `per_page` | ✓ | | For a feed: articles per page (0 = the site's). |
| `category` | ✓ | ✓ | An article: the category's slug it's filed under. A feed page: list only that category's articles (and its sub-categories'), in its order. |
| `categories` | ✓ | | A feed page: a list of category slugs; it lists all their articles (and their sub-categories'), newest first. Exported this way when a feed has several. |
| `description` | ✓ | | For search engines and link previews. |
| `menu` | ✓ | | `true` or a label: add the page at the end of the menu (only when the file has no `menu`). |
| `front` | ✓ | | `true`: this page is the front page. |
| `visibility` | ✓ | ✓ | Who can see it (a level like the site's `visibility`). Missing = it keeps what it has; new ones follow their category (articles) or the site. |
| `published_at` | | ✓ | `"2026-12-01"`, `"2026-12-01 09:30"` or ISO 8601; UTC. A future date schedules it. Default: now. |
| `excerpt` | | ✓ | The summary on the home page (default: the start of the text). |
| `cover` | | ✓ | A media key (an image). |
| `comments` | | ✓ | `closed`: no new comments on it (those it has stay); `open`: it takes them while the site's comments are on. Missing = it keeps what it has (new ones are open). Comments themselves aren't content: they're never exported or imported. |

The author of imported articles is whoever imports them (the site's first user from the command line).

Bodies are cleaned exactly like the editor's (`Html::Clean`): no scripts, no event handlers, safe links only.

### References in bodies

In `src` and `href` (in Markdown links and images too):

| Write | Becomes |
|---|---|
| `media:logo` | The file's address in the media library. |
| `article:hello` | The article's address. |
| `page:about` | The page's address (`/` for the front page). |
| `category:news` | The category's page (`/category/news`). |

So `![The logo](media:logo)` and `[read the guide](article:the-guide)` work wherever the site lives. A media key that
isn't in the file is an error; an article, page or category that's neither in the file nor on the site is a warning.

### menu

A list of `{ "home": true }`, `{ "page": "<slug>" }`, `{ "category": "<slug>" }` or `{ "url": "https://…" }` (also
`/path`, `mailto:`), each with
an optional `label`, an optional `show` (`visitors` = only people not signed in, or a level like `member` = only
people with that role and up; missing = everyone who may see where it goes) and, at the top level, `children` (one level). Importing a menu replaces the site's menu (there's
a checkbox for it in the admin, `--no-menu` on the command line). A page or category that's neither in the file nor on
the site is left out with a warning.

## Markdown

What the importer's Markdown understands (it's turned into HTML once, on import; the site stores HTML):

- `#` to `######` headings; paragraphs (lines are joined; end a line with two spaces or `\` for a line break);
- `**strong**`, `*em*` / `_em_`, `~~struck~~`, `` `code` ``, `\*` escapes;
- `[links](url "title")`, `![images](src "title")`, `<https://autolinks>`;
- `-`, `*`, `+` and `1.` lists, nested by indenting two spaces or more; `>` quotes; `---` rules;
- fenced code blocks (```` ```php ```` gets `class="language-php"`);
- tables (`| a | b |` with a `|---|--:|` line; `\|` for a pipe inside a cell);
- HTML: a line starting with a block tag (`<div>`, `<figure>`, `<table>` …) starts raw HTML until the next blank
  line, and inline tags (`<kbd>`, `<span class="…">`) pass through;
- plugin components on a line of their own:

  ```
  {{component world-clock/clock place=right width=33 zone="Asia/Tokyo" seconds=true}}
  ```

  `place` = block (default), center, left, right, inline; `width` = auto (default), 25, 33, 50, 66, 100; every other
  `name=value` is the component's setting (quoted = text, `true`/`false`, numbers). It's stored as the same
  placeholder the editor's 🧩 button inserts, and drawn by the plugin when it's switched on.

## Importing

**Admin → Tools → Import & export**: choose the file, **Check the file** (nothing changes yet: you see every page,
article and file and whether it's new, already there, or would be updated, plus any problems), then **Import**.
Pages, articles and categories that are already there (same slug) are left as they are, or replaced with the file's
(**Replace them with the file's**). Site settings, the theme, the menu and the pages each have a checkbox, and when the
file has categories, so does each category (see below). Every import is in the log on the Tools page.

**The installer**: **Start with** an empty site, a content pack from `content/`, or your own file.

**The command line**:

```bash
php bin/xepress content import my-site.zip --dry-run       # what it would do
php bin/xepress content import my-site.zip                 # do it
php bin/xepress content import my-site.zip --update        # replace pages/articles with the same slug
php bin/xepress content import <pack-name>                 # a pack in content/
```

Options: `--no-site`, `--no-theme`, `--no-menu`, `--no-pages`, `--category=guide,news` (see below), and `--base=/blog` to say where the site lives
(`--base=/blog/index.php` without pretty URLs), so links in bodies point to the right place. Without it, links use the
address the site was installed at or last opened at by a signed-in person (settings `site_base`/`site_asset_base`); the
command prints which. On a server, run it as
the web server's user: `sudo -u www-data php bin/xepress content import …`. After an update, `import` and `export` bring the
database up to date first (backed up to `storage/backups/`), as the site does on its first request; `--dry-run` changes
nothing, so it only says an upgrade is needed.

Problems in the file (a missing title, an unknown media key, a file that isn't in the .zip, a type the library refuses)
are errors, and nothing is imported until they're fixed. Things it can do without (an unknown key, a link to a page
that isn't there, a theme that isn't installed) are warnings. If an import fails halfway, nothing is kept: the
database changes are rolled back and stored files removed.

## Importing only some categories

A content file can carry several sets of articles, each in its own category: a guide, news, release notes. Import
only the ones you want:

- **Admin → Tools → Import & export**: after **Check the file**, untick the categories you don't want under **Articles
  from these categories** (and untick the other parts: site settings, theme, menu, pages, as you like).
- **The command line**: `--category=guide` (several: `--category=guide,news`; `none` = the articles without a
  category).

Choosing a category brings its sub-categories' articles too, and the categories those articles need (a sub-category's
parent included). Articles in other categories are left out; links to them stay as they are written.

For example, to add the xepress guide to a site that already has its own content, without touching its settings, theme
or menu:

```bash
php bin/xepress content import xepress-guide --category=xepress --no-site --no-theme --no-menu --no-pages
```

## Exporting

**Admin → Tools → Import & export → Download .zip** (or .json), or:

```bash
php bin/xepress content export                    # storage/exports/content-<date>.zip
php bin/xepress content export site.json          # one file, media inside
```

The export has every page and article (drafts too), every category, every media file and folder, the menu, the site
settings and the active theme's settings, layout and CSS. Links to the site's own files, articles, pages and categories
become `media:`, `article:`, `page:` and `category:` references, so it imports cleanly into a site at another address.

## Making a content pack

Put a folder in `content/` with a `content.json` that has a `title` and `summary`: the installer and Admin → Tools
offer it by that title. Keep the folder name lowercase with dashes (`content/xepress-guide/`).
