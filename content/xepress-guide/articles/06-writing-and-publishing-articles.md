Articles are the heart of most sites: the posts, essays, notes and guides that make up the stream of your writing. This article covers an article's life, from first draft to published (or scheduled) piece, and explains every setting that shapes how it appears.

## Starting an article

Press **✎** in the admin bar from anywhere, or **New article** on the articles list. The editor opens with the cursor in the title. Type the title, press Tab, and start writing.

An article has two parts:

- **The text**, written in the rich-text editor on the left. Everything about it is covered in [The editor, button by button](article:the-article-editor).
- **The settings panel** on the right: publishing buttons, the cover image, the category, the publish date, the address and the summary. **Hide settings** at the top folds the panel away for a wider writing area. The editor remembers your choice.

## Draft, published, scheduled

Every article is in one of three states. The articles list counts each one and shows it as a coloured tag on each row.

**Draft.** Visible only to you, in the admin. **Save draft** keeps your work without showing it to anyone. A draft has no public address yet: visiting it gives the site's "not found" page, so nothing leaks before you're ready. To see a draft as it will look, press **Preview** in the editor (your unsaved changes too) or **View as saved**, or **Preview** next to it in the list of articles: it opens in your theme, for you and the people who can edit it.

**Published.** Visible on the site, in the front page's list, in its category, in the *Recent articles* block and between its neighbours. Pressing **Publish** does this. Once an article is published, the buttons become **Update** (save the changes, still published) and **Unpublish** (take it back to draft).

**Scheduled.** A published article with a publish date in the future. It's saved as published but stays invisible until that moment, and then appears on its own. No background job runs: every page view asks the database for articles "published, and dated now or earlier", so it simply starts being included. The articles list tags it *scheduled* until then.

The same buttons appear at the end of the editor's toolbar as icons (an upward arrow to publish, a tick to update, a disk to save a draft, a downward arrow to unpublish), so you can publish from fullscreen. **Ctrl+S** (**⌘S** on a Mac) saves *without* changing the state: a draft stays a draft, a published article stays published.

## The publish date

Leave **Publish date** empty and xepress uses the moment you press **Publish**. Fill it in to:

- **schedule** an article, with a date in the future;
- **backdate** an article, for example when moving old writing from another site, so it sorts where it belongs;
- **reorder**: articles are listed newest first by this date (unless their category says otherwise), so changing it moves an article in the list.

Times are in **UTC**. The field says so, because a server, a visitor and a writer can each be in a different time zone, and the database must have one answer. If you're in New York (UTC−5) and want 9 AM, enter 14:00.

## The address

Each article lives at `/article/<slug>`. Leave **URL** empty and xepress makes the slug from the title: "Ten Things I Learned in Lisbon!" becomes `ten-things-i-learned-in-lisbon`. Letters are lower-cased, accents are simplified, and anything that isn't a letter or a number becomes a hyphen. If another article already has that slug, a number is added (`-2`, `-3`…), so two articles never share an address.

Type your own slug for a shorter or more lasting address. Changing a published article's slug changes its address, and links to the old one break, so decide early.

## The summary

Lists of articles (the front page, category pages, feed pages) show a short summary under each title. Write one in **Summary**, or leave it empty and xepress uses the start of the article's first paragraph, cut at a word boundary. A written summary is almost always better: it's your chance to tell a reader why this piece is worth their time, and themes may use it in link previews too.

## The cover image

**Choose image** opens the media library. Pick an image or upload one. The cover appears at the top of the article and beside it in lists, depending on the theme: the default theme shows it on cards, and Broadsheet makes it the lead story's picture. **Remove** takes it off without deleting the file.

With no cover, some themes use the first picture in the article for lists.

## The category

**Category** files the article in one category (or none). Categories have their own pages, can sit in the menu, and can each have their own order. A guide like this one is listed oldest first, so it reads from the beginning. See [Organising articles with categories](article:organising-with-categories).

## Words, reading time and the list

Under the panel, the editor shows the word count and when you last saved. On the site, the default theme turns the word count into a reading time (about 200 words a minute), if you leave **Show the reading time** on in Customize.

The articles list in the admin shows the same information at a glance: title, address, category, words and state. It's sorted by last change, so what you're working on is at the top. Use the category filter to see one category at a time.

## Neighbours

At the end of a published article, themes can link to the **older and newer** articles. When the article has a category, its neighbours come from the same category, in that category's order. So the end of each chapter in this guide leads to the next one, not to whatever happened to be published around the same time.

## Deleting

**Delete article**, under the editor, removes it for good after asking. There's no bin. If you might want it back, **Unpublish** it instead. Pictures the article used stay in the media library.

Next: [The editor, button by button](article:the-article-editor).
