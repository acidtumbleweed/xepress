<?php

namespace Xepress\Tests;

use Xepress\Config;
use Xepress\Console\Commands;
use Xepress\Content\ContentExport;
use Xepress\Content\ContentImport;
use Xepress\Content\ContentPackage;

/**
 * Article categories: the admin (create, nest one level, delete), filing articles, the category pages, feed pages of
 * one category, the menu item, the Categories block, and categories in content files (import, export, choosing).
 */
final class CategoriesTest extends TestCase
{
    private function Category(string $name, array $extra = []): int
    {
        $response = $this->Post('/admin/articles/categories', ['name' => $name] + $extra);
        $this->assertSame(303, $response->status, self::Text($response));
        return (int)$this->Database()->Value('SELECT id FROM categories WHERE name = ?', [$name]);
    }

    public function testManagingCategories(): void
    {
        $this->Install();
        $guide = $this->Category('The Guide', ['description' => 'Read it in order.', 'sort' => 'oldest']);
        $start = $this->Category('Getting started', ['parent_id' => (string)$guide]);
        $news = $this->Category('News', ['slug' => 'latest']);
        $db = $this->Database();
        $this->assertSame('the-guide', $db->Value('SELECT slug FROM categories WHERE id = ?', [$guide]));
        $this->assertSame('latest', $db->Value('SELECT slug FROM categories WHERE id = ?', [$news]));
        $this->assertSame($guide, (int)$db->Value('SELECT parent_id FROM categories WHERE id = ?', [$start]));

        // One level deep: nothing goes inside a sub-category, and a category with sub-categories stays at the top.
        $deeper = $this->Post('/admin/articles/categories', ['name' => 'Deeper', 'parent_id' => (string)$start]);
        $this->assertSame(422, $deeper->status);
        $this->assertStringContainsString('one level deep', self::Text($deeper));
        $this->Post("/admin/articles/categories/$guide", ['name' => 'The Guide', 'parent_id' => (string)$news]);
        $this->assertNull($db->Value('SELECT parent_id FROM categories WHERE id = ?', [$guide]));
        $this->assertSame('danger', $this->session->TakeFlash()['type'] ?? null);

        $page = self::Text($this->Get('/admin/articles/categories'));
        $this->assertStringContainsString('Getting started', $page);
        $this->assertStringContainsString('/category/the-guide', $page);

        // Filing articles; the editor offers the categories.
        $this->assertStringContainsString('The Guide › Getting started', self::Text($this->Get('/admin/articles/new')));
        $one = $this->Write('Install it', 'Step one.', 'publish', ['category_id' => (string)$start]);
        $this->Write('Hello world', 'News.', 'publish', ['category_id' => (string)$news]);
        $this->assertSame($start, (int)$db->Value('SELECT category_id FROM articles WHERE id = ?', [$one]));
        $bad = $this->Post('/admin/articles', ['title' => 'Nowhere', 'body' => 'x', 'action' => 'publish', 'category_id' => '999']);
        $this->assertSame(422, $bad->status);

        // The articles list filters by category (a category includes its sub-categories).
        $list = self::Text($this->Get('/admin', ['category' => (string)$guide]));
        $this->assertStringContainsString('Install it', $list);
        $this->assertStringNotContainsString('Hello world', $list);
        $this->assertStringContainsString('Hello world', self::Text($this->Get('/admin', ['category' => (string)$news])));

        // Deleting a sub-category moves its articles up to its parent; deleting a top one leaves them without one.
        $this->Post("/admin/articles/categories/$start/delete");
        $this->assertSame($guide, (int)$db->Value('SELECT category_id FROM articles WHERE id = ?', [$one]));
        $this->Post("/admin/articles/categories/$guide/delete");
        $this->assertNull($db->Value('SELECT category_id FROM articles WHERE id = ?', [$one]));
        $this->assertSame(1, (int)$db->Value('SELECT COUNT(*) FROM categories'));
    }

