As a site grows, one long stream of articles stops being enough. Readers want "everything about travel" or "chapter three of the guide", and you want to keep a series together. **Categories** do this. Each article belongs to at most one category, categories can have sub-categories one level deep, and each category has its own page, its own order and a place in the menu.

This guide is itself built with categories. There's one category called *The xepress guide*, with a sub-category per chapter, each listed oldest first so it reads in order.

## Why one category per article

Some systems let an article sit in any number of categories. xepress chose one, for three reasons:

- **Neighbours stay meaningful.** The "older" and "newer" links at the end of an article stay inside its category, so a series or a guide reads straight through. With several categories there'd be no single "next".
- **Import and export stay clean.** You can [Importing and exporting content](article:importing-and-exporting-content) from a content file. With one category per article, it's always clear whether an article is included.
- **Simple to reason about.** Where does this article live? In one place.

Cross-cutting labels ("beginner", "video") are the job of tags, which are on the roadmap.

## Managing categories

Open **Articles → Categories** (the tab beside Articles). The page lists every category with its sub-categories under it, and shows how many articles each has (published, and in total when some are drafts).

To add one, fill in the form under the list:

- **Name**: what readers see, in menus, on the category's page and beside articles.
- **URL**: the slug in `/category/<slug>`. Leave it empty to make it from the name. Slugs are unique across all categories.
- **Inside**: *nothing* for a top-level category, or the top-level category it belongs under. One level only: a sub-category can't have its own sub-categories. This keeps menus and pages readable, and it's enforced, not just suggested.
- **Order**: how the category's page lists its articles: **newest first** (a blog, news), **oldest first** (a guide, a story told in parts, a course) or **by title** (a glossary, reference pages).
- **Position**: where it sorts among its siblings in lists and in the categories block (smaller first). Equal positions sort by name.
- **Description**: shown at the top of the category's page, a sentence or a paragraph about what's in it.

Each row has **Edit** (it unfolds in place) and **Delete**.

### Deleting a category

Deleting never deletes articles. Its articles move to its **parent category** if it had one, or become uncategorised. Its sub-categories become top-level categories. Nothing on the site breaks except the category's own address.

## Filing articles

In the editor's settings panel, **Category** lists every category, with sub-categories shown as "Parent › Child". Choose one and save. On the articles list, the **category filter** shows one category at a time, or the articles that have none.

## The category page

Every category has a page at `/category/<slug>`. It shows:

- the category's name, and above it a link to its parent for a sub-category;
- its description;
- links to its sub-categories, if it has any;
- its published articles, in the category's order, with pages to browse when there are more than fit on one.

**A parent's page includes its sub-categories' articles.** The page for *The xepress guide* lists every chapter's articles, in order, while each chapter's page lists only its own.

Themes draw category pages with their *page* template, the same one used for pages. The default theme shows the parent link above the title, and Broadsheet shows it as a small kicker in the newspaper style.

## Categories on the site

- **Beside each article**: the default theme shows the category in the article's details line, linked to its page. Broadsheet uses it as the kicker above the headline.
- **The menu**: add a category to the site menu in **Pages → Menu** with **+ Category**. See [Building the site menu](article:the-site-menu).
- **The Categories block**: a block for any theme region that lists every category (with its sub-categories) and optionally how many articles each has. It's the sidebar's "The guide" list on this site. See [Layouts: regions and blocks](article:layouts-regions-and-blocks).
- **Feed pages**: a page that lists articles can be limited to one category. See [Pages, feeds and the front page](article:pages-and-the-front-page).

## Linking to a category

In an article or a page, link to a category's address (`/category/travel`). In a content file written by hand, write `category:travel` as the link. It's turned into the right address when imported, even on a site installed in a sub-folder.

## Categories in content files

Content files carry categories too: their names, slugs, parents, order, position and description, and each article's category. When you import, you can choose **which categories' articles** to bring in. That's how a site can import just this guide (the `xepress` category and its chapters) and nothing else. [Importing and exporting content](article:importing-and-exporting-content) shows how.

Next: [Pages, feeds and the front page](article:pages-and-the-front-page).
