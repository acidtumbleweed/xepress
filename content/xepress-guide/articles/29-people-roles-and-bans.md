A site with one writer needs one account. Most sites grow past that: a co-editor, a few regular writers, a guest who sends a piece now and then, and readers who sign up to comment. xepress gives each of them exactly the access they need, and no more. This article explains the roles, how people join, how to manage them in **People**, and how to ban someone.

## The roles

Every account has one role. Each role can do everything the one below it can, plus more.

| Role | What they can do |
|---|---|
| **Owner** | Everything, including managing admins and handing the site over. There is always exactly one. |
| **Admin** | Everything except the owner's account and other admins: appearance, plugins, tools, settings and people. |
| **Editor** | Every article and page, categories, the menu, every file in the media library (folders and the recycle bin too), and comments. |
| **Author** | Writes and publishes their own articles, uploads files and manages the files they uploaded, and has an author page. |
| **Contributor** | Writes articles and sends them for review. Can't publish or upload, but can use files already in the library. |
| **Member** | No access to the admin. Edits their own profile at `/account` and, when it's on, comments on articles. |

The rules are fixed in xepress's code, not settings, so a mistake in the admin can't quietly open a door. Every address in the admin is checked against the role before anything runs. Someone who opens a page their role doesn't cover sees "This part of the admin isn't open to you" instead.

## Writing for review

When a contributor presses **Publish**, the article doesn't go live: it becomes **Waiting for review**. Editors see a note on the Articles list ("2 waiting for review") and can open it, change it, publish it, or **send it back** to the writer as a draft. Once it's published, the contributor can no longer change or delete it; they ask an editor.

Authors publish their own articles straight away, and can only see and change their own. Editors and up see everyone's articles, with a "by" line under each title.

## How people join

- **They sign up** at `/join`, when sign-up is open (**Settings → People**). A new account is a member. Sign-up is rate limited, and the form has a trap for bots.
- **You make the account** in **People → Add a person**, with an email, a password you pass on, and any role you're allowed to give. They can change the password themselves at `/account`.

To give someone a role, open them in **People**, choose the role and save. Admins can give any role below admin (editor, author, contributor or member); only the owner makes admins. Nobody can change the owner's account. The owner can **hand the site over** to someone else (after typing their password): that person becomes the owner and the old owner an admin.

Everyone has an **account page** at `/account`: their name, a picture, a short bio and a website, their email (changing it needs their current password), their password, and a button to delete the account. The owner's account can't be deleted.

## Banning someone

Open the person in **People** and choose **Ban**:

- **How long**: a day, a week, 30 days, a year, or for good.
- **Reason** (optional): shown to them when they try to sign in.

A ban takes effect at once. They're signed out on their next click, can't sign in until it ends, and their email stays taken, so they can't simply make a new account with it. Nothing of theirs is deleted: their articles stay, and you can **Lift the ban** at any time. A ban for a set time lifts itself when the time is up. Every ban and lift is recorded in the log in **Tools**.

Admins can ban anyone below admin; only the owner can ban an admin, and the owner can't be banned. To filter the list down to banned accounts, use **Banned** in the People filter.

## Deleting an account

**People → (the person) → Delete this account** removes it for good. Their comments go with it. Their articles stay on the site, and you choose who they now belong to: another writer, or nobody (no author shown).

## Plugins and accounts

Plugins can build on the site's accounts, for example a forum where members post. They see only public profiles (name, picture, role, bio; never an email or a password) and keep their own data in a database of their own. When someone is deleted or banned, the plugin hears about it and can clean up. [What plugins do](article:what-plugins-do) covers plugins in general.
