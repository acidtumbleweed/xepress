-- @baseline 5
-- xepress: the COMPLETE schema as of baseline 5. A fresh install runs this file (then any
-- patches in migrations/), and nothing from the past.
--
-- Made by `php bin/xepress schema cut` on 2026-12-03 from baseline 4 + patches:
--   0001 Article categories, 0002 Media recycle bin, 0003 Users roles and comments, 0004 Email
-- Explanations go INSIDE each CREATE TABLE so they survive the next cut.

CREATE TABLE users (
    -- The site's owner (one account for now; more authors later).
    id {PK},
    name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at VARCHAR(19) NOT NULL
, role VARCHAR(20) NOT NULL DEFAULT 'member', status VARCHAR(12) NOT NULL DEFAULT 'active', slug VARCHAR(190) NULL, bio TEXT NULL, website VARCHAR(255) NULL, avatar_path VARCHAR(255) NULL, last_login_at VARCHAR(19) NULL, updated_at VARCHAR(19) NULL, ban_reason TEXT NULL, banned_until VARCHAR(19) NULL, banned_at VARCHAR(19) NULL, banned_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL, email_verified_at VARCHAR(19) NULL){ENGINE};

CREATE TABLE articles (
    -- One article. body_html is the cleaned HTML the editor saved (body_markdown is kept from 0.1, now unused).
    -- status: draft | published; a published article with a future published_at is scheduled. Times are UTC.
    id {PK},
    slug VARCHAR(190) NOT NULL UNIQUE,
    title VARCHAR(255) NOT NULL,
    excerpt TEXT NOT NULL,
    body_markdown TEXT NOT NULL,
    body_html TEXT NOT NULL,
    words INTEGER NOT NULL DEFAULT 0,
    status VARCHAR(10) NOT NULL DEFAULT 'draft',
    author_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    published_at VARCHAR(19) NULL,
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
, cover_id BIGINT NULL REFERENCES media(id) ON DELETE SET NULL, category_id BIGINT NULL REFERENCES categories(id) ON DELETE SET NULL, allow_comments INTEGER NOT NULL DEFAULT 1){ENGINE};

CREATE INDEX articles_published ON articles (status, published_at);

CREATE TABLE settings (
    -- Site-wide settings as name/value pairs (title, tagline, the active theme and its settings, ...).
    name VARCHAR(100) PRIMARY KEY,
    value TEXT NOT NULL
){ENGINE};

CREATE TABLE media (
    -- One uploaded file in public/uploads/<path>. width/height only for images.
    id {PK},
    path VARCHAR(255) NOT NULL UNIQUE,
    original_name VARCHAR(255) NOT NULL,
    mime VARCHAR(100) NOT NULL,
    size INTEGER NOT NULL,
    width INTEGER NULL,
    height INTEGER NULL,
    alt VARCHAR(255) NOT NULL DEFAULT '',
    created_at VARCHAR(19) NOT NULL
, folder_id BIGINT NULL REFERENCES media_folders(id) ON DELETE SET NULL, deleted_at VARCHAR(19) NULL, uploaded_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL){ENGINE};

