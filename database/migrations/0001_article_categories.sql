-- Patch 1 on baseline 4: Article categories
-- What it's for: articles filed under a category (one each, optional), categories with one level of
-- sub-categories, each with its own page at /category/<slug>, in the menu and in content imports.
-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders).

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

ALTER TABLE articles ADD COLUMN category_id BIGINT NULL REFERENCES categories(id) ON DELETE SET NULL;

CREATE INDEX articles_category ON articles (category_id, status, published_at);
