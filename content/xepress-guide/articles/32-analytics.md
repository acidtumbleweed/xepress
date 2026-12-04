How many people read the site, what they read, where they came from and which links they followed: **Analytics** in the admin answers that, without cookies, without a cookie banner, and without keeping anyone's address.

## What you see

Open **Analytics** and pick a period: the last 7, 30 or 90 days, or the last year.

- **Views**: every page shown, split into views **by visitors** (not signed in) and **by signed-in people**.
- **Visitors**: how many different browsers came each day, added up over the period. Someone who comes back tomorrow counts again tomorrow, since the site can't tell it's them (that's the point).
- **Views by day**: a chart, visitors and signed-in people stacked. Hover a bar for that day's numbers.
- **Most viewed articles** and **pages**, then the home page, categories and author pages, each with the split. An article keeps its views when you change its address. The articles list in the admin shows each article's views over the last 30 days too.
- **Where visitors came from**: the other sites that sent them, by name only (news.example, not the full address).
- **Links to other sites clicked**: the links leading off your site that people followed.

Admins and editors see Analytics, as the site comes. The owner can give it to other roles in **People → Roles** (the *Analytics* power).

## What is counted, and what isn't

Counted: the home page, articles, pages, categories and author pages, when they're shown to someone. The admin, sign-in pages, searches for addresses that don't exist and files aren't.

Not counted at all:

- **Robots**: search engines, link previews in chat apps, monitoring tools, anything that says it isn't a person.
- **Browsers that ask not to be tracked** (Do Not Track or Global Privacy Control).
- **Pages a browser loads ahead of time** in case they're opened (prefetching).

## How it stays private

There are no cookies and nothing in the browser. To count each visitor once a day, the site mixes their address and browser name with a secret, scrambles the result into a short code and keeps only that code. The secret changes every day and the old one is thrown away; the day's codes are deleted when the day ends. So nobody, including you, can turn a code back into an address or follow someone from one day to the next. Everything else is a count per day.

Counting outbound links needs a few lines of JavaScript on each page (it sends the link's address when one is clicked, nothing else). With JavaScript off, the page still works; the click just isn't counted.

## Switching it off, starting again

At the bottom of Analytics, **Stop counting** turns it off (nothing is counted, and the JavaScript isn't added to pages); what was counted stays until you **Clear every count**. Both are recorded in the log in **Tools**.
