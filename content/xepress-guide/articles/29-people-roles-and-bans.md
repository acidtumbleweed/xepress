A site with one writer needs one account. Most sites grow past that: a co-editor, a few regular writers, a guest who sends a piece now and then, and readers who sign up to comment. xepress gives each of them exactly the access they need, and no more. This article explains the roles, how people join, how to manage them in **People**, and how to ban someone.

## The roles

Every account has one role. The site comes with these, ranked from the top:

| Role | Rank | What they can do |
|---|---|---|
| **Owner** | above all | Everything, including making admins, changing roles and handing the site over. There is always exactly one. |
| **Admin** | 50 | Everything except the owner's account, other admins and the owner's own settings: appearance, plugins, tools, settings and people. |
| **Editor** | 40 | Every article and page, categories, the menu, every file in the media library (folders and the recycle bin too), comments and reports. |
| **Moderator** | 35 | Keeps the conversation civil: every comment, the reports people send, and bans of people ranked below them. No articles or pages. |
| **Author** | 30 | Writes and publishes their own articles, uploads files and manages the files they uploaded, moderates comments on their own articles, and has an author page. |
| **Contributor** | 20 | Writes articles and sends them for review. Can't publish or upload, but can use files already in the library. |
| **Member** | 10 | No access to the admin. Edits their own profile at `/account` and, when it's on, comments on articles. |

The **rank** says who manages whom: people change, ban and delete only people whose role ranks below theirs, and give only roles below their own. It also decides what someone sees when something is shown to "Authors and up" and the like: a role sees every level up to its rank.

Every address in the admin is checked against the role before anything runs. Someone who opens a page their role doesn't cover sees "This part of the admin isn't open to you" instead. Someone whose role can't see the articles (a moderator) lands on the first part of the admin they can use.

## Changing what roles can do

The owner changes roles in **People → Roles**. Each role is a grid: for each kind of thing (articles, pages, the menu, categories, the media library, comments, reports, people) and each action (create, see, change, delete, and publish or ban where they apply) it says **No**, **Own** or **All**:

- **Own** means only their own: articles they wrote, files they uploaded, comments on their own articles.
- **All** means everyone's.

Below the grid are whole **sections**: an author page, Appearance, Plugins, Tools, Settings, Analytics, Messages and Email designs. A few things stay the owner's whatever the roles say: making admins and handing the site over, changing roles, the mail server, updates, storage limits and sub-sites.

You can also:

- **Add a role of your own** (**+ New role**), with a name, a rank from 1 to 99 and its grid. A "Proofreader" at rank 33 who sees and changes pages, for example, sits between authors and moderators.
- **Remove a role nobody needs**. Its people move to the role you choose. The owner, admin and member roles always stay.
- **Put a built-in role back as it came** (**↺ Back as it came**), including one you removed.

Built-in roles keep their rank. Every change is written to the log in **Tools**.

## Writing for review

When a contributor presses **Publish**, the article doesn't go live: it becomes **Waiting for review**. Editors see a note on the Articles list ("2 waiting for review") and can open it, change it, publish it, or **send it back** to the writer as a draft. Once it's published, the contributor can no longer change or delete it; they ask an editor.

Authors publish their own articles straight away, and can only see and change their own. Editors and up see everyone's articles, with a "by" line under each title.

## How people join

- **They sign up** at `/join`, when sign-up is open (**Settings → People**). A new account is a member. Sign-up is rate limited, and the form has a trap for bots.
- **You make the account** in **People → Add a person**, with an email, a password you pass on, and any role you're allowed to give. They can change the password themselves at `/account`.

To give someone a role, open them in **People**, choose the role and save. You can give any role ranked below your own (admins: editor and below); only the owner makes admins. Nobody can change the owner's account. The owner can **hand the site over** to someone else (after typing their password): that person becomes the owner and the old owner an admin.

Everyone has an **account page** at `/account`: their name, a picture, a short bio and a website, their email (changing it needs their current password), their password, and a button to delete the account. The owner's account can't be deleted.

## Reports

Anyone signed in can report something that breaks the site's rules: a comment (the **Report** fold under it), and an article, a page or a person's author page (**Report this page** in the account menu). They choose what's wrong (spam, harassment, hate, sexual or violent content, something illegal, something false, something else) and may add a note. Nobody can report their own things, each person has one report per thing (sending again changes it), and someone sending a flood of them is slowed down.

Reports wait in **Reports** in the admin, for roles that may see them (moderators and editors, as the site comes); the menu counts the things waiting. Each thing's reports are shown together, with whose it is and a link to it. Deal with them all at once:

- **Resolve** when you did something, and say what in the box. The buttons do the usual things for you: hide or delete a comment, unpublish an article.
- **Dismiss** when nothing needed doing.

The **Closed** tab keeps what was decided, by whom and when, and every decision is in the log in **Tools**. People who report aren't told who dealt with it. Plugins can make their own things reportable (posts in a forum, say), with their own buttons for moderators; they arrive in the same list.

## Banning someone

Open the person in **People** and choose **Ban**:

- **How long**: a day, a week, 30 days, a year, or for good.
- **Reason** (optional): shown to them when they try to sign in.

A ban takes effect at once. They're signed out on their next click, can't sign in until it ends, and their email stays taken, so they can't simply make a new account with it. Nothing of theirs is deleted: their articles stay, and you can **Lift the ban** at any time. A ban for a set time lifts itself when the time is up. Every ban and lift is recorded in the log in **Tools**.

Anyone whose role may ban (admins and moderators, as the site comes) bans people ranked below them; only the owner can ban an admin, and the owner can't be banned. To filter the list down to banned accounts, use **Banned** in the People filter.

## Deleting an account

**People → (the person) → Delete this account** removes it for good. Their comments go with it. Their articles stay on the site, and you choose who they now belong to: another writer, or nobody (no author shown).

## Plugins and accounts

Plugins can build on the site's accounts, for example a forum where members post. They see only public profiles (name, picture, role, bio; never an email or a password) and keep their own data in a database of their own. When someone is deleted or banned, the plugin hears about it and can clean up, and people can report what's posted there like a comment. [What plugins do](article:what-plugins-do) covers plugins in general.
