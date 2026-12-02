# xepress default theme

A theme is a phpxe plugin. xepress loads it with the prefix `theme-` and its pages call three components, so a theme
must provide at least:

| Component | Page | Variables it can use |
|---|---|---|
| `home` | the front page | `articles`, `pagination` |
| `article` | one article | `article`, `newer`, `older` |
| `not-found` | 404 | |

Every component also sees the site-wide variables: `site` (`title`, `tagline`), `base` (link prefix), `home` (home page URL), `path` (current URL), `theme[assets]`
(this theme's published `assets/` folder), `user` (the signed-in owner, if any), `year` and `version`.

Each article has `title`, `url`, `excerpt`, `body` (HTML), `author`, `date`, `datetime`, `minutes` and `editUrl`.
