-- Patch 2 on baseline 0: Media library
-- xepress 0.1's migration 2: uploaded files, and cover images for articles.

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

ALTER TABLE articles ADD COLUMN cover_id BIGINT NULL REFERENCES media(id) ON DELETE SET NULL;
