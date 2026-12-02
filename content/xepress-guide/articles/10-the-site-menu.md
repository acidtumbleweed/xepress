The site menu is the map of your site: the handful of places a visitor can always reach. xepress keeps one menu for the whole site, which you arrange in the admin. Themes decide where it appears and how it looks.

## Where it lives

Open **Pages → Menu**. On the left is the menu as a list. On the right (on a wide screen) is a **live preview** of your site, updated as you change things, so you see the menu in your theme before saving.

## What can be in it

Each item is one of four kinds:

- **Home**: the front page, wherever it is. It points to `/`, which shows your chosen front page or the latest articles.
- **A page**: one of your pages. If you rename the page or change its address, the menu follows, because it stores *which* page, not its address. Draft pages are left out until they're published.
- **A category**: a category's page. It follows renames, like pages. See [Organising articles with categories](article:organising-with-categories).
- **A link**: any address you type. Use another site (`https://…`), a path on this one (`/article/hello`), an anchor (`#contact`) or an email (`mailto:…`). Addresses are checked: `javascript:` and other unsafe schemes are refused.

Add items with the controls under the list: **+ Page** and **+ Category** with a choice of which, and **+ Link** with a label and an address. Pages you publish with **Show in the menu** ticked are added on their own.

## Arranging

- **Drag** an item by its handle to move it.
- **→** puts an item *under* the one above it, making it part of that item's sub-menu. **←** brings it back to the top level.
- Each item's **label** can be changed: the menu says "About" even if the page is called "About this site". Leave a page's or category's label empty to use its own name.
- **×** removes an item from the menu. It removes only the link, never the page or category.

Sub-menus go **one level deep**: a top-level item and the items under it. Deeper menus are hard to use on phones and hard to scan anywhere, so xepress doesn't offer them.

Save with **Save menu** or **Ctrl+S**.

## How themes show it

The menu appears wherever a theme puts the **Site menu** block, set up in **Appearance → Layout**. The block has two styles:

- **A row**: items side by side, with sub-menus that drop down on hover or tap. Made for a header.
- **A list**: items one under another, with sub-menus indented. Made for a sidebar or a footer.

The default theme puts a Site menu block, as a row, in its header region. Broadsheet draws the menu as its section bar under the masthead. Themes can also print the menu directly in their templates with `{menu}` (the menu's items, with `label`, `url`, `current` and `children`), so a theme author has full control. See [Layouts: regions and blocks](article:layouts-regions-and-blocks) and [Making a theme from scratch](article:making-a-theme).

The item for the page a visitor is on is marked as current, so themes can highlight it.

## A good menu

- **Keep it short.** Five to seven top-level items is plenty. Everything else can live in sub-menus, in a sidebar block or in the text.
- **Name things the way readers think of them.** "Writing" beats "Blog archive", and "Contact" beats "Get in touch with me today".
- **Use categories for sections.** A category in the menu with its sub-categories under it gives readers a table of contents that updates itself as you publish. This site's *The guide* menu works that way.
- **Put Home first**, unless your site's name in the header already goes home (it does in both built-in themes) and you need the space.

## The menu in content files

Content files carry the menu too, with items pointing to pages and categories by slug and to links by address, so a whole site's navigation moves with its content. See [Importing and exporting content](article:importing-and-exporting-content).

Next chapter: [Media](category:xepress-media), starting with [The media library](article:the-media-library).
