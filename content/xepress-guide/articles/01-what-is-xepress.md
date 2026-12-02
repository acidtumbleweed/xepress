xepress is a content management system for people who want to write and publish without running a small data centre to do it. It gives you a rich editor, a media library, pages and a menu, real themes you can change without code, and plugins that add new kinds of content. All of it runs from one folder of PHP and one SQLite file.

This article explains what xepress is and why it is built the way it is. If you only want to get it running, skip ahead to [Installing xepress on your computer](article:installing-xepress-locally). Come back here when you want to know why things work the way they do.

## The short version

- **Small.** A single PHP application with no database server, no build tools for its JavaScript, and no background workers. The database is one file, and copying the folder copies the site.
- **Fast.** Every screen, in the admin and on the public site, is a template compiled *ahead of time* into plain PHP. A public page renders in about a tenth of a millisecond, and the whole request, database included, takes under one.
- **Safe by default.** Everything printed is escaped. Every form carries a CSRF token. Every article is sanitized on save. Uploads are checked by their real content. Changes to code (themes and plugins) need your password again. None of this is a setting you have to remember to turn on.
- **Yours to shape.** Themes decide everything visitors see, and owners arrange and customize them in the browser. Plugins add components that you place inside your writing. Content can be imported and exported as plain files, so it is never locked in.

## Compiled, not interpreted

Most PHP template engines read a template on every request, or cache a half-processed version of it, and work out at run time which parts are markup and which are data. xepress is built on [phpxe: the compiler underneath](article:phpxe-the-template-compiler), which does all of that work once, at build time. A template such as

```html
<h1>{site[title]}</h1>
<foreach collection="{articles}" as="article">
    <theme-article-card article="{article}" />
</foreach>
```

becomes an *assembly*: a flat list of instructions (write this markup, print this value, repeat this part for each article) saved as a PHP file. On each request, a tiny runtime runs straight through it. Components (`<theme-article-card>`) are resolved at build time too, so a request never goes looking for a file or parsing a tag.

This compile step has consequences you will meet throughout this guide:

- When you change a theme in the browser, saving *compiles* it. If the template has a mistake, the compiler says so, with the file and line, and **the site keeps running on the last good build**. A typo can't take your site down.
- Templates can't contain PHP. phpxe refuses `<?php` outright and escapes every value it prints. A theme can make your site ugly, but it can't run code on your server.
- The admin itself is compiled the same way. `php bin/xepress build` (or **Build** in Admin → Tools) rebuilds everything, and `composer install` does it for you.

## One file of data

xepress stores everything in SQLite: articles, pages, categories, the media library's records, settings, users and the admin log. SQLite is not a toy. It is the most widely deployed database in the world, and for a site written by one person or a small team it is often faster than a separate database server, because there is no network between the application and its data.

It also makes the boring parts easy:

- **Installing** needs no database to create, no user to grant and no password to paste.
- **Backing up** means copying `storage/` (the database and configuration) and `public/uploads/` (your files).
- **Moving** a site means copying the folder.

The database lives in `storage/`, outside the folder the web server publishes, so it can never be downloaded by mistake. Its structure is managed by a careful system of [The database: baselines and patches](article:the-database-schema), which upgrades existing sites safely, with a backup first. The SQL is written to work on MySQL too, and MySQL support is on the roadmap.

## What you get

Here is the whole of xepress at a glance. Each item has its own chapter.

- **Articles** with drafts, publishing, scheduling, cover images, summaries and custom addresses, written in a full rich-text editor. See [Writing](category:xepress-writing).
- **Categories** with one level of sub-categories, each with its own page, its own order (newest first, or oldest first for a guide like this one) and a place in the menu.
- **Pages** that stand on their own (About, Contact) or list your articles (a blog page, a page for one category), and any of them can be the front page.
- **A site menu** you arrange by dragging, with one level of sub-menus.
- **A media library** with folders and sub-folders, which works like the file manager on your computer. Files keep their address wherever you file them, so nothing ever breaks. See [Media](category:xepress-media).
- **Themes**: two built in, copies you edit in the browser, and `.zip` files you install. Owners change a theme's colours, fonts and options with a live preview, and arrange its regions with blocks. See [Appearance](category:xepress-appearance).
- **Plugins** that add components to your writing and your theme, admin pages, settings and public addresses. Two ship as examples. See [Plugins](category:xepress-plugins).
- **Content as data**: import and export a whole site (or just some categories) as a `.json` or `.zip`, written by hand in Markdown if you like. This guide is one. See [Content as data](category:xepress-content).
- **Tools** to build, check and upgrade the site from the browser, and an admin log of every change to code. See [Running a site](category:xepress-running).

## What xepress is not (yet)

xepress is honest about its size. Today it is built for **one owner**: there are no roles or multiple authors yet. There are no comments, no tags (categories cover most of what tags are used for) and no RSS feed. Images are served as uploaded, without automatic thumbnails. These are on the roadmap. The architecture (a small core, plugins for the rest, content you can always export) is designed so that adding them doesn't mean rewriting what exists.

## How this guide is organised

The guide reads in order, from installing to the internals. Each chapter is a category, so you can also open the chapter you need:

1. [Getting started](category:xepress-start): installing, the installer and a tour of the admin.
2. [Writing](category:xepress-writing): articles, the editor, categories, pages and the menu.
3. [Media](category:xepress-media): the library and its folders.
4. [Appearance](category:xepress-appearance): themes, layouts and making your own.
5. [Plugins](category:xepress-plugins): using and writing them.
6. [Content as data](category:xepress-content): import, export and content packs.
7. [Running a site](category:xepress-running): commands, updates, backups and security.
8. [Under the hood](category:xepress-inside): requests, phpxe and the database.

Next: [Installing xepress on your computer](article:installing-xepress-locally).
