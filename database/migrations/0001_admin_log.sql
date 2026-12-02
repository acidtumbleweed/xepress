-- Patch 1 on baseline 2: Admin log
-- What it's for: an audit log of theme code changes and password confirmations (Admin → Tools).
-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders). If the two need
-- different SQL, add 0001_admin_log.mysql.sql beside this file.
-- New tables: explain them INSIDE the CREATE TABLE. Never edit this once shared.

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
