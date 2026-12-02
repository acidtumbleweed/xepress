-- Patch 3 on baseline 4: Users, roles and comments
-- What it's for: more than one person. Anyone can make an account (if sign-up is open); an admin gives people a role:
-- owner > admin > editor > author > contributor; no role = member (can comment, and edit their own profile).
-- What each role may do is fixed in code (src/Security/Roles.php). Authors get a public page (/author/<slug>).
-- Signed-in people can comment on articles, when the site and the article allow it. Portable SQL for SQLite AND MySQL.

-- users.role: owner | admin | editor | author | contributor | member. status: active | banned (can't sign in;
-- ban_reason is shown to them, banned_until = when it lifts (NULL = never), banned_by/banned_at = who and when).
-- slug: their author page's address (filled in by the app). bio, website, avatar_path (under public/uploads):
-- what they say about themselves. Every account that exists before this patch belongs to the site's owner.
ALTER TABLE users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'member';
ALTER TABLE users ADD COLUMN status VARCHAR(12) NOT NULL DEFAULT 'active';
ALTER TABLE users ADD COLUMN slug VARCHAR(190) NULL;
ALTER TABLE users ADD COLUMN bio TEXT NULL;
ALTER TABLE users ADD COLUMN website VARCHAR(255) NULL;
ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) NULL;
ALTER TABLE users ADD COLUMN last_login_at VARCHAR(19) NULL;
ALTER TABLE users ADD COLUMN updated_at VARCHAR(19) NULL;
ALTER TABLE users ADD COLUMN ban_reason TEXT NULL;
ALTER TABLE users ADD COLUMN banned_until VARCHAR(19) NULL;
ALTER TABLE users ADD COLUMN banned_at VARCHAR(19) NULL;
ALTER TABLE users ADD COLUMN banned_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL;
UPDATE users SET role = 'owner';
CREATE UNIQUE INDEX users_slug ON users (slug);
CREATE INDEX users_role ON users (role);
CREATE INDEX users_status ON users (status);

-- articles.status gains 'pending' (a contributor's draft waiting for review). allow_comments: 1 = open (when the
-- site has comments on), 0 = closed for this article.
ALTER TABLE articles ADD COLUMN allow_comments INTEGER NOT NULL DEFAULT 1;

-- Who uploaded each file: authors manage only their own; editors and up manage every file.
ALTER TABLE media ADD COLUMN uploaded_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL;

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
