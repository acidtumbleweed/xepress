The admin is where you run your site. It's a set of plain pages, each compiled ahead of time like the rest of xepress, built with the Bulma CSS framework and readable in light or dark mode (it follows your device). This article visits every section, explains what it's for and how the sections relate, and points to the article that covers each in depth.

## The bar at the top

From left to right:

- **The site's name**, which takes you to the articles list.
- **✎**, a round button that starts a new article from anywhere. Most visits to the admin are to write, so writing is always one click away.
- **The sections**, in four groups. Point at a group (or tap it) to open its menu; clicking its name goes to its first section:
  - **Content**: Articles, Pages, Media.
  - **Community**: Comments, Reports, Messages, People.
  - **Analytics**.
  - **Site**: Appearance, Plugins, Settings, Tools (and Sites, on the main site).

  You only see the sections your role covers ([People, roles and bans](article:people-roles-and-bans)); a group left with one section is a plain link. Numbers in brackets are things waiting for you: comments to approve, open reports, new messages. A group shows the total of its sections, as in **Community (3)**.
- **View site**, which opens the public site in a new tab.
- **Sign out**.

Plugins can add their own pages. They appear under **Plugins**, so the bar stays short.

## Articles

The articles list shows everything you've written, most recently edited first, with counters for **published**, **drafts**, **scheduled** and the total. Each row shows the title, its address, its word count, its category and its status, with buttons to edit, view and delete.

Two tabs sit above the list: **Articles** and **Categories**. Categories group articles (one category per article, with one level of sub-categories). Each has its own page on the site. When you have categories, a filter above the list shows one category at a time. See [Organising articles with categories](article:organising-with-categories).

Opening an article (or pressing ✎) opens **the editor**: the title, the text in a full rich-text editor, and a settings panel with the cover image, category, publish date, address and summary. [The editor, button by button](article:the-article-editor) is the complete tour.

## Pages

Pages are content that isn't part of the stream of articles: About, Contact, a portfolio, a page of links. A page can also be an **article feed**: an introduction, then the latest articles (all of them, or one category's) with pages to browse. Any published page can be the **front page**.

The **Menu** tab arranges the site menu: Home, pages, categories and links, dragged into order, with sub-menus one level deep, and a live preview of the site beside it. See [Pages, feeds and the front page](article:pages-and-the-front-page) and [Building the site menu](article:the-site-menu).

## Media

The media library holds every picture and file you've uploaded, in folders if you like. It works like the file manager on your computer: a folder tree, an address bar, icons or a details list, drag and drop, right-click menus, keyboard shortcuts and search. The editor's **Media** button and every image picker in the admin browse the same library. See [The media library](article:the-media-library) and [Folders, and the file manager](article:media-folders).

## Appearance

Everything about how the public site looks:

- **Themes**: choose the active theme, preview any theme before switching, copy a theme to make it your own.
- **Customize**: the active theme's settings (colours, fonts, sizes, images, options) with a live preview.
- **Layout**: the theme's regions (header menu, sidebar, footer…) and the blocks in them.
- **Edit files**: a theme's templates and CSS in a code editor, compiled on save (copies and installed themes only; the built-in ones are read-only).

See the [Appearance](category:xepress-appearance) chapter.

## Plugins

Plugins installed on the site, each with a switch, its settings, its own admin pages, and a delete button for installed ones. You can install a plugin from a `.zip` here. Switching a plugin on, or installing one, asks for your password if you haven't confirmed it in the last fifteen minutes.

The same section is where themes are shared: submit a theme as a `.zip` (checked file by file and built before it's added), or download any theme to pass it on. See [Plugins](category:xepress-plugins).

## Tools

The commands behind `bin/xepress`, as buttons: **Build**, **Check the installation**, **List themes**, **Database status**, **Upgrade the database**, **Check the schema files**. Each shows its output on the page.

**Import & export** moves a site's content in and out as a `.json` or `.zip`. The **log** at the bottom records every change to code and every import: theme files saved, added and deleted (with fingerprints), themes and plugins installed or switched on, password confirmations (failed ones included) and content imports, each with when and from which address.

See [Tools and the command line](article:tools-and-commands) and [Importing and exporting content](article:importing-and-exporting-content).

## Settings

The site's title, its tagline, how many articles the front page lists at a time, and whether anyone can sign up. Your own name, picture and password are on your account page (your name at the top right). That's all, on purpose: settings about how things *look* live with the theme, so they move with it.

## Habits that help

- **Ctrl+S** (or **⌘S**) saves in the editors, the theme editor and the menu editor, without leaving the page.
- Most forms disable their button while they work, and the result appears at the top of the next page: green for done, yellow for "done, but look at this", red for "nothing changed".
- Anything destructive (deleting an article, a category, a theme or a file) asks first.
- While signed in, add `?preview=broadsheet` (or any theme's id) to any page of your site to see it in another theme without switching.

Next chapter: [Writing](category:xepress-writing), starting with [Articles: drafts, publishing and scheduling](article:writing-and-publishing-articles).
