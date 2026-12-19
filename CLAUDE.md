# xepress: notes for Claude

A small CMS on phpxe (acidtumbleweed/phpxe): PHP 8.2+, Composer, SQLite (MySQL later), vanilla JS (no build step),
Bulma for the admin. README.md has the map of the code; themes/default/README.md is the theme format.

- **Schema changes = a new patch**: `php bin/xepress schema new "what"`, fill it in, `php bin/xepress schema check`.
  Never edit `database/baseline.sql`, `database/archive/`, or a patch that's been shared. Don't `cut` unless asked:
  cutting happens right before merging to main. Read database/README.md first. The system itself is the package
  acidtumbleweed/phpxe-schema (`Database\Schema`/`SchemaTool` = xepress's folder, name and 0.1 adoption over it): fix
  bugs there, not here. SQL must work on SQLite and MySQL
  ({PK}, {ENGINE}, BIGINT for columns pointing at an id, VARCHAR(19) UTC times from `Clock`).
- Settings, the active theme, a theme's settings/layout/CSS are rows in `settings` (`SiteTheme`), not schema.
- **Commands** live in `src/Console/Commands.php`, shared by `bin/xepress` and Admin → Tools: fixed PHP, never a
  shell. A command that changes files belonging in git (schema new/cut) is `web => false`.
- **Themes** (`src/Theme/`): a theme is theme.json + components/ (used as `<theme-name>`) + optional overrides/ +
  assets/. Each theme compiles on its own into build/themes/<slug> (`Themes::Build`, swapped in only when it
  compiles; the last error in build/themes/<slug>.error). Built-in themes (themes/) are read-only in the admin;
  copies and submitted .zips live in storage/themes. Everything an owner enters goes through `Fields::Clean`
  (settings) or `Blocks::CleanLayout` (layouts); URLs through `Fields::SafeUrl`. A .zip goes through
  `ThemePackage` (allowlist of files, no PHP, read entry by entry, must build). New block type = `Blocks::Types()`
  + a branch in views/site-components/block.html + the theme README. New setting type = `Fields` + setting-field.html
  + appearance.js `fieldHtml` + the README table.
- **Theme code changes go through `CodeGate`** (src/Security/CodeGate.php): server switch `Config::ThemeCode()`
  ('theme_code' in storage/config.php, never an admin setting) + a password confirmation in the last
  `Auth::CONFIRM_SECONDS` (sign-in and install count; a `password` field in the same POST confirms) + an `admin_log`
  entry (`AdminLog`). A new action that changes theme code must call `$gate->Check()` and log what it did.
  Customize/Layout/activate are data, not code: no gate.
- **Sessions** live in the main site's storage/sessions (NativeSession, `IDLE_SECONDS` = a day; sign-ins in PHP's own
  folder are carried over once), never PHP's folder: shared hosts empty that after ~24 minutes and people lost what they
  were saving. The editors (admin.js) ping GET /admin/ping every 5 minutes, warn when signed out, and keep a copy of
  each save in localStorage (`xp-editor-copy:<form action>`), offered back when the save didn't land.
- **Previews** = POST /admin/articles|pages[/{id}]/preview (the editor's unsaved form, the Preview button + toolbar eye in
  admin.js, sent by a form of its own to another tab) and GET /admin/articles|pages/{id}/preview (as saved: drafts,
  pending, scheduled; lists link it): `AdminController::Preview`/`PagesController::Preview` build the row (body through
  `Html::Clean`) and `SiteController::PreviewArticle/PreviewPage` draw it with the theme and components, no comments,
  `PreviewBar` (bar in components.css, noindex, no-store); under /admin, so never counted. Never saved. Keep PreviewTest green.
- The article/page editor (Jodit) is themed in public/assets/jodit-theme.css, loaded AFTER jodit.min.css (same-specificity
  rules there would otherwise lose). Check its dialogs and pop-ups in both schemes when touching it.
- Admin colours: use Bulma variables and the admin's `--xp-muted` / `--xp-danger-text`; never Bulma's `is-light` tag
  colours or `has-text-grey-light` as they come (too faint in one scheme). Check new screens in light and dark.