    public function testCategoryPagesMenuAndBlock(): void
    {
        $this->Install();
        $guide = $this->Category('The Guide', ['description' => 'Read it in order.', 'sort' => 'oldest']);
        $start = $this->Category('Getting started', ['parent_id' => (string)$guide]);
        $news = $this->Category('News');
        $this->Write('Chapter one', 'First.', 'publish', ['category_id' => (string)$guide, 'published_at' => '2026-01-01T10:00']);
        $this->Write('Chapter two', 'Second.', 'publish', ['category_id' => (string)$start, 'published_at' => '2026-01-02T10:00']);
        $this->Write('Chapter three', 'Third.', 'publish', ['category_id' => (string)$guide, 'published_at' => '2026-01-03T10:00']);
        $this->Write('Breaking', 'News.', 'publish', ['category_id' => (string)$news]);
        $this->Write('Unfiled', 'Nothing.');

        // The category's page: its description, its sub-categories, its articles (and theirs) oldest first.
        $page = $this->Get('/category/the-guide');
        $this->assertSame(200, $page->status);
        $text = self::Text($page);
        $this->assertStringContainsString('Read it in order.', $text);
        $this->assertStringContainsString('/site/category/getting-started', $page->body);
        $this->assertLessThan(strpos($text, 'Chapter two'), strpos($text, 'Chapter one'));
        $this->assertLessThan(strpos($text, 'Chapter three'), strpos($text, 'Chapter two'));
        $this->assertStringNotContainsString('Breaking', $text);
        $sub = self::Text($this->Get('/category/getting-started'));
        $this->assertStringContainsString('Chapter two', $sub);
        $this->assertStringNotContainsString('Chapter one', $sub);
        $this->assertStringContainsString('The Guide', $sub);   // its parent, above the title
        $this->assertSame(404, $this->Get('/category/nope')->status);

        // An article shows its category, and its neighbours are in the same category.
        $article = $this->Get('/article/chapter-three');
        $this->assertStringContainsString('href="/site/category/the-guide"', $article->body);
        $this->assertStringContainsString('Chapter one', self::Text($article));
        $this->assertStringNotContainsString('Breaking', self::Text($article));

        // broadsheet: the kicker is the category.
        $this->Post('/admin/appearance/broadsheet/activate');
        $this->assertMatchesRegularExpression('#<p class="kicker"><a href="/site/category/news">News</a></p>#', $this->Get('/')->body);
        $this->Post('/admin/appearance/default/activate');

        // A feed page of one category.
        $this->Post('/admin/pages', ['title' => 'Newsroom', 'kind' => 'feed', 'body' => '', 'action' => 'publish', 'status' => 'draft', 'categories' => [(string)$news]]);
        $feed = self::Text($this->Get('/newsroom'));
        $this->assertStringContainsString('Breaking', $feed);
        $this->assertStringNotContainsString('Chapter one', $feed);

        // Of several (sub-categories included, a deleted or unknown id ignored), newest first.
        $this->Post('/admin/pages', ['title' => 'Mixed', 'kind' => 'feed', 'body' => '', 'action' => 'publish', 'status' => 'draft', 'categories' => [(string)$news, (string)$guide, '999']]);
        $this->assertSame([$news, $guide], json_decode($this->Database()->Value("SELECT options FROM pages WHERE slug = 'mixed'"), true)['categories']);
        $mixed = self::Text($this->Get('/mixed'));
        foreach (['Breaking', 'Chapter one', 'Chapter two', 'Chapter three'] as $title)
            $this->assertStringContainsString($title, $mixed);
        $this->assertStringNotContainsString('Unfiled', $mixed);
        $this->assertLessThan(strpos($mixed, 'Chapter two'), strpos($mixed, 'Chapter three'));
        $this->assertStringContainsString('name="categories[]" value="' . $news . '" checked', $this->Get('/admin/pages/' . $this->Database()->Value("SELECT id FROM pages WHERE slug = 'mixed'") . '/edit')->body);

        // A page saved when feeds had one "category" still lists it.
        $this->Database()->Run("UPDATE pages SET options = ? WHERE slug = 'mixed'", [json_encode(['per_page' => 0, 'category' => $news])]);
        $legacy = self::Text($this->Get('/mixed'));
        $this->assertStringContainsString('Breaking', $legacy);
        $this->assertStringNotContainsString('Chapter one', $legacy);
        $this->assertSame('category', $this->Database()->Value("SELECT 1 FROM pages WHERE slug = 'category'") ?? 'category');
        $reserved = $this->Post('/admin/pages', ['title' => 'Category', 'kind' => 'content', 'body' => 'x', 'action' => 'publish', 'status' => 'draft']);
        $this->assertSame(303, $reserved->status);
        $this->assertNull($this->Database()->Value("SELECT 1 FROM pages WHERE slug = 'category'"));

        // The menu: a category item.
        $this->Post('/admin/pages/menu', ['menu' => json_encode([['kind' => 'home', 'label' => 'Home'], ['kind' => 'category', 'category' => $guide, 'label' => '']])]);
        $home = $this->Get('/')->body;
        $this->assertMatchesRegularExpression('#<a href="/site/category/the-guide"[^>]*>The Guide</a>#', $home);
        $this->assertStringContainsString('&quot;categories&quot;:[', $this->Get('/admin/pages/menu')->body);

        // The Categories block: categories with something published, with counts.
        $this->Post('/admin/appearance/default/layout', ['layout' => json_encode(['sidebar' => [['type' => 'categories', 'title' => 'Sections', 'counts' => true, 'empty' => false]]])]);
        $home = $this->Get('/')->body;
        $this->assertStringContainsString('block-categories', $home);
        $this->assertMatchesRegularExpression('#>The Guide</a> <span class="block-count">3</span>#', $home);
        $this->assertMatchesRegularExpression('#>Getting started</a> <span class="block-count">1</span>#', $home);
    }

