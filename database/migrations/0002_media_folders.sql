-- Patch 2 on baseline 3: Media folders
-- What it's for: folders (and sub-folders) to organise the media library.
-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders). If the two need
-- different SQL, add 0002_media_folders.mysql.sql beside this file.
-- New tables: explain them INSIDE the CREATE TABLE. Never edit this once shared.

CREATE TABLE media_folders (
    -- A folder in the media library (Admin -> Media), inside another (parent_id) or at the top (NULL). Folders only
    -- organise the library: a file keeps its address (public/uploads/<year>/<month>/...) whichever folder it's in,
    -- so moving one never breaks a link. Deleting a folder moves what's in it up a level (done by the app).
    id {PK},
    parent_id BIGINT NULL REFERENCES media_folders(id) ON DELETE CASCADE,
    name VARCHAR(100) NOT NULL,
    created_at VARCHAR(19) NOT NULL
){ENGINE};

CREATE INDEX media_folders_parent ON media_folders (parent_id);

ALTER TABLE media ADD COLUMN folder_id BIGINT NULL REFERENCES media_folders(id) ON DELETE SET NULL;