- **Pages** (`PageRepository`, `SiteController::Page`, route `/{slug}` registered LAST; reserved slugs in
  `PageRepository::RESERVED`) and the **menu** (`Content\Menu`, JSON in setting `menu`, one level of children) are
  drawn by themes via `components/page.html` (`{content}`) and the `menu` block / `{menu}`; views/site-components/
  theme-page.html is the fallback for themes without page.html. Setting `front_page` = a page id (published only).
- **Categories** (`CategoryRepository`, table `categories`, `articles.category_id`; one per article, one level of
  sub-categories, `sort` newest|oldest|title): page `/category/{slug}` (`SiteController::Category`, drawn with the
  theme's `page` component as a feed, `content[isCategory]`), admin `CategoriesController` (Articles → Categories tab),
  menu kind `category`, blocks `categories` and `contents` (a docs-style tree: categories → articles, `SiteTheme::ContentsTree`), feed pages' `options.categories` (a list of ids; older pages' single `category` read by `PageRepository::FeedCategories`). Setting/field type `categories` (slugs; themes only, refused for plugins in `Plugin\Api`). Built-in themes: default, broadsheet, reference (documentation: contents tree, outline, callouts via assets/reference.js). In content files: section `categories`,
  `category` on articles/feed pages/menu items (`categories`, a list, on feed pages), `category:<slug>` links, import option `categories` (a list of slugs =
  only those articles; CLI `--category=`).
- **Media folders** are virtual (`media_folders`, `media.folder_id`): never move files on disk when filing them.
  Deleting = the **recycle bin** (`deleted_at` on media/media_folders; a folder takes everything inside with the same
  time, so Restore brings back exactly that); only Purge/Empty removes files (`MediaStore::Remove`). Every query for
  the library, pickers, totals, search, export and import reuse must skip binned rows (`deleted_at IS NULL`).
- **Thumbnails** (`Content\Images`, GD): uploads over 480 px get copies `thumb` (fits 480) and `medium` (fits 1600),
  `<stem>-thumb.webp` etc., in `media.variants` (JSON; kept only when lighter than the original and within the quota;
  never for avatars). `Present::Sizes` gives `thumb`/`medium`/`srcset`/`sizes` to covers, theme images and blocks;
  `Content\Responsive` adds srcset/lazy to body `<img>`s at render (stored HTML untouched). Optimise = POST
  /admin/media/optimise (`MediaStore::Optimised`, new name on a format change + `MediaRepository::RewriteReferences`)
  and setting `media.optimise` (Settings → Images) for new uploads; CLI `media thumbnails`. Removing a file =
  `MediaStore::RemoveMedia` (takes its copies). Keep ImagesTest green.
- **Storage limit** = `Storage\Quota`: 'storage_limit' (bytes) in a site's storage/config.php; the MAIN site's (or env
  XEPRESS_STORAGE_LIMIT) is global = main + every sub-site's uploads, a sub-site's own is extra; always keep `RESERVE`
  free on the disk. Usage = each site's uploads folder (library, bin, profile pictures), cached in
  storage/storage-usage.json, adjusted by `Added/Removed` and walked again after `RECOUNT`. Every file stored goes
  through `MediaStore` with a Quota (`Check` before the move); a new way to store files must too. Imports check the
  total first (`ContentImport::CheckRoom`). Admin → Tools → Storage (`StorageController`, capability `storage` = owner,
  password, logged `storage.limit`; limits only editable on the main site); CLI `storage`, `storage limit <size|off>`.
  Keep StorageTest green.
