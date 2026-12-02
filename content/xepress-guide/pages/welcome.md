**xepress** is a small, fast content management system for people who want to write and publish without running a data centre to do it. It's one folder of PHP and one SQLite file, with a rich editor, a media library that works like your file manager, themes you change in the browser, plugins that add live content to your writing, and content you can always take with you.

Every page is a template compiled ahead of time by [phpxe](article:phpxe-the-template-compiler), so a page renders in about a tenth of a millisecond. Safety is built in, not switched on: everything printed is escaped, every article is cleaned, every form is protected, and changes to code need your password and leave a record.

## Start here

- **New to xepress?** Read [What xepress is, and why it's built this way](article:what-is-xepress), then [install it on your computer](article:installing-xepress-locally). It takes four commands.
- **Setting up a site?** [Install it on a server](article:installing-xepress-on-a-server), then spend [your first ten minutes](article:first-steps-with-xepress) making it yours.
- **Curious how it works?** Follow [one request from start to finish](article:how-a-request-works).

## The guide

Eight chapters, from the first command to the internals. Read them in order, or open the one you need:

1. **[Getting started](category:xepress-start)**: installing on your computer and on a server, the installer, and a tour of the admin.
2. **[Writing](category:xepress-writing)**: articles and their life from draft to published, the editor button by button, categories, pages and feeds, and the site menu.
3. **[Media](category:xepress-media)**: the library, what it accepts and how it keeps addresses stable, and its folders and file manager.
4. **[Appearance](category:xepress-appearance)**: choosing and customizing themes with a live preview, layouts of regions and blocks, editing theme code safely in the browser, and making a theme from scratch.
5. **[Plugins](category:xepress-plugins)**: what they can do, components in your writing, the two bundled plugins, and writing your own.
6. **[Content as data](category:xepress-content)**: importing and exporting whole sites or single categories, and writing content packs in Markdown.
7. **[Running a site](category:xepress-running)**: tools and commands, updates, backups and moving, and how xepress keeps a site safe.
8. **[Under the hood](category:xepress-inside)**: how a request becomes a page, the phpxe compiler, and the database's baselines and patches.

Or [see every chapter in one list](category:xepress).

## Made with itself

This site is a **content pack**: a folder of Markdown files and a short `content.json`, imported into xepress in one step. The guide's articles live in their own category, so any xepress site can import just the guide, without touching its own settings, theme or menu. [Writing a content pack](article:writing-a-content-pack) shows how it's done.
