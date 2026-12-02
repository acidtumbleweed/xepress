# Content packs

Each folder here with a `content.json` is a content pack: the installer's **Start with** and Admin → Tools →
Import & export offer it by its `title` and `summary`. The format is in [docs/CONTENT.md](../docs/CONTENT.md).

## The packs

- **`xepress-guide/`** (*The xepress guide*): xepress's own site. It has a front page, a features page and a "get it"
  page, plus 28 long-form articles that explain everything xepress does. The articles sit in one top-level category,
  `xepress`, with one sub-category per chapter, each sorted oldest first so it reads in order. To add only the guide
  to an existing site, without changing its settings, theme, menu or pages:

  ```bash
  php bin/xepress content import xepress-guide --category=xepress --no-site --no-theme --no-menu --no-pages
  ```

  The articles are Markdown in `articles/` and the pages are in `pages/`. Edit them there, then import with `--update`.
  A test (`CategoriesTest::testTheBundledContentPacks`) checks that every pack imports with no errors or warnings.
  When xepress gains a feature, update the chapter that covers it.
