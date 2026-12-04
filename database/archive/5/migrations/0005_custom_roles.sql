-- Patch 5 on baseline 5: Custom roles
-- What it's for: the owner's changes to the roles the site comes with, and roles of their own.
-- Portable SQL for SQLite AND MySQL.
CREATE TABLE roles (
    -- One row per role the owner changed or added. The roles the site comes with live in the code
    -- (Security\Roles::DEFAULTS) until changed here; a built-in role without a row works as it came.
    -- slug = what users.role holds; role_rank 1-99 orders roles (people manage only people ranked below them; built-in roles
    -- keep their own rank); grants = JSON {"articles.update": "own"|"all", "<power>": true, ...};
    -- removed = 1 for a built-in role the owner took away (its people were moved to another role first).
    slug VARCHAR(20) PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    summary VARCHAR(255) NOT NULL DEFAULT '',
    role_rank INTEGER NOT NULL DEFAULT 10,
    grants TEXT NOT NULL,
    removed SMALLINT NOT NULL DEFAULT 0,
    created_at VARCHAR(19) NOT NULL,
    updated_at VARCHAR(19) NOT NULL
){ENGINE};
