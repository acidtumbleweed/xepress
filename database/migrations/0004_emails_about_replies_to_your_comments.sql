-- Patch 4 on baseline 5: Emails about replies to your comments
-- What it's for: users.reply_emails = 1 when the person wants an email when someone replies to their comment
-- (the default), 0 when they switched it off on their account page. Sub-sites copy it from the main site's account.
-- Portable SQL for SQLite AND MySQL.
ALTER TABLE users ADD COLUMN reply_emails SMALLINT NOT NULL DEFAULT 1;
