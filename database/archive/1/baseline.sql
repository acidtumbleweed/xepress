-- @baseline 1
-- xepress: the COMPLETE schema as of baseline 1. A fresh install runs this file (then any
-- patches in migrations/), and nothing from the past.
--
-- Made by `php bin/xepress schema cut` on 2026-12-02 from an empty database + patches:
--   0001 Initial, 0002 Media library
-- Explanations go INSIDE each CREATE TABLE so they survive the next cut.

CREATE TABLE users (
    -- The site's owner (one account for now; more authors later).
    id {PK},
    name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at VARCHAR(19) NOT NULL
){ENGINE};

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
, cover_id BIGINT NULL REFERENCES media(id) ON DELETE SET NULL){ENGINE};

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
){ENGINE};
