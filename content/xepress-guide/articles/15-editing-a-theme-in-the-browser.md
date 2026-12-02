Customize and Layout cover what a theme lets you change. Sometimes you want more: a different header, an extra line under every article, a new way of listing stories. For that, xepress has a **theme editor** in the admin. It's a real code editor for a theme's templates and CSS that compiles the theme every time you save, refuses to break your site, and asks for your password before changing code. This article explains how to use it and why it works the way it does.

## Opening it

**Appearance → Edit files** on a theme's card. The editor shows the theme's files on the left and the open file on the right, with syntax highlighting for HTML, CSS and JavaScript, line numbers, matching brackets and **Ctrl+/** to comment a line out.

**Built-in themes are read-only.** You can open and read their files, which is a good way to learn, but the editor offers **Make a copy** instead of saving. The copy is yours to change, and xepress's own themes stay as shipped, so updating xepress never clashes with your work. Copies and uploaded themes are editable.

## The files

A theme is a small folder:

- **`theme.json`**: the theme's name, version, regions, starting layout and settings. Editing it changes what **Customize** and **Layout** offer.
- **`components/`**: the templates. `home.html` (the front page), `article.html` (one article), `page.html` (pages and category pages), `not-found.html` (the "not found" page), plus any of the theme's own, such as `layout.html` for the frame around every page. A file `components/card.html` is used in other templates as `<theme-card>`.
- **`overrides/`** (optional): replace how xepress draws blocks (`overrides/block.html`) or regions (`overrides/region.html`).
- **`assets/`**: CSS, scripts, images and fonts, served as they are.

**New file** adds one: type its path (`components/byline.html`, `assets/print.css`) and press **Add**. **Delete this file** removes the open one, after asking. The files a theme can't do without (`home.html`, `article.html`, `not-found.html`, `theme.json`) can't be deleted.

The panel **What templates can use** lists every value a template can print (`{site[title]}`, `{theme[accent]}`, `{menu}`, `{articles}` and the rest), with a link to the full reference. [Making a theme from scratch](article:making-a-theme) goes through them.

## Save & build

**Save & build** (or Ctrl+S) does three things in order:

1. **Saves** the file into the theme's folder.
2. **Builds** the theme: every template is compiled by [phpxe: the compiler underneath](article:phpxe-the-template-compiler) into PHP, in a fresh folder of its own.
3. **Swaps it in** if the build succeeded. Visitors get the new version on their next page.

If the build fails (an unclosed tag, a component that doesn't exist, a setting the theme doesn't define), the editor shows the error with **the file and the line**. The site keeps running on **the last good build**. Your change is saved, so you can fix it and save again. Until then, the theme's card in Appearance says *Last build failed*, so you won't forget.

This is the main reason xepress compiles themes: a mistake in a template is caught when you save it, by you, not when a visitor opens the page.

## Why it asks for your password

Templates and scripts in a theme run in your visitors' browsers. If someone got hold of your admin session (a borrowed laptop, a stolen cookie), being able to change theme code would let them put anything on every page of your site. So changing code has three guards:

1. **The server must allow it.** The line `'theme_code' => false` in `storage/config.php` switches theme code changes off entirely. It's a file on the server, never a setting in the admin, so a stolen session can't turn it back on. Customize and Layout keep working, because they're data, not code.
2. **You must have confirmed your password in the last fifteen minutes.** Signing in counts, so does installing. Otherwise the editor shows a password box beside **Save & build**, and saving with the password filled in confirms it.
3. **Everything is written down.** Every file saved, added or deleted is recorded in the admin log with a fingerprint of its contents, when, and from which address. Failed password confirmations are recorded too. The editor shows this theme's history under **Changes to this theme**, and **Admin → Tools** shows the whole log.

The same guard covers everything else that changes theme code: making a copy, uploading a `.zip`, deleting a theme. Activating, customizing and arranging a layout don't change code, so they don't ask.

## What templates can't do

phpxe **refuses `<?php`** in a template outright, and every value it prints is HTML-escaped unless it's marked as already-clean HTML (an article's body, cleaned when saved). A theme has no way to run code on your server, read your database or reach your password. It can only arrange what xepress hands it. So even an uploaded theme from a stranger is limited to how your site looks, and that's still checked at the door. See [How xepress keeps a site safe](article:how-xepress-keeps-a-site-safe).

## A first change

Try adding a line to the end of every article in a copy of the default theme:

1. **Appearance → Make a copy to change** on *xepress Default*, then **Activate** the copy.
2. **Edit files** on the copy, and open `components/article.html`.
3. Find the article's text, `<div class="prose">{article[body]}</div>`, and add a line after it:

```html
<p class="signoff">Thanks for reading {site[title]}.</p>
```

4. Open `assets/theme.css` and add:

```css
.signoff { font-style: italic; color: var(--theme-accent); }
```

5. Save each file, then open an article on your site.

Now break it on purpose: change `{site[title]}` to `{theme[nonsense]}`, a setting the theme doesn't have, and save. The editor shows the error and the line, and the site still works. Put it back and save again.

Next: [Making a theme from scratch](article:making-a-theme).
