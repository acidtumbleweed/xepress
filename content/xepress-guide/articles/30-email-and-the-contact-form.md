xepress can send email: a link to confirm a new account's address, a link to choose a new password, and answers to people who write through the contact form. It's optional. A site without email works fine; it just can't do those three things. This article covers setting it up, designing the emails, and the contact form.

## Setting it up

The installer has an **Email** section you can skip. Later, the owner finds the same settings in **Settings → Email**. Saving them needs your password, because they decide where the site's emails and their links go.

- **Site address**: the address people visit, like `https://example.com`. Every link in an email starts with it. xepress never takes it from the visitor's request, so nobody can trick the site into emailing a reset link that points somewhere else.
- **Mail server**: your host's SMTP server, port and encryption, used by both mailboxes.
- **No-reply mailbox**: its email address, user name and password. It sends the confirmation links and password resets, and tells you about new contact messages.
- **Contact mailbox**: its email address, user name and password. It sends your answers to contact messages, and people can reply to it. It's optional: without it, the no-reply mailbox does this too.

Each mailbox signs in to the mail server as itself. Leave a user name empty and the mailbox's email address is used, which is what most hosts expect. These two addresses are the only ones the site's emails show. Keep any personal address out of them.

The settings are kept in `storage/config.php` on the server, not in the database. The mailbox passwords are never shown again: leave a password field empty to keep the saved one.

### On Hostinger

In hPanel, open **Emails**, choose your domain, and look at a mailbox's settings for its SMTP details:

| Setting | Value |
|---|---|
| Server | `smtp.hostinger.com` |
| Port | `465` |
| Encryption | SSL/TLS |
| User name | the mailbox's full address, like `noreply@example.com` (or leave it empty) |
| Password | that mailbox's password |

Hostinger only lets a mailbox send as itself, so fill in both mailboxes, each with its own password.

Then use **Send a test**. The first one may land in spam. Make sure your domain's SPF, DKIM and DMARC records are in place (Hostinger lists them under the email DNS settings), and it soon stops.

## What people see

- **Joining.** A new account gets a "Confirm your email" link that works for 48 hours. Until they click it, their account page asks them to, with a button to send the link again.
- **Changing their email.** The address doesn't change until they click the link sent to the new one. Until then they keep signing in with the old address.
- **Forgot your password?** The sign-in page links to it. They type their address, and if it has an account, a link arrives that works once, for an hour. The page says the same thing whether or not the address has an account, so it can't be used to find out who's registered. After choosing a new password they sign in again everywhere.

With email off, none of this happens: accounts aren't asked to confirm anything, and an admin sets a new password in **People** for anyone who's locked out.

## Designing the emails

Admins open **Settings → Email designs**. The **design** is shared by every email: the colour of buttons and links, the text, background and panel colours, a logo (the address of a picture), sans-serif or serif type, rounded corners, and a footer. The preview changes as you type.

Each email has its own page with a **subject** and the **words**, written in Markdown:

- `**bold**`, `*italic*`, `> a quote`, `- a list`, `[a link](https://…)`;
- a paragraph that is only a link becomes a button;
- **placeholders** in double braces are filled in when the email goes out. Each email lists the ones it knows, like `{{name}}`, `{{link}}` and `{{site}}`.

Whatever people typed (their name, their message) always shows as plain text, and links only go to web or email addresses. **Back to the original words** undoes your changes to an email; **Send** mails a sample to an address you type.

## The contact form

In **Settings → Contact form**, choose the page it goes on (make a page called Contact, for example). The form appears after the page's text, in your theme's type and colours. It asks for a name, an email address, a subject and a message. It's rate limited and has a hidden trap that catches most spam bots.

Every message lands in **Messages** in the admin (admins and the owner), whether or not email is on. With email on:

1. the contact address gets an email about it. Replying to that email answers the sender directly;
2. or open the message in **Messages**, write your answer, and **Send the answer**. It goes from the contact address with their message quoted underneath, is kept with the message, and marks it *Answered*.

Mark messages *Read*, *Answered*, *Closed* or *Spam* to keep the list tidy, or delete them.

## When something goes wrong

**Settings → Email** lists the last emails the site tried to send, with the mail server's reason when one failed. The usual causes are a mistyped password, the wrong port for the encryption (465 goes with SSL/TLS, 587 with STARTTLS), or a host that won't let one mailbox send as another.
