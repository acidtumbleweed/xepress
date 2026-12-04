xepress ships with two plugins in its `plugins/` folder. Each is useful on its own, and each is a worked example of what a plugin can do, written to be read by anyone making their own. Switch them on in **Admin → Plugins**. This article describes what each offers, setting by setting, and which parts of the plugin system each one shows off.

## World clock 🕑

The time anywhere in the world, as a component for your text or a block for your theme, ticking live in the visitor's browser.

### The component

Insert **World clock** in an article, a page or a theme region, and set:

- **Time zone**: any of the world's time zones, listed by region and city (`Europe/Lisbon`, `America/Chicago`, `Asia/Tokyo`…). New clocks start with the zone chosen in the plugin's settings.
- **Label**: what the clock is called. Leave it empty to use the time zone's city.
- **Face**: **Digital** (numbers) or **Analog** (a clock face with hands).
- **Show seconds**.
- **Show the date**.

The page is sent with the right time already printed, so it's correct even without JavaScript. A small script then keeps every clock on the page ticking. Put three clocks **side by side** at ⅓ wide each for a "where the team is" row, or float one **right** at ¼ beside a travel story.

### Settings

- **Use a 12-hour clock** (3:00 PM instead of 15:00), for every clock on the site.
- **Time zone for new clocks**: where the form starts.
- **Your clocks**: one time zone per line, shown on the plugin's own admin page.

### Its admin page

**Plugins → World Clock** shows your list of clocks, ticking, which is handy when you work with people in other places.

### What it demonstrates

A component with fields and a data callback, plugin settings, an admin page, and a site script and stylesheet. It's the smallest complete plugin, and the one to copy when starting your own.

## Ads 📣

Ads for the site: your own, or an ad network's. Switch it on in **Plugins**, then open **Plugins → Ads**.

### Spots

Every ad belongs to a **spot**, a name you make up: *sidebar*, *footer*, *in-articles*. Put a spot on the site with the **Ad spot** component, in a theme region (**Appearance → Layout**) or in an article or page (the editor's **Component** button), and type its name. A spot with several ads shows a different one each time; give an ad a higher **weight** to show it more often (weight 3 = three times as often as weight 1). An ad can also have dates: it shows from the first day to the last, both included.

To put an ad inside **every article**, name a spot in the plugin's **Settings** and the paragraph to put it after.

### Your own ads

- **A picture with a link**: an image from the media library (smaller copies are used on small screens) and where it leads.
- **A few words with a link**: a headline, a line or two of text, and where it leads.

Both are counted: **views** (each time a person is shown the ad; robots and previews don't count) and **clicks** (a click goes through the site on its way, at `/p/ads/go/<number>`, to the address you saved). The list shows the last 30 days, the rate of clicks per view, and the totals ever. Nothing about who looked or clicked is kept. Links are marked `rel="sponsored"`, as search engines ask.

### An ad network's code

Choose **An ad network's code** and paste what the network gave you. It's shown exactly as it is, so it runs in your visitors' browsers, which is why saving it is treated like changing theme code: your password (if you haven't confirmed it in the last 15 minutes), the server may forbid it (`'theme_code' => false`), and every change is in the log. The same goes for **Code for every page's head**, for networks that want a script on every page. The network counts its own clicks; views are counted here.

### Settings

- **Label over each ad**: *Advertisement* by default; empty for none.
- **Don't show ads to people who are signed in**: a thank-you for members.
- **Spot to put inside every article** and **After paragraph**.

### What it demonstrates

Its own database (the ads and their daily counts), a component that draws different things each time, a content filter and a head filter, a public address that counts and redirects, two admin pages with forms (one using the media picker), and the code door plugins share with theme code (`$api->CheckCode`).

## More plugins

Other plugins are installed from a `.zip` in **Admin → Plugins**. *Magic: The Gathering* (card links with hover pictures, `[[Card name]]`, card and decklist components, from Scryfall), which used to ship with xepress, now lives in its own repository, [acidtumbleweed/xepress-mtg](https://github.com/acidtumbleweed/xepress-mtg): download it as a `.zip` and upload it. Articles that use its components show them again once it's installed and switched on.

## Reading them

Both plugins are short and commented. Open `plugins/world-clock/` first: `plugin.json`, `src/WorldClock.php` (everything it registers), `components/clock.html` (how a clock is drawn) and `assets/` (the ticking). Then read `plugins/ads/` for the fuller parts: its own database, admin forms, filters, a counted redirect and code through the code door. [Writing a plugin](article:writing-a-plugin) walks through the same pieces from scratch.

Next: [Writing a plugin](article:writing-a-plugin).
