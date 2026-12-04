<?php

namespace Xepress\Tests;

use Xepress\Content\ContentPackage;
use Xepress\Content\Markdown;

/**
 * Content as data (docs/CONTENT.md): importing a content file (admin, installer), exporting one, and the Markdown it
 * may be written in.
 */
final class ContentTest extends TestCase
{
    /** A small site: a page that's the front page and in the menu, a feed page, two articles linking to each other and to media. */
    private function Package(array $change = []): array
    {
        $content = array_replace_recursive([
            'format' => 'xepress-content', 'version' => 1, 'title' => 'Docs',
            'site' => ['tagline' => 'All about it', 'per_page' => 4, 'front_page' => 'welcome'],
            'media' => [
                ['key' => 'logo', 'file' => 'media/logo.png', 'alt' => 'The logo', 'folder' => 'Docs/Pictures'],
                ['key' => 'notes', 'data' => base64_encode("Some notes\n"), 'name' => 'notes.txt'],
            ],
            'pages' => [
                ['slug' => 'welcome', 'title' => 'Welcome', 'markdown' => "# Hello\n\nRead [the guide](article:the-guide).", 'menu' => 'Start'],
                ['slug' => 'blog', 'title' => 'Blog', 'kind' => 'feed', 'per_page' => 3, 'html' => '<p>Latest</p>'],
            ],
            'articles' => [
                ['slug' => 'the-guide', 'title' => 'The guide', 'file' => 'articles/guide.md', 'published_at' => '2026-11-01', 'cover' => 'logo'],
                ['slug' => 'draft-one', 'title' => 'A draft', 'status' => 'draft', 'markdown' => 'Back to [the start](page:welcome).'],
            ],
        ], $change);
        return $content;
    }

    private function ZipOf(array $content, array $extra = []): string
    {
        return $this->Zip(['content.json' => json_encode($content), 'media/logo.png' => self::Png(), 'articles/guide.md'
            => "## Installing\n\n![Logo](media:logo)\n\nSee the [notes](media:notes) and **{{bold}}**.\n\n{{component world-clock/clock place=right width=33 zone=\"Asia/Tokyo\"}}\n"] + $extra);
    }

    public function testMarkdown(): void
    {
        $html = Markdown::ToHtml("# Title *here*\n\nOne **two** `<three>` [four](https://x.test \"T\")  \nfive\n\n- a\n- b\n  1. c\n\n> quote\n\n```js\nlet x = 1 < 2;\n```\n\n| A | B |\n|---|--:|\n| 1 | 2 |\n\n---\n\n<div class=\"note\">raw *html*</div>\n\nsnake_case and 2 * 3 and \\*literal\\*");
        $this->assertStringContainsString('<h1>Title <em>here</em></h1>', $html);
        $this->assertStringContainsString('One <strong>two</strong> <code>&lt;three&gt;</code> <a href="https://x.test" title="T">four</a><br>', $html);
        $this->assertStringContainsString('<ul><li>a</li><li>b' . "\n" . '<ol><li>c</li></ol></li></ul>', $html);
        $this->assertStringContainsString('<blockquote><p>quote</p></blockquote>', $html);
        $this->assertStringContainsString('<pre><code class="language-js">let x = 1 &lt; 2;</code></pre>', $html);
        $this->assertStringContainsString('<th style="text-align: right">B</th>', $html);
        $this->assertStringContainsString('<hr>', $html);
        $this->assertStringContainsString('<div class="note">raw *html*</div>', $html);
        $this->assertStringContainsString('<p>snake_case and 2 * 3 and *literal*</p>', $html);

        $this->assertSame('<figure class="xp-embed xp-place-left xp-width-50" data-embed="world-clock/clock" data-config="{&quot;zone&quot;:&quot;Europe/Oslo&quot;,&quot;seconds&quot;:true,&quot;size&quot;:2}"></figure>',
            Markdown::ToHtml('{{component world-clock/clock place=left width=50 zone="Europe/Oslo" seconds=true size=2}}'));
        // A placement that doesn't exist falls back to the default.
        $this->assertStringContainsString('xp-place-block xp-width-auto', Markdown::ToHtml('{{component a/b place=nowhere}}'));
    }

