-- Patch 3 on baseline 5: Comments: replies, and closing them per article
-- What it's for: comments.parent_id = the comment this one answers (one level: a reply to a reply answers the same
-- top comment; NULL = a comment on the article). articles.comments_closed = 1 when that article takes no new
-- comments (the ones it has stay); 0 = it follows the site's setting `comments`.
-- Portable SQL for SQLite AND MySQL.
ALTER TABLE comments ADD COLUMN parent_id BIGINT NULL REFERENCES comments(id) ON DELETE CASCADE;
ALTER TABLE articles ADD COLUMN comments_closed SMALLINT NOT NULL DEFAULT 0;
CREATE INDEX comments_parent ON comments (parent_id);
