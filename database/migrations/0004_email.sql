-- Patch 4 on baseline 4: Email
-- What it's for: the site sends email (src/Mail/, settings in storage/config.php 'mail'): links that confirm an
-- address, password resets, and a contact form whose messages staff answer from Admin → Messages.
-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders).

-- When the person proved the address is theirs (clicked the link we sent). NULL = not yet. Accounts that exist
-- before this patch count as confirmed: they were made by the owner, or before there was any way to confirm.
ALTER TABLE users ADD COLUMN email_verified_at VARCHAR(19) NULL;
UPDATE users SET email_verified_at = created_at;

CREATE TABLE user_tokens (
    -- One-time links sent by email. purpose: verify (confirm the address; data = the address it confirms, so a
    -- link for an old address does nothing) | reset (choose a new password). Only the token's SHA-256 is stored, so
    -- a copy of the database can't be used to sign in. Used or expired rows are deleted.
    id {PK},
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    purpose VARCHAR(10) NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    data VARCHAR(255) NULL,
    expires_at VARCHAR(19) NOT NULL,
    created_at VARCHAR(19) NOT NULL
){ENGINE};
CREATE UNIQUE INDEX user_tokens_hash ON user_tokens (token_hash);
CREATE INDEX user_tokens_user ON user_tokens (user_id, purpose);

CREATE TABLE contact_messages (
    -- What someone sent with the contact form. user_id: their account when they were signed in. ip: for spotting
    -- abuse. status: new | open (read) | answered | closed | spam. Shown to staff in Admin → Messages.
    id {PK},
    name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL,
    subject VARCHAR(200) NOT NULL,
    body TEXT NOT NULL,
    user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    ip VARCHAR(45) NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'new',
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
){ENGINE};
CREATE INDEX contact_messages_status ON contact_messages (status, created_at);

CREATE TABLE contact_replies (
    -- An answer to a contact message, sent from the site's contact address. user_id: the staff member who wrote it.
    id {PK},
    message_id BIGINT NOT NULL REFERENCES contact_messages(id) ON DELETE CASCADE,
    user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    body TEXT NOT NULL,
    sent INTEGER NOT NULL DEFAULT 1,
    created_at VARCHAR(19) NOT NULL
){ENGINE};
CREATE INDEX contact_replies_message ON contact_replies (message_id, created_at);

CREATE TABLE mail_log (
    -- Every email the site tried to send (not its text): which template, to whom, and whether the server took it.
    -- error: what went wrong. Kept 90 days. Shown in Admin → Settings → Email.
    id {PK},
    template VARCHAR(40) NOT NULL,
    recipient VARCHAR(190) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    ok INTEGER NOT NULL,
    error TEXT NULL,
    created_at VARCHAR(19) NOT NULL
){ENGINE};
CREATE INDEX mail_log_created ON mail_log (created_at);
