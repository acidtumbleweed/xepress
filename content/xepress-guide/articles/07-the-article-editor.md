xepress's editor is Jodit, a full rich-text editor, themed to match the admin in light and dark mode and wired into the media library and plugins. It is deliberately complete: every tool is visible (the toolbar wraps onto more rows on a narrow screen instead of hiding things in a "more" menu). This article goes through the toolbar group by group, then covers pictures, tables, video, components and what happens to your text when you save.

## The toolbar

### History

**Undo** and **Redo**, with the usual **Ctrl+Z** and **Ctrl+Y** (or **⌘Z** and **⌘⇧Z**).

### Text style

- **Paragraph**: turns the current block into a normal paragraph, headings 1–4, a quote or preformatted code. Use **Heading 2** for your sections and **Heading 3** below them. The article's title is already the page's top heading, so the article body shouldn't need Heading 1.
- **Font** and **Font size**: a different typeface or size for a selection. Use them sparingly. The theme chooses fonts and sizes for the whole site, and text that follows the theme changes when the theme changes.
- **Colour** (the brush): text colour and highlight.

### Inline formatting

**Bold**, *italic*, underline, strikethrough, superscript and subscript, and the **eraser**, which removes formatting from the selection. The eraser is the cure for text pasted from elsewhere that brought its own fonts and colours.

### Lists and alignment

Bulleted and numbered lists, **outdent** and **indent** (Tab and Shift+Tab inside a list make nested lists), **alignment** (left, centre, right, justified) and **line height**.

### Inserting

- **Link**: select text and add an address. Tick "open in new tab" for links that leave your site. Links get `rel="noopener noreferrer"` automatically.
- **Image**: insert a picture by address, or upload one.
- **Media**: the media library itself, with folders, search and uploads. Pick an image to insert it at the cursor (sized to at most 800 pixels wide), or any other file to insert a **download link** with its name.
- **Video**: paste a YouTube or Vimeo address and the player is embedded.
- **Table**: choose rows × columns from a grid.
- **Horizontal line** and **Special characters** (©, →, ½ and the rest).

### Tools

- **Find** (and replace).
- **Source**: the article's HTML. Handy for small fixes. Whatever you type is still cleaned on save (see below).
- **Fullscreen**: the editor fills the window. The publish and save buttons are at the end of the toolbar, so you can finish without leaving it.
- **Preview** (the eye): your changes as the site shows them, in another tab: your theme, its fonts, and every component (clocks, cards, decklists…) drawn for real. Nothing is saved; a bar at the top says it's a preview. The same **Preview** button sits under Publish.

### Components and plugins

If a plugin offers components, a **puzzle-piece** button appears, and plugins may add buttons of their own. See [Placing components in articles and pages](article:components-in-your-writing).

### Saving

At the very end are the save buttons as icons. Their names are in the tooltips. **Ctrl+S** saves at any time without leaving the page and without changing whether the article is published.

## Pictures

There are three ways in:

1. **Drag** image files from your computer onto the text, or **paste** a screenshot. They upload to the media library (into its top level) and appear where the cursor is.
2. **Media** in the toolbar, to use something already in the library or to upload into a folder first.
3. **Image**, for a picture by address.

Click a picture in the text to resize it by its corners, or open its properties (double-click) to set its alternative text, its size, a border, a link and whether text flows around it (float left or right). **Alternative text matters.** It's what screen readers say and what's shown if the picture can't load. The library remembers each file's alt text and fills it in when you insert it.

## Tables

Insert a table, then click in a cell to get a small pop-up with tools for that table: add or remove rows and columns, merge and split cells, align, and remove the table.

To format **several cells at once**, drag across them. They're highlighted in the admin's link colour. Bold, italic, sizes, lists and the rest then apply to *each* marked cell, not just one. (xepress adds this: the editor on its own would apply most of them wherever the cursor last was.)

## Video

**Video** takes a YouTube or Vimeo address (a watch link or a share link) and embeds the player. For your visitors' safety, xepress keeps only players from `youtube.com`, `youtube-nocookie.com` and `player.vimeo.com`. Any other `<iframe>` is removed when you save.

## Pasting

Text pasted from a web page or a word processor keeps its structure (headings, lists, links, bold), then passes through the same cleaning as everything else. If it brings unwanted fonts or colours, select it and press the **eraser**.

## What happens when you save

Before an article reaches the database, xepress cleans its HTML with an allowlist sanitizer:

- **Kept:** ordinary text markup (paragraphs, headings, lists, tables, links, images, quotes, code), figures and captions, `class` attributes, and inline styles limited to the properties the editor uses (alignment, colours, sizes, margins, borders, floats).
- **Removed:** scripts, event handlers (`onclick=` and the like), forms, unknown iframes, `javascript:` links, and style properties outside that list.
- **Plugin components** are stored as an empty placeholder with their settings, and drawn when the page is shown.

So there's nothing to be careful about when pasting. The worst a paste can do is look odd, and the eraser fixes that.

## Keys worth knowing

| Keys | What they do |
|---|---|
| Ctrl+S / ⌘S | save, staying on the page |
| Ctrl+B, Ctrl+I, Ctrl+U | bold, italic, underline |
| Ctrl+K | add a link |
| Ctrl+Z / Ctrl+Y | undo / redo |
| Tab, Shift+Tab (in a list) | indent, outdent |
| Shift+Enter | a line break inside the same paragraph |

Next: [Organising articles with categories](article:organising-with-categories).
