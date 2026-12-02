Customizing changes how a theme looks. **Layout** changes what's on the page around your writing: the menu in the header, an "About me" in the sidebar, the latest articles, a banner, a call to action in the footer. xepress does this with **regions** and **blocks**. This article explains both, goes through every kind of block, and shows how to make a block appear only where you want it.

## Regions

A region is a place in the theme where blocks go. The theme decides which regions it has and where they are. You decide what goes in them.

- **xepress Default**: *Header menu* (beside the site name), *Front page top* (under the big heading), *Sidebar* (a column beside the articles: leave it empty for one wide column) and *Footer*.
- **Broadsheet**: the *section bar* under the masthead, a *notice* under it, the *rail* beside the stories, and the *footer*.
- **Reference**: the *header links*, the *contents* on the left, the *front page* under its banner, *beside the article* (under its outline) and the *footer*.

An empty region simply isn't drawn. The default theme's sidebar is the clearest example: put a block in it and the page grows a second column, take the last one out and the page is one column again.

## The Layout page

**Appearance → Layout** shows the theme's regions as boxes on the left, each with its name and a line about where it appears, and your site on the right. As in Customize, the preview updates while you work, and nothing reaches visitors until **Save layout** (or Ctrl+S).

- **Add a block**: choose its kind from the list at the bottom of a region and press **Add**.
- **Change a block**: click it to unfold its settings.
- **Reorder**: drag a block up or down in its region.
- **Move to another region**: drag it into the other box.
- **Remove**: the ✕ on the block.
- **Back to the theme's layout**: the arrangement the theme ships with.

## The blocks

### Site menu 🧭

The site's menu, arranged in **Pages → Menu**. **Show as** *a row*, with sub-menus that drop down (for a header), or *a list*, with sub-menus indented (for a sidebar or footer). See [Building the site menu](article:the-site-menu).

### Text ¶

A heading and some text: an introduction, an "about me", a notice, opening hours. The text is rich (links, bold, lists) and cleaned like an article.

### Links ☰

A list of your own links, one per line as `Label | URL`:

```
Mastodon | https://example.social/@me
GitHub | https://github.com/me
Contact | /contact
```

Use `/path` for pages on your site: xepress adds the site's base, so links keep working if the site lives in a sub-folder. Show them as *a list*, *a row* or *buttons*.

### Recent articles 🕑

The newest published articles: a title, how many (1 to 10) and whether to show dates.

### Categories 🗂

Every category with a link to its page, sub-categories under their category. Options show how many articles each has, and whether to list categories with nothing published yet. This site's sidebar "The guide" is a Categories block. See [Organising articles with categories](article:organising-with-categories).

### Contents tree 📑

Documentation-style contents: each category is a branch that folds open, with its articles inside in the category's own order, and its sub-categories as branches within it. The branch holding the page you're on starts open, with that page marked. Tick **Categories** to choose which to show, the way you pick categories for the menu: none ticked shows every category, and ticking **just one** shows it like a book, its own articles first and its sub-categories as the chapters. **Open every branch** starts them all open. The *Reference* theme puts one in its contents column.

### Image 🖼

A picture from the media library, with an optional caption, an optional link (where a click goes) and **Full width** to stretch it across the region. Use it for a banner, a portrait in the sidebar or a badge in the footer.

### Call to action ➜

A short pitch with a button: a title, a line of text, the button's label and its link. "Subscribe to the newsletter", "Hire me", "Buy the book".

### Blocks from plugins

Plugins can add their own blocks. The bundled *World clock* adds a clock and *Magic cards* adds a card, each listed with an icon and a description. See [Placing components in articles and pages](article:components-in-your-writing), since a plugin's components work both in your text and as blocks.

## Showing a block only on some pages

Every block has a **Show on** setting:

| Show on | The block appears |
|---|---|
| Every page | everywhere (the default) |
| Front page only | on the home page (or the page chosen as front page) |
| Articles only | on single articles |
| Pages only | on pages, feeds and category pages |
| Every page but the front page | everywhere else |

This lets one region do different jobs. A blog's sidebar might show *Recent articles* on the front page and *Categories* everywhere else, so a reader who's already inside a series sees where they are.

## Safe by design

Everything you type into a block is checked like a theme setting: rich text is cleaned, links must be safe addresses, numbers stay in their range, and images must come from the library. Blocks are **data**, not code, so changing the layout never needs a password confirmation, and it can't break the theme's build.

## For theme authors

A theme declares its regions and a starting layout in its `theme.json`, and draws a region in its templates with `<region blocks="{layout[sidebar]}" />`. Every block is drawn as a `<section class="block block-TYPE">`, so a theme styles blocks with plain CSS, or replaces how they're drawn entirely with an override. [Making a theme from scratch](article:making-a-theme) covers it.

Next: [Editing a theme in the browser](article:editing-a-theme-in-the-browser).