    public function testImportingInTheAdmin(): void
    {
        $this->Install();

        // Step 1: check. Nothing changes yet.
        $check = $this->PostFile('/admin/tools/content/check', 'docs.zip', $this->ZipOf($this->Package()));
        $this->assertSame(200, $check->status, self::Text($check));
        $text = self::Text($check);
        $this->assertStringContainsString('What importing “docs.zip” would do', $text);
        $this->assertStringContainsString('The guide', $text);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM articles'));

        // Step 2: import.
        $done = $this->Post('/admin/tools/content/import', ['mode' => 'skip', 'site' => '1', 'theme' => '1', 'menu' => '1']);
        $this->assertSame('/site/admin/tools/content', $done->headers['Location']);
        $this->assertSame('success', $this->session->TakeFlash()['type'] ?? null);
        $db = $this->Database();

        $guide = $db->One("SELECT * FROM articles WHERE slug = 'the-guide'");
        $this->assertSame('published', $guide['status']);
        $this->assertSame('2026-11-01 00:00:00', $guide['published_at']);
        $this->assertSame((int)$db->Value("SELECT id FROM users"), (int)$guide['author_id']);
        $logo = $db->One("SELECT * FROM media WHERE original_name = 'logo.png'");
        $this->assertSame((int)$logo['id'], (int)$guide['cover_id']);
        $this->assertSame('The logo', $logo['alt']);
        $this->assertSame('Pictures', $db->Value('SELECT name FROM media_folders WHERE id = ?', [$logo['folder_id']]));
        $this->assertStringContainsString('<img src="/site/uploads/' . $logo['path'] . '" alt="Logo"', $guide['body_html']);
        $this->assertMatchesRegularExpression('#<a href="/site/uploads/\d{4}/\d{2}/notes-[0-9a-f]+\.txt"#', $guide['body_html']);
        $this->assertStringContainsString('<figure class="xp-embed xp-place-right xp-width-33" data-embed="world-clock/clock"', $guide['body_html']);
        $this->assertFileExists("$this->storage/uploads/{$logo['path']}");

        $welcome = $db->One("SELECT * FROM pages WHERE slug = 'welcome'");
        $this->assertStringContainsString('<a href="/site/article/the-guide"', $welcome['body_html']);
        $draft = $db->One("SELECT * FROM articles WHERE slug = 'draft-one'");
        $this->assertSame('draft', $draft['status']);
        $this->assertStringContainsString('<a href="/site/"', $draft['body_html']);   // the front page links home
        $this->assertSame('feed', $db->Value("SELECT kind FROM pages WHERE slug = 'blog'"));

        $settings = $db->All('SELECT name, value FROM settings');
        $settings = array_column($settings, 'value', 'name');
        $this->assertSame('All about it', $settings['tagline']);
        $this->assertSame('Test Site', $settings['title']);   // not in the file: unchanged
        $this->assertSame('4', $settings['per_page']);
        $this->assertSame((string)$welcome['id'], $settings['front_page']);
        $menu = json_decode($settings['menu'], true);
        $this->assertSame('Start', end($menu)['label']);

        // The site shows it, and the log says who imported what.
        $this->assertStringContainsString('Hello', $this->Get('/')->body);
        $this->assertStringContainsString('Imported content', self::Text($this->Get('/admin/tools')));

        // Importing again changes nothing: pages and articles are there, files reused.
        $this->PostFile('/admin/tools/content/check', 'docs.zip', $this->ZipOf($this->Package()));
        $this->Post('/admin/tools/content/import', ['mode' => 'skip']);
        $this->assertSame(2, (int)$db->Value('SELECT COUNT(*) FROM articles'));
        $this->assertSame(2, (int)$db->Value('SELECT COUNT(*) FROM media'));
        $this->assertSame(2, (int)$db->Value('SELECT COUNT(*) FROM media_folders'));

        // With "update", the file's version replaces the site's.
        $this->PostFile('/admin/tools/content/check', 'docs.zip', $this->ZipOf($this->Package(['articles' => [1 => ['markdown' => 'Changed.']]])));
        $this->Post('/admin/tools/content/import', ['mode' => 'update']);
        $this->assertSame('<p>Changed.</p>', $db->Value("SELECT body_html FROM articles WHERE slug = 'draft-one'"));
        $this->assertSame(2, (int)$db->Value('SELECT COUNT(*) FROM articles'));
    }