- **Plugins** (`src/Plugin/`, docs/PLUGINS.md): folders with plugin.json + PHP; `Plugins` loads the enabled ones
  (list in storage/plugins.json; safe mode = none) on every request into a `Registry` via `Api`. Everything a plugin
  may do goes through `Api`: never hand plugins the Database, sessions, users' rows or Config. A failing Register()
  switches the plugin off. Components: plugin `components/*.html` compiled into every theme build (Themes::Build) and
  drawn by `Plugin\Components` (embeds in bodies via `Content\Embeds`, blocks "p-<slug>-<name>"); admin pages
  compiled into build/plugins/<slug>. An embed is an EMPTY `<figure class="xp-embed xp-place-* xp-width-*">` in the
  stored HTML (`Html::Clean` → `Embeds::Strip`); the editor draws it live from POST /admin/components/preview and
  strips the drawing in Jodit's `afterGetValueFromEditor`; placement CSS is public/assets/components.css (site + editor).
  Bundled (the only ones that ship): plugins/world-clock, plugins/ads (own ads + network code via `Api::CheckCode`; AdsTest). Magic: The Gathering lives in acidtumbleweed/xepress-mtg (installed as a .zip; its tests run inside an xepress checkout). Installing/enabling goes through `CodeGate::CheckPlugin` and the admin log. **Versions**: plugin.json `version` + `requires` ({"xepress": ">=0.3.0", "php": ">=8.2"}; `Plugin\Requires`: ranges
  >=, >, <=, <, =, ^, bare = >=, `||`; `Compare()`), checked by `PluginPackage::Install` and `Plugins::Instantiate` (so
  enable and every load: a site that stops fitting switches it off with the reason). **Marketplaces** = `Plugin\Marketplace`:
  https:// JSON lists anyone hosts (format in docs/PLUGINS.md), setting `plugin_sources` (≤ `MAX_SOURCES`), what they said
  in storage/cache/plugin-sources.json (asked again after `FRESH`; the Plugins page reads it offline for "update out");
  Admin → Plugins → Find plugins (`PluginController::Browse/Sources/MarketInstall`, logged plugin.source/plugin.install):
  the newest stable version that fits, download sha256-checked and its slug must match, then `PluginPackage::Install`
  like an upload (CodeGate). `bin/xepress plugin market <folder>` writes a list for a folder of zips. The official marketplace = marketplace/ (boards, highlight, magic-cards zips + plugins.json; `DEFAULT_SOURCES` = its raw main-branch URL, listed while setting `plugin_sources` is unset; never change a listed zip, publish a new version: marketplace/README.md; left out of release packages). `bin/deploy version <v>` only tags when Config::VERSION already is <v>. Keep MarketplaceTest green. Plugin pages: `Api::Page` (components/<view>.html inside the theme's page via `SiteController::PluginPage`), `Address` (a top-level address, `Registry::addresses`, routes added before `/{slug}`, `PageRepository::$taken`), `Link`, `CsrfToken/CsrfValid`, `Markdown` (`Content\UserHtml`: strict, for members' text), `StoreImage/RemoveImage` (uploads/plugins/<slug>, `MediaStore` + Quota), `Roles/Rank`, `AdminPage(..., $allow)` (checked in `App::AdminGate`) + `AdminMenu`; App lends these through `Plugin\SiteServices`.
- **Content as data** (docs/CONTENT.md): `Content\ContentPackage` (a .json, .zip or folder; files read by clean
  relative path only), `ContentImport` (`Plan()` changes nothing, `Apply()` does exactly that; errors block, warnings
  don't; bodies through `Html::Clean`, files through `MediaStore`; `media:`/`article:`/`page:`/`category:` references), `ContentExport`
  (the reverse), `Markdown` (small, its output is always cleaned). Entry points: Admin → Tools → Import & export
  (`ContentController`, two steps, logged `content.import`), the installer's Start with (packs in `content/<name>/`),
  `bin/xepress content import|export`. A new kind of content or setting = read it in `ContentImport`, write it in
  `ContentExport`, document it in docs/CONTENT.md, and keep the round trip test (ContentTest) passing. Theme image
  settings/blocks travel as `media:<key>` (`MapImages`).
- **People & roles** (`Security\Roles`: roles = `DEFAULTS` (owner > admin > editor > moderator > author > contributor >
  member, `rank` 100/50/40/35/30/20/10) + the owner's changes and own roles in table `roles` (`RoleRepository`, loaded by
  `Roles::Define` once a request in App; People → Roles = `RolesController`, capability `roles` = owner, logged role.*).
  Grants = `MATRIX` (kind × action → '' | own | all: articles c/r/u/publish/d, pages, menu, categories, media, comments
  (own = on their articles), reports, people (+ban, always only people ranked below)) + `POWERS`; `OWNER_ONLY` never
  grantable. Ask with `Roles::Can($user, 'articles.all' | 'pages.delete' | power)` (old names in `CAN` map onto the
  matrix), `Allows($user, $kind, $action, $ownerId)` for one thing, `Scope()`; `admin` = any grant beyond comments.create
  and author.page; `Home()` = where /admin sends someone who can't see articles. A new admin power = a `POWERS` entry
  (or a `MATRIX` action) + its `ROUTES` entry + the guide's roles article. `CORE` roles (owner, admin, member) always exist;
  built-ins keep their rank; an unknown role counts as a member. `ROUTES` = admin route prefix → capability,
  longest wins, unlisted /admin routes need `site`; `App::AdminGate` checks every /admin request before its controller:
  no role = redirect to /account, missing capability = views/pages/admin/forbidden.html 403). `UserRepository` never returns password hashes; `Roles::CanManage`/`CanBan` = who
  may change/ban whom (rank below yours; nobody changes the owner). Accounts: `AccountController` (/signin,
  /join (setting `registration`), /account), `UsersController` (Admin → People). **Bans** (`status` banned,
  `ban_reason`, `banned_until` (NULL = for good), lifted by `UserRepository::Prepare` when the time's up; Auth signs
  banned people out); logged `user.ban`/`user.unban`. Contributors' "publish" = `pending` (waiting for review);
  authors and contributors only see/change their own articles (`AdminController::CanEdit/NewStatus`); media:
  `media.upload` (authors) uploads and changes files they uploaded (`media.uploaded_by`), `media.all` (editors) the
  rest, folders and the bin. A new admin screen = a `ROUTES` entry (else it needs `site`). Rate limits: `RateLimit`.
