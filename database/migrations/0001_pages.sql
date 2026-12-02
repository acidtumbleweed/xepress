-- Patch 1 on baseline 3: Pages
-- What it's for: pages (static content or an article feed) beside articles. The menu is a setting, not a table.
-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders). If the two need
-- different SQL, add 0001_pages.mysql.sql beside this file.
-- New tables: explain them INSIDE the CREATE TABLE. Never edit this once shared.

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
