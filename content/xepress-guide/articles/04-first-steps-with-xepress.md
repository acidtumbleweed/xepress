The installer is a single form, and the first few minutes after it decide how your site feels. This article goes through the form field by field, explains the **Start with** choice, and suggests a first round of settings that make a new site look like yours.

## The form

**Site title.** The name visitors see in the header and the browser tab. You can change it any time in Admin → Settings.

**Tagline.** An optional line under the title. Themes show it in different places: the default theme uses it as the front page's heading when you don't set one of your own.

**Your name.** Shown as the author of your articles, if the theme shows authors.

**Email.** What you sign in with. xepress doesn't send email, so it's only an identifier, but use a real one: future versions may need it for password resets.

**Password and Repeat password.** At least ten characters. The password is stored with PHP's `password_hash`, so not even the database holds it. Signing in also counts as confirming your password for the next fifteen minutes, which matters when you [Editing a theme in the browser](article:editing-a-theme-in-the-browser) right after installing.

## Start with

The last part of the form decides what the new site contains:

- **An empty site.** Nothing but a sample menu. Choose this when you'll write everything yourself.
- **A content pack.** xepress ships with packs in its `content/` folder, and the installer lists each by title and summary. This guide is one: choosing *The xepress guide* gives you every article in it, organised in categories, with a front page, a features page and a menu. It's the quickest way to see a full site.
- **Your own file.** A `.json` or `.zip` content file, exported from another xepress site or written by hand. [Importing and exporting content](article:importing-and-exporting-content) explains the format.

If the content can't be imported (a broken file, a missing picture), the installer installs *nothing*. It removes the new database and shows you what went wrong, so you never end up with a half-made site. Problems it can work around, such as a theme that isn't installed, are listed as notes on the first admin page.

The title you typed always wins over a content file's title. The tagline you typed wins when you typed one.

## Right after installing

You land in the admin, on the articles list. Here's a short first round that makes a site yours.

### 1. Look at it

Click **View site** at the top right. You're seeing the default theme with its default layout. Keep this tab open: you'll come back to it after each change.

### 2. Choose a theme and its colours

Open **Appearance**. Three themes ship with xepress:

- **xepress Default**: calm and readable, with warm colours, serif headings, an optional banner and an optional sidebar.
- **Broadsheet**: a newspaper front page, with columns, kickers above headlines and a rule-lined masthead.
- **Reference**: for documentation, with a folding contents tree on the left, breadcrumbs, and an outline of each article on the right.

Activate one, then click **Customize**. Every setting (accent colour, fonts, text size, width, the front page's heading and banner) updates a live preview beside the form. Nothing changes for visitors until you save. See [Choosing and customizing a theme](article:themes-and-customizing).

### 3. Arrange the layout

In **Appearance → Layout**, drag blocks into the theme's regions: the site menu into the header, a short "About me" text into the sidebar, recent articles, a call to action. See [Layouts: regions and blocks](article:layouts-regions-and-blocks).

### 4. Write an About page

**Pages → New page**: give it a title and a few paragraphs, tick **Show it in the menu**, and publish. It now has its own address (`/about`) and a place in the menu. See [Pages, feeds and the front page](article:pages-and-the-front-page).

### 5. Write your first article

The ✎ button, first in the admin's menu, starts a new article from anywhere. Give it a title, write, add a picture by dragging it into the text, and press **Publish**. See [Articles: drafts, publishing and scheduling](article:writing-and-publishing-articles).

### 6. Check the settings

**Settings** holds the site's title, tagline, how many articles the front page lists per page, and your password. That's deliberately all: everything about how the site *looks* belongs to the theme.

## Signing in later

The admin lives at `/admin` (for example `http://localhost:8000/admin`). Sign out with the button at the top right. Your session lasts until you sign out or close the browser. Every failed sign-in is answered a little slowly on purpose, which makes guessing passwords by machine impractical.

Next: [A tour of the admin](article:a-tour-of-the-admin).
