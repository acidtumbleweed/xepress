Not everything on a site is part of the stream of articles. An About page, a contact page, a list of your projects or a "start here" page each stand on their own and stay put. xepress calls these **pages**. A page can also be an **article feed**, which lets you build a blog page, a news page or a page for one category. And any page can become the **front page**.

## Pages and articles: the difference

| | Articles | Pages |
|---|---|---|
| Address | `/article/<slug>` | `/<slug>` |
| Has a date, appears in lists | yes | no |
| Category | one, optionally | none (a feed page can *show* some) |
| Neighbours (older/newer) | yes | no |
| Menu | through its category | directly |
| Typical use | posts, essays, chapters | About, Contact, a blog page, the front page |

Pages have short addresses because they're meant to be typed and remembered: `/about`, `/contact`, `/projects`.

## Writing a page

**Pages → New page** opens the page editor. It looks like the article editor (the same rich-text editor, with pictures, tables, video and components), plus a few choices of its own.

### What kind of page

- **A page**: just its own content.
- **An article feed**: an introduction you write (or none), followed by the latest articles with pages to browse. Under **Articles from**, tick the categories it lists: their articles and their sub-categories' are shown. One category keeps the order it's set to, several are listed newest first, and none ticked lists every article. **Articles per page** overrides the site's setting for this feed. Use `0` to keep the site's.

A feed page is how you make a site where the front page is a welcome page and the blog lives at `/blog`. Or a page called "Recipes" that's really the *recipes* category with a friendly introduction on top, or an "Updates" page that gathers *news* and *releases* in one stream.

### Address and description

**URL** is the slug: `/about`. Leave it empty to make it from the title. Some words are reserved because the site already uses them: `admin`, `article`, `category`, `install`, `uploads`, `plugins` and a few more. If you pick one, xepress adds a number.

**Description** is a sentence about the page, for search engines and link previews. Themes may show it under the title.

### Show in the menu

Tick **Show in the menu** and the page is added at the end of the site menu when published. Rename it or move it there afterwards. Drafts never appear in the menu, even when ticked: the menu shows only pages visitors can open.

### Use as the front page

Tick **Use as the front page** and this page replaces the usual home page (the list of latest articles). Only one page can be the front page: ticking it on another moves the role. It must be **published**, so a draft can't accidentally replace your home page. Unticking it, or unpublishing or deleting the page, brings back the usual home page.

The front page's own address (`/welcome`, say) still works, but the site's root, `/`, is where it's shown. In the menu, the *Home* item points to the front page.

### Draft and published

Pages are drafts or published, like articles, with the same buttons. A draft page's address shows "not found" to visitors.

## The pages list

**Pages** lists every page with its address, its kind (page or feed, with the category it shows), its state and whether it's in the menu or the front page. The **Menu** tab beside it arranges the menu. See [Building the site menu](article:the-site-menu).

## How themes draw pages

A theme draws a page with its *page* template, if it has one. Both built-in themes do. A plain page gets the title, description and content. A feed page gets the introduction followed by its article list, using the theme's own article cards. Category pages use the same template. A theme without a page template still shows pages, using a simple fallback that adopts its layout and colours. See [Making a theme from scratch](article:making-a-theme).

## Ideas

- **A classic blog**: no front page, so the home page lists the latest articles, plus About and Contact pages in the menu.
- **A welcome page with a blog**: a front page that introduces you, and a feed page called *Writing* at `/writing`.
- **A guide**, like this site: a front page that explains the guide and links its chapters, the categories in the menu, and the sidebar's *Categories* block for navigation.
- **A magazine**: a feed page for each section (each a category), all in the menu, with the home page as the newest of everything.

Next: [Building the site menu](article:the-site-menu).