- **Plugins and people**: `Api::User()/Users()/UserBySlug()` give public profiles only (never email); `Api::Database()`
  = `Plugin\Store`, the plugin's own SQLite file (storage/plugin-data/<slug>.sqlite, removed with the plugin, no
  ATTACH/PRAGMA); `Api::On()` events from `Api::EVENTS` fired with `Registry::Fire` (user.deleted/banned/unbanned/
  joined): a new account event = an `EVENTS` entry + a `Fire` where it happens + docs/PLUGINS.md.
- **Email** (`src/Mail/`): `MailConfig` = storage/config.php `mail` (transport smtp|log|off, host/port/encryption,
  `noreply` + `contact` mailboxes, each address/name/username/password; empty username = the address; contact without
  a password sends through noreply's login; old top-level username/password = noreply's, in `Normalise`) + `url` (the site's address: every
  emailed link = `Mailer::Link()`, NEVER the request's Host); written by the installer and Settings → Email
  (`EmailController`, owner `mail.server`, password confirmation, `AdminLog` mail.settings); passwords never printed.
  `Templates` (verify, reset, contact_notify, contact_reply; `ALL` = label/from/placeholders/defaults; settings
  `mail.design` + `mail.template.<key>`; Markdown, `{{placeholders}}` escaped, links http(s)/mailto only, styles
  inlined) edited in Settings → Email designs (`mail.templates`, preview POST /admin/email/preview). `Mailer::Send()`
  never throws, logs to `mail_log`; tests set `Mailer::$outbox = []`. `Tokens` (`user_tokens`, SHA-256, one use,
  verify 48 h / reset 1 h). `AccountController`: /verify/{token}, /forgot (same answer for unknown addresses, rate
  limited), /reset/{token}, email changes wait for the new address. Contact form = `ContactController` (setting
  `contact_page`, drawn after that page's text via `SiteController::$contactForm`, honeypot, rate limit;
  `contact_messages`/`contact_replies`; Admin → Messages = `messages`). A new email = a `Templates::ALL` entry
  (+ `Samples`) and a `Send()` where it happens. With email off nothing breaks (no verification asked, no reset).
- **Sub-sites** (`src/Sites/`, README "Sub-sites"): `sub/<name>/` = a front door (index.php defines `XEPRESS_SITE` and
  returns public/index.php; .htaccess) + its own storage/ (config: `site`, `url`), uploads/, build/; `Config::ForSite`,
  `IsSub()`, `Main()`, `SitesFolder()` (XEPRESS_SITES in tests). Accounts are the main site's: `SharedAccounts::Sync`
  copies the signed-in person into the sub-site's own users table (`UserRepository::Mirror`, never the password; picture
  = a full URL) with the sub-site's role (main owner = owner; others member until `Give`n a role in its People). Sign
  in/join/account routes on a sub-site redirect to the main site (`App::AccountsOnMain`; main's `?next=` accepts the
  sub-sites' addresses only). Shared cookie `xepress_shared` on `cookie_domain` (set by the first sub-site; sessions in
  main storage/sessions; the old session is carried over), CSRF token per site (`Csrf` `_csrf.<name>`). Bans, deleting
  accounts, handing over, updates and Admin → Sites (`SitesController`, owner, password, logged `site.create/remove`)
  exist on the main site only. A sub-site rebuilds when its build/version differs from the main site's
  (`App::BuildSubSite`); `sub/` is `Deployer::ServerOwned`. CLI `site list|new`, `--site=<name>`. Keep SitesTest green.
