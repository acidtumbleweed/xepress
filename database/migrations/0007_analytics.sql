-- Patch 7 on baseline 5: Analytics
-- What it's for: counting visits to the site without cookies or IP addresses (Admin → Analytics). Everything is a
-- count per day; nothing says who looked at what.
-- Portable SQL for SQLite AND MySQL.
CREATE TABLE analytics_days (
    -- One row per day (UTC, Y-m-d): views by visitors (not signed in) and by signed-in people, and how many different
    -- visitors (from analytics_visitors, counted as they arrive).
    id {PK},
    day VARCHAR(10) NOT NULL,
    public_views INTEGER NOT NULL DEFAULT 0,
    member_views INTEGER NOT NULL DEFAULT 0,
    visitors INTEGER NOT NULL DEFAULT 0
){ENGINE};
CREATE UNIQUE INDEX analytics_days_day ON analytics_days (day);

CREATE TABLE analytics_views (
    -- Views of one address on one day. kind = home | article | page | category | author; target_id = the article's,
    -- page's, category's or person's id (NULL for home), so renaming keeps the history.
    id {PK},
    day VARCHAR(10) NOT NULL,
    path VARCHAR(255) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    target_id BIGINT NULL,
    public_views INTEGER NOT NULL DEFAULT 0,
    member_views INTEGER NOT NULL DEFAULT 0
){ENGINE};
CREATE UNIQUE INDEX analytics_views_day_path ON analytics_views (day, path);
CREATE INDEX analytics_views_target ON analytics_views (kind, target_id, day);

CREATE TABLE analytics_visitors (
    -- Today's visitors, only to count each once: hash = 16 hex characters of SHA-256 over a salt that changes every
    -- day (storage/analytics-salt.json, overwritten, never kept), the site, the address and the browser. Yesterday's
    -- rows are deleted, so nothing links one day's visitor to another's, and no address is ever stored.
    id {PK},
    day VARCHAR(10) NOT NULL,
    hash VARCHAR(16) NOT NULL
){ENGINE};
CREATE UNIQUE INDEX analytics_visitors_day_hash ON analytics_visitors (day, hash);

CREATE TABLE analytics_referrers (
    -- Where visitors came from: the other site's host name only (never the full address), per day.
    id {PK},
    day VARCHAR(10) NOT NULL,
    host VARCHAR(255) NOT NULL,
    views INTEGER NOT NULL DEFAULT 0
){ENGINE};
CREATE UNIQUE INDEX analytics_referrers_day_host ON analytics_referrers (day, host);

CREATE TABLE analytics_clicks (
    -- Links to other sites that people clicked, per day. url_hash = SHA-1 of url (for the unique index: urls are long).
    id {PK},
    day VARCHAR(10) NOT NULL,
    url_hash VARCHAR(40) NOT NULL,
    url VARCHAR(500) NOT NULL,
    host VARCHAR(255) NOT NULL,
    clicks INTEGER NOT NULL DEFAULT 0
){ENGINE};
CREATE UNIQUE INDEX analytics_clicks_day_url ON analytics_clicks (day, url_hash);