    public function testProblemsStopTheImport(): void
    {
        $this->Install();
        $bad = $this->Package(['articles' => [0 => ['cover' => 'missing']], 'pages' => [1 => ['title' => '']], 'surprise' => true]);
        $check = $this->PostFile('/admin/tools/content/check', 'bad.zip', $this->ZipOf($bad));
        $text = self::Text($check);
        $this->assertStringContainsString('nothing can be imported', $text);
        $this->assertStringContainsString('no media with the key “missing” for the cover', $text);
        $this->assertStringContainsString('pages[1]: needs a "title"', $text);
        $this->assertStringContainsString('“surprise” isn\'t something xepress imports', $text);
        $this->assertStringNotContainsString('>Import</button>', $check->body);

        // Forcing it anyway imports nothing.
        $this->Post('/admin/tools/content/import', ['mode' => 'skip']);
        $this->assertSame('danger', $this->session->TakeFlash()['type'] ?? null);
        $this->assertSame(0, (int)$this->Database()->Value('SELECT COUNT(*) FROM articles'));
        $this->assertSame([], glob("$this->storage/uploads/*/*/*") ?: []);

        // Not a content file at all; a path that leaves the package; a type the library refuses.
        foreach ([
            ['x.json', '{"hello": 1}', 'isn\'t an xepress content file'],
            ['x.json', 'not json', 'isn\'t valid JSON'],
            ['x.json', '{"format": "xepress-content", "version": 9}', 'Update xepress first'],
            ['x.zip', $this->ZipOf($this->Package(['media' => [0 => ['file' => '../../config.php']]])), 'isn\'t a file path inside the package'],
            ['x.json', json_encode(['format' => 'xepress-content', 'version' => 1, 'media' => [['key' => 'php', 'data' => base64_encode("<?php echo 1;\n"), 'name' => 'x.php']]]), 'can\'t be in the media library'],
            ['x.json', json_encode(['format' => 'xepress-content', 'version' => 1, 'pages' => [['title' => 'Photo', 'markdown' => '![x](media:nope)']]]), 'no media with the key “nope”'],
        ] as [$name, $contents, $expected])
        {
            $response = $this->PostFile('/admin/tools/content/check', $name, $contents);
            $message = $response->status === 303 ? ($this->session->TakeFlash()['text'] ?? '') : self::Text($response);
            $this->assertStringContainsString($expected, $message);
        }
    }

    public function testNeedsSigningInAndTheToken(): void
    {
        $this->Install();
        $this->assertSame(419, $this->PostFile('/admin/tools/content/check', 'a.json', '{}', ['_token' => 'wrong'])->status);
        $this->Post('/admin/logout');
        $this->assertStringStartsWith('/site/signin', (string)($this->Get('/admin/tools/content')->headers['Location']));
        $this->assertStringStartsWith('/site/signin', (string)($this->Get('/admin/tools/content/export')->headers['Location']));
    }