- **Who can see what** = `Security\Visibility` (one per request, built in App from the role + setting `visibility`):
  levels public < member < contributor < author < editor < admin (owner sees all); column `visibility` on articles,
  pages, categories (NULL = inherit: article → category → parent category → site). Outside /admin the repositories get
  `For($viewer)` and leave hidden rows out of every list/count/neighbour (`ArticleRepository::Visible`,
  `CategoryRepository::All`, `PageRepository::Published`; `CategoryRepository::Everything` is unfiltered); direct
  access goes through `SiteController::Restricted` (visitor = sign-in page 403, else 404). Menu items carry `show`
  ('' | visitors | a level, `Menu::ShowOptions`). A new kind of content = a `visibility` column + its level in
  Visibility + the filter in its repository + import/export. Uploaded files stay public URLs. Keep VisibilityTest green.
- **Account links on the site** = `{account}` (`Theme\AccountLinks::For`, shared in App: signin/join (join only while
  `registration` is open; a sub-site asks the main site), account, admin/write only when the role allows, `canEdit` =
  `articles.all`, `items`, sign-out POST with `token` (only for signed-in people) + `next`), `<account-menu>`
  (views/site-components/account-menu.html, `<details>` menu, base CSS in public/assets/components.css inside
  `@layer xp-account` so themes win; components.css is linked on every site page) and the `account` block. Built-in
  themes: setting `account` (menu|links|off). Themes never show admin links on `{user?}` alone.
- **Reports** (`ReportRepository`, table `reports`: kind + target (an id as text), title/url/owner copied when sent,
  reason from `REASONS`, note, status open|resolved|dismissed, outcome): one open report per reporter per thing;
  `Content\ReportTargets` = what a kind/id is (`Find`, visibility checked; null = gone) for comment/user/article/page
  and plugins' "<slug>/<type>" (`Api::Reportable($type, $label, $describe, $actions)`, `ReportUrl`, `Report`; in
  `Registry::reportables`). Site: GET/POST /report (?kind&id or ?on=<route>; signed in, never your own, `RateLimit`
  report:<id> 10/h 40/day), the comment's Report fold, "Report this page" in `{account}`. Admin → Reports
  (`ReportsController`, `reports.read`; closing = `reports.update`, all of one thing's reports at once, with an action:
  comment hide/delete, article unpublish, a plugin's), logged `report.close`, events `report.created`/`report.closed`.
  A new reportable kind = a `KINDS` entry + a `Find` branch (+ actions in `Close`). Keep ReportsTest green.
- **Analytics** (`Analytics\Analytics`, tables `analytics_days`/`_views`/`_visitors`/`_referrers`/`_clicks`, counts per
  UTC day): `App` records every GET site page answered 200 HTML outside /admin (`Record`: home/article/page/category/
  author by `target_id`; public vs member views; robots, DNT/GPC and prefetches skipped). No cookies, no IPs: visitors
  = today's 16-hex hash of a daily salt (storage/analytics-salt.json, overwritten daily) + host + IP + user agent, old
  days' hashes deleted. Referrers = host only. Outbound clicks = public/assets/analytics.js (added to `{theme[style]}`
  by `SiteTheme::PluginHead`) beacons POST /analytics/click (own pages only). Admin → Analytics (`AnalyticsController`,
  power `analytics`: admin, editor), setting `analytics` on|off, clear; logged `analytics.*`. Request headers =
  `Request::Header()` (only the few in `Request::Headers`). Never store an address or anything per person. Keep
  AnalyticsTest green.
