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

## Magic cards 🃏

Cards from *Magic: The Gathering*, with their pictures, text and prices, from Scryfall's public API. Built for anyone who writes about the game, it's also the fuller example: an API client with caching, two components, public addresses, an editor button, a content filter and hover pictures on the site.

### The card component

**Magic card** shows one card:

- **Card name**: as printed (`Lightning Bolt`). Suggestions appear as you type.
- **Set code** and **Collector number** (both optional): a particular printing, such as `M10` and `146`. Leave them empty for the printing chosen in the settings.
- **Show**: **picture and text**, **picture only** or **text only**.
- **Size**: small, medium or large.
- **Show the price**.
- **Caption**: a line under the card.

### The decklist component

**Magic decklist** draws a whole deck from a list pasted from Arena, MTGO or Moxfield, or typed by hand. Commander, Companion, Sideboard and Maybeboard sections are understood:

```
4 Lightning Bolt
4 Monastery Swiftspear
20 Mountain

Sideboard
2 Smash to Smithereens
```

Its settings are a **title**, **show as** *a list* (cards appear when hovered) or *card pictures*, **group the main deck by card type** (creatures, instants, lands…), and **show prices**, with totals.

### Card links in your text

- **`[[Card name]]`**: write a card's name in double square brackets anywhere in an article or page, and it becomes a link to the card on Scryfall. `[[Lightning Bolt|M10]]` names a printing, and `[[Lightning Bolt|M10|the Bolt]]` shows other words. Text in code is left alone. This is a **filter**: the text you store keeps the brackets, and the link is made when the page is shown. Switch the plugin off and you get your brackets back.
- **The toolbar button**: in the editor, select a card's name and press 🃏 to link it, or press it first and type (names are suggested as you go).
- **Hover pictures**: on the site, hovering a card link shows the whole card with its set and price. Any link to a card's page on scryfall.com gets the same treatment.

### Settings

- **Show the whole card when visitors hover a card link**.
- **Turn `[[Card name]]` in articles and pages into card links**.
- **Prices**: US dollars (TCGplayer), euros (Cardmarket), MTGO tickets, or none.
- **When no set is given, show**: Scryfall's usual printing (with or without crossovers), the first printing, or the cheapest.

### Its admin page

**Plugins → Magic: The Gathering** searches Scryfall (its own search syntax works) and copies the `[[…]]` for any card, for checking names and printings while you write.

### Being a good neighbour

Scryfall is free, and asks callers to be gentle. The plugin uses xepress's HTTP client with caching: a card's details are fetched once and kept for a day (searches for an hour), and lookups of many cards at once (a decklist) use Scryfall's bulk endpoint in a single request. A page with twenty cards doesn't make twenty requests, and a popular article doesn't make one per visitor.

### What it demonstrates

Two components, public addresses (`/p/magic-cards/autocomplete` and `/p/magic-cards/card` feed the suggestions and the hover pictures), an editor script that adds a toolbar button, a content filter, a site script, an admin page, settings, and caching of a third-party API. Its tests replace the network with a fake, so they run anywhere.

## Reading them

Both plugins are short and commented. Open `plugins/world-clock/` first: `plugin.json`, `src/WorldClock.php` (everything it registers), `components/clock.html` (how a clock is drawn) and `assets/` (the ticking). Then read `plugins/magic-cards/` for the advanced parts. [Writing a plugin](article:writing-a-plugin) walks through the same pieces from scratch.

Next: [Writing a plugin](article:writing-a-plugin).
