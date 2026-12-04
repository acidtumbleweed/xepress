A **component** is a small piece of live content that a plugin provides: a clock showing the time in Tokyo, an ad, a Magic card with its picture and price (from a plugin you install), and in the future perhaps a product, a map or a booking form. You place components in your articles and pages as you would a picture, set them up in a short form, and arrange them beside your text. The same components can go into your theme's regions as blocks. This article covers using them, and what happens behind the scenes so they stay fast and safe.

## Inserting a component

With at least one plugin that offers components switched on, the editor's toolbar has a **puzzle-piece** button ("Insert a component from a plugin"). Click it:

1. Choose the component from the list. Each shows its icon, its name, a line about what it does, and which plugin it comes from. With only one component available, this step is skipped.
2. Fill in its form, for example a time zone, a label and "show seconds" for a clock. The fields are the same kinds as theme settings: text, choices, switches, numbers, colours, images from the library.
3. Press **Insert**.

The component appears in your text **drawn for real**, exactly as visitors will see it, not as a grey placeholder. The editor asks the server to draw it with the plugin's own template, and redraws it whenever you change it.

## Arranging it

Click a component to select it. A small toolbar appears above it.

**Where it sits:**

- **On its own line**: the full width of the text, with text above and below.
- **On its own line, centred**.
- **Left, with text around it**, or **Right, with text around it**: text flows beside it, like a floated picture.
- **Side by side with the next one**: several components in a row, such as three clocks for three cities.

**How wide:** *auto* (its own natural width), **¼**, **⅓**, **½**, **⅔** or **full**, measured against the text column. Side by side with a width of ⅓, three components fill a row. Floated left at ¼, a card sits neatly in a paragraph's corner.

**And:** move it **up** or **down**, **add another one next to it** (a copy with the same settings, ready to change), **change it** (reopen its form) and **remove it**.

Keys work too. **Double-click** a component to change it. With one selected, **Delete** or **Backspace** removes it, **Escape** deselects it, and **Enter** adds a new paragraph after it, so you can keep writing.

xepress does all the placing itself, with one stylesheet shared by the editor and the site. So a component looks the same in both, in every theme, and plugin authors don't have to handle layouts.

## What's stored

Your article doesn't store the clock's markup. It stores an **empty placeholder** with the component's name and settings:

```html
<figure class="xp-embed xp-place-left xp-width-33"
        data-embed="world-clock/clock"
        data-config='{"zone":"Asia/Tokyo","label":"Tokyo","seconds":true}'></figure>
```

Each time the page is shown, xepress replaces the placeholder with the component, drawn from the plugin's template with those settings, which were checked against the component's fields when you saved. This has some good consequences:

- **Always current.** A clock shows the time *now*, and a card shows *today's* price.
- **Plugin updates reach old articles.** Improve a plugin's template and every article using it improves.
- **Switching a plugin off is reversible.** Its components vanish from the site, but the placeholders stay in your articles. Switch it back on and they return, in place. Nothing is lost.
- **Exports stay clean.** Content files carry the placeholder, so a site importing your articles with the same plugin gets working components.

## Components as blocks

A plugin's components also appear in **Appearance → Layout** as block types, with the same form. Put a clock in the footer, or a featured card in the sidebar. The blocks follow the same rules as any other: they can be shown everywhere, on the front page only, and so on. See [Layouts: regions and blocks](article:layouts-regions-and-blocks).

## Fast by design

Components are templates compiled by [phpxe: the compiler underneath](article:phpxe-the-template-compiler), like themes. When a plugin is switched on, its component templates are **compiled into every theme's build**, so drawing a component costs about as much as drawing the article around it. Plugins that fetch data from elsewhere (like card prices from Scryfall) cache the answers, so a page view doesn't wait for another site.

## Safe by design

- Settings are checked against the component's fields before they're stored or drawn: a number stays in its range, a choice must be one of the options, and text is escaped when printed.
- The stored placeholder passes through the same HTML cleaning as the rest of the article. Only the component's name and its settings survive, never markup or scripts.
- If a component fails to draw (the plugin has a bug, or the service it calls is down), it draws **nothing**, and the rest of the page is unaffected.

## Other ways plugins add to writing

Components aren't the only way. A plugin can add **toolbar buttons** to the editor (the separately installed Magic: The Gathering plugin adds one that links a card by name), or **filter** your text when it's shown (*Ads* puts an ad after a paragraph of every article). See [World Clock and Ads](article:the-bundled-plugins).

Next: [World Clock and Ads](article:the-bundled-plugins).
