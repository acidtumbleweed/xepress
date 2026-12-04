Readers can talk back. People with an account comment on articles, reply to each other, and every writer gets a page of their own. Comments are off until you turn them on, and you decide how much waits for your approval first. This article covers both features: turning comments on, moderating them, what readers see, and author pages.

## Turning comments on

**Settings → Comments** has two choices.

- **People signed in can comment on articles.** Ticked, every article gets a comments section. Unticked, comments are hidden everywhere. Nothing is deleted: they come back when you tick it again.
- **Before a comment is shown**:
  - **Nothing**: comments appear at once.
  - **A person's first**: someone's first comment waits for approval. Once one of theirs has been shown, the rest appear at once. This is the default, and the one most sites want: it stops drive-by spam without making regular readers wait.
  - **Every one**: each comment waits for approval.

Comments by people who can approve them (editors and above everywhere, an author on their own articles) never wait.

Only people with an account can comment. When sign-up is open (**Settings → People**), visitors see "Sign in or join to comment" under each article. When the site sends email, people also have to confirm their address first: the comments section asks them to, with a link to send the email again. See [People, roles and bans](article:people-roles-and-bans) and [Email and the contact form](article:email-and-the-contact-form).

## Closing comments on one article

The article editor has **Allow new comments** in its settings panel. Untick it and the article keeps the comments it has, but shows "Comments are closed" instead of the form. Tick it again to reopen them.

## What readers see

Under the article: how many comments it has, then each comment with the person's picture (or initials), their name, the date and the text. Comments are oldest first, and replies sit under the comment they answer. There is one level of replies: a reply to a reply joins the same conversation instead of nesting deeper, so threads stay readable on a phone.

- The article's writer is marked **Author** beside their name.
- Writers' names link to their author page.
- Someone whose comment is waiting sees it, marked "Waiting for approval: only you can see it". Nobody else does.
- Everyone can delete their own comments, and the replies to them go too. The button asks first.

Comments are **plain text**. Line breaks and blank lines are kept, but links and HTML are shown as typed, never as links or markup. That takes away most of the reason to spam a comment section, and means nothing a reader types can change your page.

Each person can post six comments in ten minutes, and sixty a day.

## Moderating: Admin → Comments

**Comments** in the admin lists comments newest first, with tabs for **All**, **Waiting**, **Shown** and **Hidden** and a search over the text, the names and the article titles. The menu shows how many are waiting.

For each comment:

- **Approve** (or **Show**) puts it on the article.
- **Hide** takes it off the article but keeps it. Show brings it back. The person who wrote it doesn't see a hidden comment either.
- **Delete** removes it for good, with its replies.

Editors, admins and the owner moderate every comment. Authors moderate the comments on their own articles and see only those. People who moderate an article also get **Delete** and **Hide** under each comment on the article itself, and a link to the ones waiting.

When the site sends email, an article's author hears about each new comment on it (never about their own): either "it is on the article", with a link to it, or "it is waiting for your approval", with a link to the waiting list. The email's words are yours to change in **Settings → Email designs → New comment**.

People also hear when someone replies to their comment: an email with the reply and a link to it, sent once the reply is on the article (a reply waiting for approval is sent when it's approved). A reply to a reply reaches both the person answered and whoever wrote the top comment. Nobody hears about their own replies, and the article's author already gets the "New comment" email instead. Anyone can switch these off on their account page (**Email me when someone replies to my comments**). The words are in **Settings → Email designs → Reply to your comment**.

## Author pages

Every writer has a page at `/author/<their-name>`, such as `/author/ada-lark`. It shows their picture, their bio and their website (all from their account at `/account`), then their published articles, newest first, with pages like the home page.

- People with the **author** role or above have one. So does anyone else with a published article, such as a contributor whose piece an editor published.
- Members who haven't written anything don't have one, and neither do banned people: their address shows "not found".
- The page lists only the articles the visitor may see. A members-only article isn't listed for visitors.
- Bylines link to it, in the built-in themes and anywhere a theme uses `article[authorUrl]`.

## In themes

The comments section is drawn by xepress, so every theme gets it. A theme decides where it goes by writing `{comments}` in its `components/article.html`, usually after the article. A theme that doesn't mention it gets the section right after the article's text. Its classes start with `xp-comment`, and its base styles follow the theme's text colour, so it fits light and dark themes and any rule in the theme wins.

An article also tells themes how many comments it shows (`article[comments]`, with `article[commentsUrl]` pointing at them) and where its writer's page is (`article[authorUrl]`). The built-in themes show both beside the date.

Author pages are drawn with the theme's `page` component, like category pages, with `content[isAuthor]` true and the person in `content[author]`. [Making a theme](article:making-a-theme) lists every variable.

## Comments and content files

Comments belong to the people who wrote them, so they're never exported or imported. What travels in a content file is the setup: the site's `comments` and `comments_moderation` settings, and `"comments": "closed"` on articles that take no more. See [Importing and exporting content](article:importing-and-exporting-content).