    /** A file with a guide (two chapters) and a news category; picking one brings only its articles. */
    private function Pack(): array
    {
        return [
            'format' => 'xepress-content', 'version' => 1,
            'categories' => [
                ['slug' => 'guide', 'name' => 'Guide', 'description' => 'All of it.', 'sort' => 'oldest', 'position' => 1],
                ['slug' => 'basics', 'name' => 'Basics', 'parent' => 'guide'],
                ['slug' => 'news', 'name' => 'News'],
            ],
            'pages' => [
                ['slug' => 'guide-home', 'title' => 'The guide', 'kind' => 'feed', 'category' => 'guide', 'html' => '<p>Start <a href="category:basics">here</a>.</p>'],
            ],
            'articles' => [
                ['slug' => 'intro', 'title' => 'Intro', 'category' => 'guide', 'markdown' => 'Hello.'],
                ['slug' => 'install', 'title' => 'Install', 'category' => 'basics', 'markdown' => 'Back to [the intro](article:intro).'],
                ['slug' => 'release', 'title' => 'Release', 'category' => 'news', 'markdown' => 'New.'],
                ['slug' => 'loose', 'title' => 'Loose', 'markdown' => 'No category.'],
            ],
            'menu' => [['home' => true], ['category' => 'guide', 'children' => [['category' => 'basics']]]],
        ];
    }

