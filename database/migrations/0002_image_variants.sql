-- Patch 2 on baseline 5: Image variants
-- What it's for: smaller copies of large images (a thumbnail for the library and pickers, a medium size for pages),
-- made on upload and by "php bin/xepress media thumbnails". JSON: {"thumb": {"path", "width", "height", "size"},
-- "medium": {...}}; NULL = none (not an image, small enough already, or not made yet).
-- Portable SQL for SQLite AND MySQL.
ALTER TABLE media ADD COLUMN variants TEXT NULL;
