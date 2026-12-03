-- Who can see an article, a page or a category (Security\Visibility): the lowest level that may, from
-- public (everyone, signed in or not), member, contributor, author, editor, admin. NULL = inherit: an article
-- follows its category (a sub-category its parent), and everything ends at the site's setting `visibility`
-- (public when not set).
ALTER TABLE articles ADD COLUMN visibility VARCHAR(20) NULL;
ALTER TABLE pages ADD COLUMN visibility VARCHAR(20) NULL;
ALTER TABLE categories ADD COLUMN visibility VARCHAR(20) NULL;
