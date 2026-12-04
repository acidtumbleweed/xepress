-- Patch 6 on baseline 5: Reports
-- What it's for: people reporting a comment, a person, an article, a page, or anything a plugin makes reportable,
-- and moderators dealing with them (Admin → Reports).
-- Portable SQL for SQLite AND MySQL.
CREATE TABLE reports (
    -- One report by one person. kind = comment | user | article | page | "<plugin>/<type>"; target = the thing's id
    -- (a string: plugins' ids needn't be numbers). title/url = what it was when reported (it may change or go);
    -- owner_id = whose it is (the comment's writer, the article's author ...). reason = a key of Reports::REASONS.
    -- status: open | resolved (something was done) | dismissed (nothing needed doing); every open report of the same
    -- thing is closed together, with closed_by/closed_at and outcome (what was done, in words).
    id {PK},
    kind VARCHAR(80) NOT NULL,
    target VARCHAR(64) NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    url VARCHAR(500) NOT NULL DEFAULT '',
    owner_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    reporter_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    reason VARCHAR(20) NOT NULL,
    note TEXT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'open',
    closed_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    closed_at VARCHAR(19) NULL,
    outcome VARCHAR(255) NULL,
    created_at VARCHAR(19) NOT NULL
){ENGINE};
CREATE INDEX reports_target ON reports (kind, target, status);
CREATE INDEX reports_status ON reports (status, created_at);