    private function Config(): Config
    {
        return new Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage, true);
    }

    private function Importer(): ContentImport
    {
        return new ContentImport($this->Database(), $this->Config(), '/site', '/site');
    }

    private function PackageOf(array $data): ContentPackage
    {
        $file = $this->storage . '/pack-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($file, json_encode($data));
        return ContentPackage::Open($file);
    }

    /** Every pack in content/ imports cleanly; the guide's own category brings the whole guide and nothing else. */
    public function testTheBundledContentPacks(): void
    {
        $this->Install();
        foreach (glob(dirname(__DIR__) . '/content/*/content.json') as $file)
        {
            $plan = $this->Importer()->Plan(ContentPackage::Open(dirname($file)));
            $this->assertSame([], $plan['errors'], basename(dirname($file)));
            $this->assertSame([], $plan['warnings'], basename(dirname($file)));
        }

        $report = $this->Importer()->Apply(ContentPackage::Open(dirname(__DIR__) . '/content/xepress-guide'),
            ['categories' => ['xepress'], 'site' => false, 'theme' => false, 'menu' => false, 'pages' => false], null);
        $this->assertTrue($report['applied'], implode(' ', $report['errors']));
        $this->assertSame([], $report['warnings']);
        $db = $this->Database();
        $this->assertSame(31, (int)$db->Value("SELECT COUNT(*) FROM articles a JOIN categories c ON c.id = a.category_id WHERE c.parent_id IS NOT NULL"));
        $this->assertSame(9, (int)$db->Value('SELECT COUNT(*) FROM categories'));
        $this->assertSame(0, (int)$db->Value('SELECT COUNT(*) FROM pages'));
        $this->assertStringContainsString('href="/site/article/installing-xepress-locally"',
            (string)$db->Value("SELECT body_html FROM articles WHERE slug = 'what-is-xepress'"));
    }

    /** The phpxe guide as a whole site: its front page, menu, chapters, and the phpxe markup shown in them as code. */
    public function testThePhpxeGuide(): void
    {
        $this->Install();
        $report = $this->Importer()->Apply(ContentPackage::Open(dirname(__DIR__) . '/content/phpxe-guide'), [], null);
        $this->assertTrue($report['applied'], implode(' ', $report['errors']));
        $this->assertSame([], $report['warnings']);
        $db = $this->Database();
        $this->assertSame(35, (int)$db->Value("SELECT COUNT(*) FROM articles a JOIN categories c ON c.id = a.category_id WHERE c.parent_id IS NOT NULL"));

        $this->Boot();
        $this->assertStringContainsString('Templates that compile to PHP', $this->Get('/')->body);
        $page = $this->Get('/article/phpxe-conditions')->body;
        $this->assertStringContainsString('<table>', $page);
        $this->assertStringContainsString('&lt;if cond&#61;&#34;{user}&#34;&gt;', $page, 'phpxe tags are shown, not run or stripped');
        $this->assertStringContainsString('href="/site/article/phpxe-loops"', $page);
        $this->assertStringContainsString('phpxe-start', $this->Get('/category/phpxe')->body);
    }

    /** A site updated to this version but not visited yet: the command line brings the database up to date first. */
    public function testImportingFromTheCommandLineBeforeTheUpgrade(): void
    {
        $this->Install();
        // The database as the previous baseline made it, with the owner's account: the patches since are still to
        // come (the archived ones, after a cut, or the pending ones before it).
        $config = require "$this->storage/config.php";
        $file = "$this->storage/{$config['database']}";
        $settings = $this->Database()->All('SELECT * FROM settings');
        unlink($file);
        $only = "$this->storage/older";
        mkdir("$only/migrations", 0777, true);
        $source = \Xepress\Database\Schema::Directory();
        $copy = function (string $from, string $to) use (&$copy) {
            is_dir($to) || mkdir($to, 0777, true);
            foreach (scandir($from) as $f)
                if ($f !== '.' && $f !== '..')
                    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        };
        $archived = array_map('intval', array_map('basename', glob("$source/archive/*", GLOB_ONLYDIR)));
        $previous = max($archived);
        copy("$source/archive/$previous/baseline.sql", "$only/baseline.sql");
        foreach ($archived as $n)
            if ($n < $previous)
                $copy("$source/archive/$n", "$only/archive/$n");
        $pdo = new \PDO("sqlite:$file");
        \Xepress\Database\Schema::Upgrade($pdo, 'sqlite', null, null, $only);
        $pdo->exec("INSERT INTO users (name, email, password_hash, created_at) VALUES ('Owner', 'owner@example.com', 'x', '2026-01-01 00:00:00')");
        foreach ($settings as $row)
            $pdo->prepare('INSERT INTO settings (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        $pdo = null;

        $lines = [];
        $commands = new Commands($this->Config());
        $args = [dirname(__DIR__) . '/content/xepress-guide', '--category=xepress', '--no-site', '--no-theme', '--no-menu', '--no-pages'];
        $this->assertSame(1, $commands->Run('content import', [...$args, '--dry-run'], function (string $l) use (&$lines) { $lines[] = $l; }));
        $this->assertStringContainsString('needs an upgrade first', implode("\n", $lines));

        $lines = [];
        $this->assertSame(0, $commands->Run('content import', $args, function (string $l) use (&$lines) { $lines[] = $l; }), implode("\n", $lines));
        $this->assertStringContainsString('Upgrading the database first', implode("\n", $lines));
        $this->assertSame(31, (int)$this->Database()->Value('SELECT COUNT(*) FROM articles WHERE category_id IS NOT NULL'));

        // Links point to where the site lives (here /site, recorded at install), not to the web root.
        $this->assertStringContainsString('Links point to /site/', implode("\n", $lines));
        $bodies = implode('', array_column($this->Database()->All('SELECT body_html FROM articles'), 'body_html'));
        $this->assertStringContainsString('href="/site/article/', $bodies);
        $this->assertStringNotContainsString('href="/article/', $bodies);
    }

    public function testTheSiteRemembersWhereItLives(): void
    {
        $this->Install();
        $this->assertSame('/site', $this->Database()->Value("SELECT value FROM settings WHERE name = 'site_base'"));
        $this->Database()->Run("UPDATE settings SET value = '/old' WHERE name = 'site_base'");
        $this->Get('/');
        $this->assertSame('/site', $this->Database()->Value("SELECT value FROM settings WHERE name = 'site_base'"));

        // Without a record, an import says links assume the web root.
        $this->Database()->Run("DELETE FROM settings WHERE name IN ('site_base', 'site_asset_base')");
        $lines = [];
        (new Commands($this->Config()))->Run('content import', [dirname(__DIR__) . '/content/xepress-guide', '--dry-run'], function (string $l) use (&$lines) { $lines[] = $l; });
        $this->assertStringContainsString("hasn't recorded its address", implode("\n", $lines));
    }

    public function testImportingAndExportingCategories(): void
    {
        $this->Install();
        $import = $this->Importer();
        $package = $this->PackageOf($this->Pack());

        $plan = $import->Plan($package);
        $this->assertSame([], $plan['errors']);
        $this->assertSame(['guide', 'basics', 'news', ''], array_column($plan['categories'], 'slug'));
        $this->assertSame([1, 1, 1, 1], array_column($plan['categories'], 'articles'));

        // Only the guide: its articles (its sub-category's too) and the categories they need.
        $report = $import->Apply($package, ['categories' => ['guide'], 'site' => false], null);
        $this->assertTrue($report['applied'], implode(' ', $report['errors']));
        $db = $this->Database();
        $this->assertSame(['basics', 'guide'], array_column($db->All('SELECT slug FROM categories ORDER BY slug'), 'slug'));
        $this->assertSame(['install', 'intro'], array_column($db->All('SELECT slug FROM articles ORDER BY slug'), 'slug'));
        $this->assertSame('basics', $db->Value('SELECT c.slug FROM articles a JOIN categories c ON c.id = a.category_id WHERE a.slug = ?', ['install']));
        $guide = $db->One("SELECT * FROM categories WHERE slug = 'guide'");
        $this->assertSame(['oldest', 1, 'All of it.'], [$guide['sort'], (int)$guide['position'], $guide['description']]);
        $page = $db->One("SELECT * FROM pages WHERE slug = 'guide-home'");
        $this->assertSame([(int)$guide['id']], json_decode($page['options'], true)['categories']);
        $this->assertStringContainsString('href="/site/category/basics"', $page['body_html']);
        $menu = json_decode($db->Value("SELECT value FROM settings WHERE name = 'menu'"), true);
        $this->assertSame('category', $menu[1]['kind']);
        $this->assertSame('category', $menu[1]['children'][0]['kind']);
        $this->assertStringContainsString('Install', self::Text($this->Get('/guide-home')));

        // Then the rest: news and the articles without one. What's there stays.
        $report = $this->Importer()->Apply($package, ['categories' => ['news', ''], 'menu' => false], null);
        $this->assertTrue($report['applied']);
        $this->assertSame(4, (int)$db->Value('SELECT COUNT(*) FROM articles'));
        $this->assertNull($db->Value("SELECT category_id FROM articles WHERE slug = 'loose'"));

        // Export: the same categories and references come back.
        $data = (new ContentExport($this->Database(), $this->Config()))->Build()['data'];
        // (in order: News has position 0, Guide 1)
        $this->assertSame(['news', 'guide', 'basics'], array_column($data['categories'], 'slug'));
        $this->assertSame('guide', $data['categories'][2]['parent']);
        $this->assertSame('oldest', $data['categories'][1]['sort']);
        $articles = array_column($data['articles'], null, 'slug');
        $this->assertSame('basics', $articles['install']['category']);
        $this->assertArrayNotHasKey('category', $articles['loose']);
        $pages = array_column($data['pages'], null, 'slug');
        $this->assertSame('guide', $pages['guide-home']['category']);
        $this->assertStringContainsString('href="category:basics"', $pages['guide-home']['html']);
        $this->assertSame(['category' => 'guide', 'children' => [['category' => 'basics']]], $data['menu'][1]);

        // Problems: a parent that's a sub-category, an unknown category is a warning.
        $bad = $this->Pack();
        $bad['categories'][] = ['name' => 'Too deep', 'parent' => 'basics'];
        $bad['articles'][] = ['title' => 'Lost', 'category' => 'nowhere', 'markdown' => 'x'];
        $plan = $this->Importer()->Plan($this->PackageOf($bad));
        $this->assertStringContainsString('one level deep', implode(' ', $plan['errors']));
        $this->assertStringContainsString('no category “nowhere”', implode(' ', $plan['warnings']));
    }

    public function testChoosingCategoriesInTheAdmin(): void
    {
        $this->Install();
        $check = $this->PostFile('/admin/tools/content/check', 'pack.json', json_encode($this->Pack()));
        $text = self::Text($check);
        $this->assertStringContainsString('Articles from these categories', $text);
        $this->assertStringContainsString('name="categories[]" value="basics"', $check->body);

        $this->Post('/admin/tools/content/import', ['mode' => 'skip', 'menu' => '1', 'choose_pages' => '1', 'choose_categories' => '1',
            'category_count' => '4', 'categories' => ['news']]);
        $db = $this->Database();
        $this->assertSame(['release'], array_column($db->All('SELECT slug FROM articles'), 'slug'));
        $this->assertSame(0, (int)$db->Value('SELECT COUNT(*) FROM pages'));   // "Pages" wasn't ticked
    }

    public function testFeedPagesOfSeveralCategoriesTravel(): void
    {
        $this->Install();
        $data = $this->Pack();
        $data['pages'][] = ['slug' => 'everything', 'title' => 'Everything', 'kind' => 'feed', 'categories' => ['guide', 'news']];
        $data['pages'][] = ['slug' => 'about', 'title' => 'About', 'categories' => ['news'], 'markdown' => 'Hi.'];
        $report = $this->Importer()->Apply($this->PackageOf($data), [], null);
        $this->assertTrue($report['applied'], implode(' ', $report['errors']));
        $this->assertStringContainsString('only a feed page', implode(' ', $report['warnings']));
        $db = $this->Database();
        $ids = array_map(fn($slug) => (int)$db->Value('SELECT id FROM categories WHERE slug = ?', [$slug]), ['guide', 'news']);
        $this->assertSame($ids, json_decode($db->Value("SELECT options FROM pages WHERE slug = 'everything'"), true)['categories']);
        $this->assertSame([], json_decode($db->Value("SELECT options FROM pages WHERE slug = 'about'"), true));

        $pages = array_column((new ContentExport($db, $this->Config()))->Build()['data']['pages'], null, 'slug');
        $this->assertSame(['guide', 'news'], $pages['everything']['categories']);
        $this->assertArrayNotHasKey('category', $pages['everything']);
        $this->assertSame('guide', $pages['guide-home']['category']);

        $bad = $this->Pack();
        $bad['pages'][0]['categories'] = 'guide';
        $this->assertStringContainsString('"categories" is a list', implode(' ', $this->Importer()->Plan($this->PackageOf($bad))['errors']));
    }

    public function testTheContentsTreeAndTheReferenceTheme(): void
    {
        $this->Install();
        $guide = $this->Category('The Guide', ['sort' => 'oldest']);
        $start = $this->Category('Getting started', ['parent_id' => (string)$guide]);
        $news = $this->Category('News');
        $this->Write('Chapter one', '<h2>First part</h2><p>x</p><h2>Second part</h2><blockquote><p>Note: careful.</p></blockquote>', 'publish', ['category_id' => (string)$guide, 'published_at' => '2026-01-01T10:00']);
        $this->Write('Chapter two', 'Second.', 'publish', ['category_id' => (string)$start, 'published_at' => '2026-01-02T10:00']);
        $this->Write('Breaking', 'News.', 'publish', ['category_id' => (string)$news]);

        $this->assertSame(303, $this->Post('/admin/appearance/reference/activate')->status);
        $article = $this->Get('/article/chapter-one');
        $this->assertSame(200, $article->status);
        // Its default layout: every category as a branch, this article's branch open and the article marked.
        $this->assertMatchesRegularExpression('#<details class="contents-branch" open><summary><a href="/site/category/the-guide"#', $article->body);
        $this->assertMatchesRegularExpression('#<details class="contents-branch"><summary><a href="/site/category/news"#', $article->body);
        $this->assertMatchesRegularExpression('#<a href="/site/article/chapter-one" class="active">Chapter one</a>#', $article->body);
        $this->assertStringContainsString('/site/article/chapter-two', $article->body);
        $this->assertStringContainsString('data-outline', $article->body);
        $this->assertStringContainsString('reference.js', $article->body);
        $this->assertStringContainsString('<a href="/site/category/the-guide">The Guide</a></li>', $article->body);   // the breadcrumb

        // One category ticked: its articles first, its sub-categories as the branches; the others are gone.
        $layout = ['contents' => [['type' => 'contents', 'title' => 'Guide', 'categories' => ['the-guide', 'no-such-thing'], 'open' => true]]];
        $this->Post('/admin/appearance/reference/layout', ['layout' => json_encode($layout)]);
        $saved = json_decode($this->Database()->Value("SELECT value FROM settings WHERE name = 'theme.reference.layout'"), true);
        $this->assertSame(['the-guide', 'no-such-thing'], $saved['contents'][0]['categories']);
        $body = $this->Get('/article/chapter-two')->body;
        $this->assertStringNotContainsString('/site/category/news"', $body);
        $this->assertMatchesRegularExpression('#<ul class="contents-articles">\s*<li><a href="/site/article/chapter-one"#', $body);
        $this->assertMatchesRegularExpression('#<details class="contents-branch" open><summary><a href="/site/category/getting-started"#', $body);

        // The layout editor offers the site's categories to tick.
        $this->assertStringContainsString('&quot;slug&quot;:&quot;getting-started&quot;', $this->Get('/admin/appearance/reference/layout')->body);
        // Every page of the site draws.
        foreach (['/', '/category/the-guide', '/category/news', '/nope'] as $path)
            $this->assertContains($this->Get($path)->status, [200, 404], $path);
    }

    public function testTheCategoriesFieldType(): void
    {
        $field = \Xepress\Theme\Fields::Define(['key' => 'cats', 'type' => 'categories', 'default' => 'guide, News'], 'test');
        $this->assertSame(['guide', 'news'], $field['default']);
        $this->assertSame(['a', 'b-c'], \Xepress\Theme\Fields::Clean($field, ['a', 'b-c', 'a', '../x', 5]));
        $this->assertSame([], \Xepress\Theme\Fields::Clean($field, ''));
        $this->assertSame(['guide', 'news'], \Xepress\Theme\Fields::Clean($field, 42));
    }
}