- **Comments** (`CommentRepository`, table `comments`: plain text, `parent_id` = one level of replies (a reply to a reply
  answers the top comment), status visible|pending|hidden; `CommentsController`): settings `comments` on|off and
  `comments_moderation` none|first|all; `articles.comments_closed` (editor "Allow new comments"; content key
  `"comments": "closed"`). The section is HTML drawn by `CommentsController::Html` (no JS: replies and delete
  confirmations are `<details>`), placed by a theme with `{comments}` in article.html, else appended to the body
  (`SiteTheme::DrawsComments`; pages drawn by article.html get `comments` = '' from `Themes::DEFAULTS`).
  Posting: POST /article/{slug}/comments (signed in, confirmed email while mail is on, `RateLimit` comment:<id>,
  visibility checked); `Moderates()` = `comments.all`, or `articles.publish` on your own article (never held back);
  Admin → Comments (route `/admin/comments` = articles.publish; authors see their articles' only); POST
  /comments/{id}/delete = the writer or a moderator. Email `comment_notify` to the article's author; `comment_reply` (`NotifyReply`) to the people a reply answers once it's visible (also on approval), unless `users.reply_emails` = 0 (account page). Deleting
  comments/articles removes replies in code (MySQL ignores the added column's REFERENCES). Comments are never
  exported. Lists carry `comment_count` via `ArticleRepository::CountComments`. Keep CommentsTest green.
- **Author pages** = `/author/{slug}` (`SiteController::Author`, `Present::Author`, drawn with the theme's `page` as a
  feed, `content[isAuthor]`, `content[author]`): active people with `author.page` or a published article; articles
  filtered by the viewer. `article[authorUrl]` links bylines.
- **A git checkout rebuilds itself after a pull**: build writes build/source (`Commands::SourceStamp` = VERSION + the
  commit, read from .git without git, or env `XEPRESS_SOURCE` for a packaged copy); `App::BuildAfterPull` (web requests
  only, not CLI/tests) rebuilds once when it differs, or when an `XEPRESS_BUILD` folder is empty. **Desktop app**
  (phpxe-desktop's examples/xepress, README "As a desktop app"): env `XEPRESS_STORAGE`/`XEPRESS_UPLOADS`/`XEPRESS_BUILD`
  (main site's build/, `Config::Build`) in the app's data folder, `XEPRESS_UPDATES=0`. **Packed** (phpxe-desktop
  `protect: pack`, required by xe-market's official list): the code runs from `phar://…/app.phar`, read-only, where
  `glob()` finds nothing and `realpath()` is false: code that lists or resolves files of the code (themes, plugins,
  content packs, schema patches, assets) uses `Support\Files::Glob/Real`, never the bare functions. Keep FilesTest green;
  xe-journal's tests run a packed copy.
- **Desktop mode** (`Desktop\Desktop`, `DesktopController`, README "As a desktop app"): `On()` = XEPRESS_DESKTOP=1 +
  PHPXE_DESKTOP=1 + a PHPXE_TOKEN + a loopback request (never on a web server). Installs itself on the first request
  (`Install`: owner `Desktop::EMAIL` with a random password, env title/theme/content, mail off, `desktop` + `updates`
  false in config) and `Gate()` (before the router, after `$auth`) signs the owner in, sends account pages to /admin
  and makes Sign out a no-op or **Lock**. Optional lock = `desktop_lock` (a hash in storage/config.php, never a setting):
  /unlock (RateLimit), POST /lock, /admin/desktop (OWNER_ONLY `desktop`, logged `desktop.lock`); an unlock holds for
  one run (`_desktop_run` = hash of PHPXE_TOKEN). **Drive vault** = `Desktop\DriveVault` (xe-agent's local API read from
  phpxe-desktop's service advert, no package; hello as PHPXE_APP_ID, key in storage/xe-agent.key; tests set `$transport`):
  `ContentController::VaultSave/VaultLoad` (POST /admin/tools/content/vault/save|load, logged `content.vault`; the copy
  read back goes through the normal Plan/Import), waits inside `Session::Released()` so other windows keep working. `Auth::$desktop`: true = always confirmed (no lock), a closure =
  confirmations take the passphrase. View var `desktop` ('' | open | locked). Keep DesktopTest green.
- **Windows** (public/assets/windows.js, on every admin page and site page via `SiteTheme::PluginHead`): `data-window=
  "<name>"` links open `phpxe.window.open` (label = name; an existing one is focused) or a named tab. Editors carry
  `opened_at` (the row's updated_at when opened): `Save` refuses (422) a save over a newer version once, then the form
  carries the newer time. A save leaves `_xp_saved` (kind, id, urls) that the next editor draws as `[data-xp-saved]`
  once (`AdminController::TakeSaved`); windows.js emits `xepress.saved`, pages at those urls reload, editors
  (`data-xp-item`) show a note (admin.js). Keep WindowsTest green.
- Site pages (views/site/*) are one line each; site templates get `{theme}`, `{layout}`, `{page}` from
  `SiteTheme::Globals`. Admin pages: views/pages/admin, Bulma components; the admin bar = `App` `$menu` items in groups (Content, Community, Analytics, Site; `MenuGroups`: dropdowns, a group of one = a link, waiting counts summed on the group): a new screen goes into a group there; every POST checks CSRF (`Guard($r, true)`),
  every value printed through phpxe (escaped) or `View::Html` for cleaned HTML only.
- In phpxe templates a literal `{name}` is written `\{name}` (or `&#123;name}`); `<?php` is refused. A `class` on a
  component joins its root element's class (`<bulma-box class="mt-4">` = `class="box mt-4"`).
- A site variable some pages don't set gets its value in `Themes::DEFAULTS` (compiled into every theme build: `comments`
  = '' for pages drawn by article.html), never a `+= [...]` in a route. Runtime errors name the template and line.
- Tests (must stay green): `composer test` (PHPUnit, real app in-process). Browser checks with Playwright against
  `PHPXE_REWRITE=1 php -S 127.0.0.1:8120 -t public public/index.php`.
- **Deploy** (`bin/deploy`, src/Deploy/, README "Without SSH: deploy over FTP"): a developer CLI, never in Commands or
  on the web. `Package` = a clean copy of a commit (local clone + `composer install --no-dev`, minus `EXCLUDE`);
  `Deployer` uploads what changed vs `storage/deploy-manifest.json` (temp name + rename on a live site, entry points
  `LAST`), deletes only files from that manifest, never anything `ServerOwned` (storage/, public/uploads/). Targets in
  the gitignored deploy.json; FTP password only from the environment or a prompt. Remotes: `FtpRemote` (FTPS by
  default), `FolderRemote` (tests). Keep DeployTest green.
- **Updates** (`src/Update/`, `UpdatesController`, Admin → Tools → Updates, capability `updates` = owner; CLI
  `update check|apply`): `Updater` reads the latest GitHub release (`Config::UpdateSource`, cached in
  storage/update-check.json, which the menu's "(update)" reads without calling out), downloads `xepress-<v>.zip` +
  `.zip.sig`, `Release::Verify` against `ReleaseKeys::KEYS` (Ed25519 over "xepress release\n<v>\n<sha256>\n"; version
  inside the signature), unpacks clean paths only, checks `Config::VERSION` inside, backs up replaced files to
  storage/backups/, applies with `Deployer` + `FolderRemote` on the site's own root, then a NEW request runs `Finish`
  (build). The site's version IS `Config::VERSION`. Refused on a git checkout, unwritable code, `'updates' => false`,
  no keys. A private repository = `update_token` in storage/config.php (Admin → Tools → Updates, password, logged; or env XEPRESS_UPDATE_TOKEN), sent only to the feed's host; files through the API's asset URL, the redirect followed without it. sodium_compat stands in for a missing sodium extension. Releases are built by GitHub Actions (.github/workflows/release.yml) on a pushed tag v<v>, signed with
  the repository secret XEPRESS_RELEASE_KEY: `bin/deploy version <v>` (bump Config::VERSION, commit, tag), push;
  `bin/deploy release <v>` is the build step (key from XEPRESS_RELEASE_KEY or the key file); `release-key` once ever
  (refuses when ReleaseKeys lists one, unless --another). No release step may depend on one computer. Logged `site.update`.
  Keep UpdateTest green.
- Server: README "Install on a server". The web server needs write access to storage/, public/uploads/, public/plugins/ and build/
  (group www-data); run CLI commands on servers as `sudo -u www-data php bin/xepress ...`.