    public function testExportAndInstallFromIt(): void
    {
        $this->Install();
        $this->PostFile('/admin/tools/content/check', 'docs.zip', $this->ZipOf($this->Package()));
        $this->Post('/admin/tools/content/import', ['mode' => 'skip', 'site' => '1', 'theme' => '1', 'menu' => '1']);
        $this->Post('/admin/appearance/default/customize', ['settings' => ['accent' => '#aa3300', 'banner' => (string)$this->Database()->Value("SELECT id FROM media WHERE original_name = 'logo.png'")] + json_decode((string)$this->Database()->Value("SELECT value FROM settings WHERE name = 'theme.default.settings'") ?: '[]', true)]);

        // Comments: on for the site, closed on one article (the comments themselves never travel).
        $this->Database()->Run("UPDATE articles SET comments_closed = 1 WHERE slug = 'the-guide'");
        (new \Xepress\Repository\SettingsRepository($this->Database()))->Save(['comments' => 'on', 'comments_moderation' => 'all']);

        $zip = $this->Get('/admin/tools/content/export');
        $this->assertSame('application/zip', $zip->headers['Content-Type']);
        $json = $this->Get('/admin/tools/content/export', ['as' => 'json']);
        $data = json_decode($json->body, true);
        $this->assertSame('xepress-content', $data['format']);
        $this->assertSame(['Docs/Pictures'], array_values(array_filter($data['folders'], fn($f) => str_contains($f, '/'))));
        $guide = array_values(array_filter($data['articles'], fn($a) => $a['slug'] === 'the-guide'))[0];
        $this->assertStringContainsString('src="media:logo"', $guide['html']);   // links to its own files and pages are references again
        $this->assertSame('logo', $guide['cover']);
        $this->assertSame('closed', $guide['comments']);
        $this->assertSame(['on', 'all'], [$data['site']['comments'], $data['site']['comments_moderation']]);
        $welcome = array_values(array_filter($data['pages'], fn($p) => $p['slug'] === 'welcome'))[0];
        $this->assertStringContainsString('href="article:the-guide"', $welcome['html']);
        $this->assertSame('welcome', $data['site']['front_page']);
        $this->assertSame('#aa3300', $data['theme']['settings']['accent']);
        $this->assertSame('media:logo', $data['theme']['settings']['banner']);   // images in theme settings by key, not id
        $this->assertStringNotContainsString('password', $json->body);

        // A new site, installed from that .zip.
        $this->tearDown();
        $this->setUp();
        $response = $this->PostFile('/install', 'content.zip', $zip->body, [
            'title' => 'Copy', 'tagline' => '', 'name' => 'New owner', 'email' => 'new@example.com',
            'password' => 'another-long-one', 'password_confirm' => 'another-long-one', 'content' => 'file',
        ]);
        $this->assertSame(303, $response->status, self::Text($response));
        $this->assertSame('/site/admin', $response->headers['Location']);
        $this->Boot();
        $db = $this->Database();
        $this->assertSame(2, (int)$db->Value('SELECT COUNT(*) FROM articles'));
        $this->assertSame(2, (int)$db->Value('SELECT COUNT(*) FROM pages'));
        $this->assertSame(2, (int)$db->Value('SELECT COUNT(*) FROM media'));
        $this->assertSame('Copy', $db->Value("SELECT value FROM settings WHERE name = 'title'"));          // what was typed wins
        $this->assertSame('All about it', $db->Value("SELECT value FROM settings WHERE name = 'tagline'")); // nothing typed: the file's
        $themeSettings = json_decode($db->Value("SELECT value FROM settings WHERE name = 'theme.default.settings'"), true);
        $this->assertSame('#aa3300', $themeSettings['accent']);
        $this->assertSame((int)$db->Value("SELECT id FROM media WHERE original_name = 'logo.png'"), $themeSettings['banner']);
        $this->assertSame((int)$db->Value("SELECT id FROM users"), (int)$db->Value("SELECT author_id FROM articles WHERE slug = 'the-guide'"));
        $this->assertSame(1, (int)$db->Value("SELECT comments_closed FROM articles WHERE slug = 'the-guide'"));
        $this->assertSame(0, (int)$db->Value("SELECT comments_closed FROM articles WHERE slug <> 'the-guide'"));
        $this->assertSame('all', $db->Value("SELECT value FROM settings WHERE name = 'comments_moderation'"));
        $this->assertStringContainsString('Hello', $this->Get('/')->body);
    }

    public function testInstallingWithABrokenFileInstallsNothing(): void
    {
        $response = $this->PostFile('/install', 'bad.json', json_encode(['format' => 'xepress-content', 'version' => 1, 'articles' => [['title' => 'X', 'cover' => 'none']]]), [
            'title' => 'T', 'name' => 'N', 'email' => 'a@b.co', 'password' => 'long-enough-1', 'password_confirm' => 'long-enough-1', 'content' => 'file',
        ]);
        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('no media with the key “none”', self::Text($response));
        $this->assertFileDoesNotExist("$this->storage/config.php");
        $this->assertSame([], glob("$this->storage/*.sqlite") ?: []);

        $missing = $this->Post('/install', ['title' => 'T', 'name' => 'N', 'email' => 'a@b.co', 'password' => 'long-enough-1', 'password_confirm' => 'long-enough-1', 'content' => 'file']);
        $this->assertStringContainsString('Choose the content file', self::Text($missing));
    }

    public function testBundledPacks(): void
    {
        $root = "$this->storage/root";
        mkdir("$root/content/demo", 0777, true);
        mkdir("$root/content/not-a-pack", 0777, true);
        file_put_contents("$root/content/demo/content.json", json_encode(['format' => 'xepress-content', 'version' => 1, 'title' => 'Demo', 'summary' => 'A demo site',
            'articles' => [['title' => 'Hi', 'file' => 'hi.md']]]));
        file_put_contents("$root/content/demo/hi.md", '*hi*');
        file_put_contents("$root/content/not-a-pack/content.json", '{"x": 1}');
        $packs = ContentPackage::Bundled($root);
        $this->assertSame(['demo'], array_keys($packs));
        $this->assertSame('A demo site', $packs['demo']['summary']);

        $package = ContentPackage::Open($packs['demo']['path']);
        $this->assertSame('*hi*', $package->Read('hi.md'));
        try
        {
            $package->Read('../not-a-pack/content.json');
            $this->fail('Read outside the pack');
        }
        catch (\Xepress\Content\ContentException $e)
        {
            $this->assertStringContainsString('isn\'t a file path inside the package', $e->getMessage());
        }
    }
}
