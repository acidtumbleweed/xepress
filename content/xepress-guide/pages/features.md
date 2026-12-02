Everything xepress offers, in one place, with a link to the chapter that explains each part.

## Writing

- **A complete rich-text editor**: headings, lists, tables with multi-cell formatting, links, pictures, video from YouTube and Vimeo, special characters, find and replace, source view and fullscreen. Every tool is visible, and Ctrl+S saves without leaving the page. [The editor, button by button](article:the-article-editor)
- **Drafts, publishing and scheduling**: publish now, backdate, or set a future date and the article appears on its own. No background jobs needed. [Articles: drafts, publishing and scheduling](article:writing-and-publishing-articles)
- **Cover images, summaries and custom addresses** for every article, with word counts and reading times.
- **Categories** with one level of sub-categories, each with its own page, description, order (newest, oldest or by title) and place in the menu. Neighbouring-article links stay inside a category. [Organising articles with categories](article:organising-with-categories)
- **Pages** with short addresses, or **feed pages** that list the latest articles (of one category, if you like) under an introduction. Any published page can be the **front page**. [Pages, feeds and the front page](article:pages-and-the-front-page)
- **A site menu** you arrange by dragging, with home, pages, categories and links, sub-menus one level deep, and a live preview. [Building the site menu](article:the-site-menu)

## Media

- **One library** for every picture and file, shared by the editor, covers, theme settings and blocks.
- **Files checked by their contents**, not their names: images, PDFs, office documents, audio, video, ZIP and text.
- **A real file manager**: folders and sub-folders, a tree, an address bar, icons or details, sorting, search across every folder, drag and drop, cut and paste, right-click menus and keyboard shortcuts.
- **Folders that never break links**: they're virtual, so a file keeps its address wherever it's filed. [Folders, and the file manager](article:media-folders)

## Appearance

- **Three built-in themes**: a calm, readable blog, a newspaper front page, and a documentation site with a folding contents tree, breadcrumbs and an outline of each article.
- **Customize without code**: colours, fonts, sizes, images and options, each theme with its own, all with a **live preview** and nothing public until you save. Plus your own CSS, with every setting available as a CSS variable. [Choosing and customizing a theme](article:themes-and-customizing)
- **Layouts of regions and blocks**: menus, text, links, recent articles, categories, images, calls to action and plugins' components, each shown everywhere or only on some pages. [Layouts: regions and blocks](article:layouts-regions-and-blocks)
- **Theme code in the browser**: a code editor that compiles on save, reports errors with file and line, and never replaces a working theme with a broken one. [Editing a theme in the browser](article:editing-a-theme-in-the-browser)
- **Shareable themes** as `.zip` files, checked file by file and built before they're added. [Making a theme from scratch](article:making-a-theme)
- **Preview any theme** on any page with `?preview=<theme>` while signed in.

## Plugins

- **Components** that you place in articles, pages and theme regions, drawn live in the editor, arranged beside your text (on their own line, floated, side by side) at a width you choose. [Placing components in articles and pages](article:components-in-your-writing)
- **Settings, admin pages, public addresses, editor buttons, filters, scripts and styles**, plus an HTTP client with caching for other services. [What plugins are and what they can do](article:what-plugins-do)
- **Two bundled plugins**: a world clock and *Magic: The Gathering* cards. [World Clock and Magic: The Gathering](article:the-bundled-plugins)
- **A plugin API that keeps secrets out**: no database, sessions, passwords or configuration. Safe mode, automatic switch-off on failure, and change detection. [Writing a plugin](article:writing-a-plugin)

## Content as data

- **Export everything** (articles, pages, categories, media with folders, the menu, settings and the theme's look) as one `.zip` or `.json`, with links turned into portable references. [Importing and exporting content](article:importing-and-exporting-content)
- **Import with a check first**: see every change before it happens, choose what to bring in, all or nothing.
- **Import only some categories**, to add a guide or a section to an existing site.
- **Write content in Markdown**, with references to media, articles, pages and categories, and plugin components on their own lines. [Writing a content pack](article:writing-a-content-pack)
- **Start a site from a content pack** in the installer.

## Running a site

- **One folder and one file**: SQLite, no database server, backups by copying two folders. [Updates, backups and moving a site](article:updates-backups-and-moving)
- **Commands in the browser and the terminal**: build, check the installation, list themes, database status and upgrade. [Tools and the command line](article:tools-and-commands)
- **Self-applying upgrades**, with a backup first. [The database: baselines and patches](article:the-database-schema)
- **An admin log** of every code change, password confirmation and import.

## Safety

- **Escaping by default**, **cleaning on save**, **CSRF tokens on every form**, hardened session cookies and slowed-down password guessing.
- **Uploads that can never run as code.**
- **A code gate** for themes and plugins: a server switch, a recent password confirmation, and a log entry. [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe)

## Speed

- **Templates compiled ahead of time** by [phpxe](article:phpxe-the-template-compiler): about a tenth of a millisecond to render a page, under one for the whole request.
- **No JavaScript build step**, no framework on the public site: themes send just HTML and CSS.