CREATE TABLE plugins (
    -- The plugin directory (Admin -> Plugins): every package the site knows about. Themes for now (kind = theme);
    -- other kinds of plugins later. The files live in themes/<slug> (bundled) or storage/themes/<slug>.
    -- source: bundled (ships with xepress) | upload (submitted as a .zip) | copy (made in the admin from another theme)
    -- status: installed | removed (its files are gone; the row stays as a record)
    -- checksum/size: of the .zip it came from (uploads only). notes: what the submitter said about it.
    id {PK},
    kind VARCHAR(20) NOT NULL DEFAULT 'theme',
    slug VARCHAR(40) NOT NULL,
    name VARCHAR(60) NOT NULL,
    version VARCHAR(20) NOT NULL DEFAULT '',
    author VARCHAR(80) NOT NULL DEFAULT '',
    homepage VARCHAR(200) NOT NULL DEFAULT '',
    description TEXT NOT NULL,
    source VARCHAR(20) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'installed',
    checksum VARCHAR(64) NOT NULL DEFAULT '',
    size INTEGER NOT NULL DEFAULT 0,
    notes TEXT NOT NULL,
    submitted_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE UNIQUE INDEX plugins_kind_slug ON plugins (kind, slug);

CREATE TABLE admin_log (
    -- A record of what changed code or security in the admin, newest last: theme files saved, added or deleted,
    -- themes submitted, copied, deleted or activated, password confirmations (and failed ones).
    -- subject: what it was about ("default/components/home.html", a theme's slug). detail: a sentence, with short
    -- sha256 hashes of a file before and after where it applies. ip: the visitor's address as the server saw it.
    id {PK},
    action VARCHAR(40) NOT NULL,
    subject VARCHAR(200) NOT NULL DEFAULT '',
    detail TEXT NOT NULL,
    user_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    created_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE INDEX admin_log_created ON admin_log (created_at);

CREATE TABLE pages (
    -- A page of the site at /<slug> (Admin -> Pages). kind: content (body_html is the page) | feed (body_html is an
    -- introduction above the latest articles). More kinds later (pages made by plugins). options: JSON for the
    -- kind's settings (a feed's per_page, show_intro ...). status: draft | published. The front page can be a page:
    -- the setting front_page holds its id.
    id {PK},
    slug VARCHAR(190) NOT NULL UNIQUE,
    title VARCHAR(255) NOT NULL,
    kind VARCHAR(20) NOT NULL DEFAULT 'content',
    body_html TEXT NOT NULL,
    description VARCHAR(300) NOT NULL DEFAULT '',
    options TEXT NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'draft',
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE TABLE media_folders (
    -- A folder in the media library (Admin -> Media), inside another (parent_id) or at the top (NULL). Folders only
    -- organise the library: a file keeps its address (public/uploads/<year>/<month>/...) whichever folder it's in,
    -- so moving one never breaks a link. Deleting a folder moves what's in it up a level (done by the app).
    id {PK},
    parent_id BIGINT NULL REFERENCES media_folders(id) ON DELETE CASCADE,
    name VARCHAR(100) NOT NULL,
    created_at VARCHAR(19) NOT NULL
, deleted_at VARCHAR(19) NULL){ENGINE};

CREATE INDEX media_folders_parent ON media_folders (parent_id);

CREATE TABLE categories (
    -- A category of articles. parent_id: the category it's in (one level: a sub-category has no sub-categories).
    -- sort: how its page lists articles: newest | oldest (a guide, read in order) | title.
    -- position: the order categories are listed in (then by name). Times are UTC.
    id {PK},
    parent_id BIGINT NULL REFERENCES categories(id) ON DELETE SET NULL,
    slug VARCHAR(190) NOT NULL UNIQUE,
    name VARCHAR(100) NOT NULL,
    description TEXT NOT NULL,
    sort VARCHAR(10) NOT NULL DEFAULT 'newest',
    position INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE INDEX articles_category ON articles (category_id, status, published_at);

CREATE INDEX media_deleted ON media (deleted_at);

CREATE UNIQUE INDEX users_slug ON users (slug);

CREATE INDEX users_role ON users (role);

CREATE INDEX users_status ON users (status);

CREATE TABLE comments (
    -- A comment on an article by someone signed in. body: plain text as typed (escaped when shown).
    -- status: visible | pending (waiting for approval) | hidden (taken down by a moderator). Times are UTC.
    id {PK},
    article_id BIGINT NOT NULL REFERENCES articles(id) ON DELETE CASCADE,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    body TEXT NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'visible',
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE INDEX comments_article ON comments (article_id, status, created_at);

CREATE INDEX comments_user ON comments (user_id);

CREATE INDEX comments_status ON comments (status, created_at);

CREATE TABLE rate_limits (
    -- One row per attempt at something limited (signing in, signing up, commenting), by bucket
    -- ("signin:<ip>", "comment:<user id>"). Rows older than the longest window are pruned as new ones arrive.
    id {PK},
    bucket VARCHAR(190) NOT NULL,
    created_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE INDEX rate_limits_bucket ON rate_limits (bucket, created_at);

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
