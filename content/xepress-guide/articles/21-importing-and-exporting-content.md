A site's content shouldn't be trapped inside it. xepress can **export** everything you've written (articles, pages, categories, media files, the menu, the site's settings and the theme's look) as a single file, and **import** that file into any xepress site. The same format can be written by hand, in Markdown, which the next article covers. This article explains what travels, how to import safely, and how to take only part of a file, such as one category.

## What's in a content file

- **Site settings**: title, tagline, articles per page, which page is the front page.
- **The theme**: which theme is active, its settings, its layout and its Additional CSS.
- **Media**: every file in the library, with its name, its description and its folder.
- **Categories**, with their parents, order, position and descriptions.
- **Pages** and **articles**, drafts included, with every setting: addresses, dates, summaries, covers, categories, feeds, the front page.
- **The menu.**

What's **never** in it: users, passwords, plugins and theme code. A content file is content, so it's safe to share, and importing one can't add code to a site.

## Three shapes

| Shape | Best for |
|---|---|
| a single `.json` | small sites, scripts, APIs. Media is inside, as base64 |
| a `.zip` | moving or backing up a whole site. `content.json` with the files it names beside it: pictures, Markdown |
| a folder in `content/` | **content packs** that ship with a site, like this guide. The installer and Tools list them by title |

A `.zip` and a folder are the same thing, one packed and one not.

## Exporting

**Admin → Tools → Import & export → Download .zip** (or **.json**). From the command line:

```bash
php bin/xepress content export                  # storage/exports/content-<date>.zip
php bin/xepress content export site.json        # one file, media inside
```

While exporting, every link to the site's own files, articles, pages and categories is turned into a **reference**: `media:logo`, `article:hello`, `page:about`, `category:news`. When the file is imported elsewhere (another domain, a sub-folder, a site without pretty addresses), each reference becomes the right address there. Nothing points back to the old site.

## Importing: check first

Importing is always two steps, so nothing happens by surprise.

**1. Check the file.** Choose a file (or a content pack) and press **Check the file**. xepress reads the whole file and changes **nothing**. It shows every page, article, category and media file, each marked as **new**, **already there** or **would be updated**, along with any problems:

- **Errors** stop the import: an article without a title, a reference to a media key that isn't in the file, a file the library won't accept, a sub-category of a sub-category.
- **Warnings** don't: a theme that isn't installed (its settings are skipped), a link to an article that's neither in the file nor on the site, a block from a plugin that's switched off.

**2. Import.** Choose what to bring in, then press **Import**:

- **Site settings**, **Theme**, **Menu** and **Pages**: a checkbox each. Untick what you want to keep as it is.
- **Replace them with the file's**: pages, articles and categories that already exist (same slug) are normally left alone. Tick this to overwrite them with the file's version, which is how you update a site from an edited file.
- **Articles from these categories**: shown when the file has categories (see below).

The import runs in one go. If anything fails halfway, **nothing is kept**: the database changes are rolled back and any stored files removed. Every import is recorded in the admin log.

## Importing only some categories

A content file can hold several independent sets of articles, each in its own category: a guide, news, release notes. When it does, the import screen lists them under **Articles from these categories**, all ticked. Untick the ones you don't want.

- Choosing a category brings its **sub-categories' articles** too, and every category those articles need, including a sub-category's parent.
- Articles in other categories are **left out**. Links to them stay as written, so they show as warnings.
- **(no category)** stands for the articles without one.

This guide is built for exactly that. Its articles all live under the category **xepress** and its eight chapter sub-categories, so any xepress site can import the guide on its own, without touching its settings, theme, menu or pages:

```bash
php bin/xepress content import xepress-guide --category=xepress --no-site --no-theme --no-menu --no-pages
```

In the admin, choose the *xepress guide* pack, press **Check the file**, untick *Site settings*, *Theme*, *Menu* and *Pages*, and leave **xepress** ticked.

## From the command line

```bash
php bin/xepress content import my-site.zip --dry-run    # check only
php bin/xepress content import my-site.zip              # import
php bin/xepress content import my-site.zip --update     # replace what's there
php bin/xepress content import xepress-guide            # a pack in content/
```

The other options are `--no-site`, `--no-theme`, `--no-menu`, `--no-pages`, `--category=a,b` (`none` = articles without a category), and `--base=/blog` to say where the site lives (`--base=/blog/index.php` without pretty addresses), so references become the right links. You rarely need it: xepress remembers the address it was installed at, and the one you last opened it at while signed in, and the import uses that (it prints which). On a server, run it as the web server's user: `sudo -u www-data php bin/xepress content import …`.

## At install time

The installer's **Start with** offers an empty site, every content pack in `content/`, or a file you upload. It runs the same import, and if the content has errors, it installs nothing. See [The installer and your first ten minutes](article:first-steps-with-xepress).

## Things to know

- **Media is never duplicated.** A file already in the library with the same name and content is reused.
- **Media is checked like any upload**: its type comes from its content, only the library's types are accepted, and each file can be up to 25 MB.
- **Bodies are cleaned** exactly like the editor's. A content file can't smuggle scripts into a page.
- **The author** of imported articles is whoever imports them (from the command line, the site's first user).
- **Plugin components** travel as placeholders. On a site with the same plugin switched on, they work as they did.

## Uses

- **Backups** that a person can read, and restore on any xepress version that reads the format.
- **Moving** a site to a new server or domain.
- **Staging**: write on your laptop, check it, then export and import to the live site with `--update`.
- **Shared content**: one file of documentation or legal pages imported into several sites, each keeping its own look.
- **Writing outside the admin**, in Markdown, in git, with a script. See [Writing a content pack](article:writing-a-content-pack).

Next: [Writing a content pack](article:writing-a-content-pack).
