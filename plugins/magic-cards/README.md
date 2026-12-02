# Magic: The Gathering

Magic cards from [Scryfall](https://scryfall.com) in your articles and pages.

- **Card links.** In the editor, select a card's name and press 🃏 (or press it and type: names are suggested as you
  type). The link opens the card on Scryfall in a new tab; visitors who hover it see the whole card, with its set and
  price. Any link to a card's page on scryfall.com gets the same hover picture.
- **`[[Card name]]`** anywhere in the text becomes a card link as the page is shown: `[[Lightning Bolt]]`,
  `[[Lightning Bolt|M10]]` for a printing, `[[Lightning Bolt|M10|the Bolt]]` to show other words. Text in code is left
  alone.
- **Magic card** component (🧩 in the editor, or a theme region): a card's picture, rules text with mana symbols,
  and price; a printing by set code and collector number.
- **Magic decklist** component: a list pasted from Arena, MTGO or Moxfield (or typed: "4 Lightning Bolt"), grouped by
  card type with prices and a total, as a list (cards on hover) or as pictures. Commander, Companion, Sideboard and
  Maybeboard are understood.
- **Admin → Plugins → Magic: The Gathering**: search Scryfall (its own syntax works) and copy `[[…]]` for any card.

Settings: hover pictures on/off, `[[…]]` on/off, prices (US dollars, euros, MTGO tickets, none), and which printing
to show when none is named (Scryfall's usual one without crossovers, Scryfall's usual one, the first printing, the
cheapest).

Everything Scryfall says is cached for a day (searches for an hour), so a page asks Scryfall at most once a day per
card, and prices are at most a day old. Card data and pictures © Wizards of the Coast, served by Scryfall.

The server needs to reach `api.scryfall.com`; visitors' browsers load pictures from `cards.scryfall.io` and mana
symbols from `svgs.scryfall.io`.
