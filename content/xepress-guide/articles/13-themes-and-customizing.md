A theme decides everything a visitor sees: the page's structure, its typography, its colours, where the menu sits, whether there's a sidebar. In xepress, a theme is also something you can **change without code**. Each theme says which of its parts the owner may adjust, and xepress turns that into a form with a live preview. This article covers choosing a theme, customizing it, and the different kinds of theme you'll meet in **Appearance**.

## The Appearance page

**Appearance** shows every theme on the site as a grid of cards, with **your site's theme** first. Each card shows the theme's picture, name, version, author and description, with buttons:

- **Activate**: make it the site's theme. Everyone sees the change at once.
- **Preview ↗**: open your site in this theme, without activating it. Only you see it, because the preview is a `?preview=<theme>` added to the address, which works only while you're signed in. Click around: every page, article and category is drawn in that theme.
- **Customize**, **Layout** and **Edit files**, for the active theme (and for others, from **More ▾**).
- **Make a copy to change**, **Download .zip**, **Rebuild** and, for themes you added, **Delete**.

If a theme's last build failed, its card says so in red, with the error. The site keeps using its last good build in the meantime. See [Editing a theme in the browser](article:editing-a-theme-in-the-browser).

## Three kinds of theme

**Built-in themes** ship with xepress, in its `themes/` folder: *xepress Default*, *Broadsheet* and *Reference*. They're **read-only** in the admin. You can customize them and arrange their layout, but not edit their files, so an update to xepress can safely update them too.

**Copies** are made with **Make a copy to change** (or **New theme**, which copies the default). A copy lives in `storage/themes/`, has its own name, and is yours to edit in the browser.

**Uploaded themes** are `.zip` files added with **Upload a theme…** (also under **Plugins**). xepress opens each file, accepts only what a theme may contain (no PHP, no server configuration, nothing outside the expected folders), builds the theme, and adds it only if it builds. See [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe).

## Customizing

**Customize** opens the active theme's settings: a form on the left and your site on the right. Every change is shown in the preview **as you make it**. Colours, fonts and sizes update instantly, and other settings redraw the page. Visitors see nothing until you press **Save** (or Ctrl+S).

What you can change depends on the theme, because each theme lists its own settings. They come in a handful of kinds:

| You get | For example |
|---|---|
| a colour picker | the accent colour, the background, the text |
| a font from a list | headings in a transitional serif, text in a humanist sans |
| a slider with a unit | the text size in pixels, the content width |
| a choice from a list | sidebar on the left or the right; cards, a list or a grid |
| a switch | show the author; a drop cap on the first paragraph |
| a line or several lines of text | the front page's heading and the text under it |
| rich text | a short formatted note |
| an image from the media library | a banner behind the front page's heading |
| a link, or a list of links | a "Subscribe" address; social links |

Everything you enter is checked against its kind before it's saved: a colour must be a colour, a number stays between its limits, a link must be a safe address, and rich text is cleaned like an article. A theme can't be broken, or made unsafe, from this form.

### Fonts

Font settings choose from a built-in list of **font stacks**, families of fonts that every computer has some version of: *System UI*, *Transitional serif*, *Old style serif*, *Humanist sans*, *Geometric sans*, *Classical humanist*, *Neo-grotesque*, *Didone*, *Slab serif*, *Handwritten* and *Monospace*. Nothing is downloaded from a font service, so pages stay fast and private, and each visitor's computer uses the best match it has.

### Additional CSS

Under every theme's settings is **Additional CSS**, a box for your own CSS, added after the theme's. Each colour, font and size setting is also a CSS variable (the accent is `var(--theme-accent)`), so your rules can follow the settings:

```css
.post-title { color: var(--theme-accent); letter-spacing: -0.01em; }
blockquote { border-left: 4px solid var(--theme-accent); }
```

Additional CSS is data, not theme code, so it doesn't need a password confirmation. It's kept per theme: switching themes and back finds it again.

### Starting over

**Back to the theme's defaults** returns every setting to what the theme ships with (after asking). Your layout and other themes' settings aren't touched.

## The three built-in themes

**xepress Default** is a calm, readable blog. Its settings:

- **Colours**: accent, page background, cards and header, text, and **Dark mode** (follow the visitor's device, always light or always dark).
- **Type**: heading and text fonts, text size.
- **Layout**: content width, sidebar side, the article list as cards, a simple list or a grid, and where the footer sits on short pages.
- **Front page**: the big heading and the text under it, a banner image, and how much to darken it.
- **Articles**: show the author, the reading time, and links to the older and newer article.

Its regions are the header menu, the front page's top, a sidebar and the footer.

**Broadsheet** is a newspaper front page: a masthead with the date, a lead story, columns of stories and a rail of blocks beside them. Its settings cover **paper and ink** (with an optional *night edition*), headline and text type, the masthead (motto, today's date, an ornament, rules), the front page (run the newest article as the lead story, how many columns, kickers above headlines) and articles (a drop cap, the rail beside articles). Its regions are the section bar, a notice under the masthead, the rail and the footer.

**Reference** is for documentation. A slim header bar carries the site's name and a section name ("Docs"). A **contents tree** on the left lists your categories as folding branches with their articles inside: the branch you're in opens on its own, the article you're reading is marked, and a filter box narrows it to titles with the words you type. The article sits in a readable column under **breadcrumbs**, and on wide screens an **In this article** outline on the right lists its headings and marks the one you're reading. A few things make technical writing easier to read:

- A quote that starts with **Note:**, **Tip:**, **Important:**, **Warning:** or **Caution:** becomes a coloured box with that label.
- Code blocks get a **Copy** button, and headings a `#` link to share a section.
- Tables, inline code and keyboard keys are styled for reference pages.

Its settings cover the accent, the header bar (light, dark or in the accent), dark mode, text and code fonts, the logo and section name, the widths of the contents and the text, the filter box, the outline (headings, headings and sub-headings, or off), what articles show (date, reading time, previous and next) and the front page's banner and *Get started* button. Its regions are the header links, the contents, the front page, beside the article and the footer. On a phone, the contents becomes a drawer behind the ☰ button.

## Settings belong to the theme

Each theme keeps its own settings, layout and Additional CSS. Activate Broadsheet, set it up, switch back to the default: both remember how you left them. This is why Admin → Settings holds so little. Anything about *looks* belongs with the theme it was made for.

Next: [Layouts: regions and blocks](article:layouts-regions-and-blocks).
