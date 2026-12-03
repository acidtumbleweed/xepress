-- Patch 2 on baseline 4: Media recycle bin
-- What it's for: deleting a file or a folder in Admin -> Media puts it in a recycle bin instead of removing it.
-- deleted_at (UTC, from Clock) = when it went in; NULL = in the library. A deleted folder takes everything inside it
-- (its folders and their files, however deep) with the same deleted_at, so restoring it brings back exactly that.
-- Binned files stay on disk and keep their addresses until the bin is emptied (purged).
-- Portable SQL for SQLite AND MySQL.

ALTER TABLE media ADD COLUMN deleted_at VARCHAR(19) NULL;

ALTER TABLE media_folders ADD COLUMN deleted_at VARCHAR(19) NULL;

CREATE INDEX media_deleted ON media (deleted_at);
