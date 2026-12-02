<?php

namespace Xepress\Tests;

use Xepress\Theme\Blocks;
use Xepress\Theme\Fields;
use Xepress\Theme\Theme;
use Xepress\Theme\ThemeException;

/**
 * Themes from the owner's side: Appearance (activate, customize, layout, edit, copy), Plugins (submit a .zip,
 * download), theme assets, and the rules that keep what's stored and served safe.
 */
final class ThemeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
    }

    /** A minimal valid theme as files. */
    private static function ThemeFiles(string $name = 'Tiny', string $extraHome = ''): array
    {
        return [
            'theme.json' => json_encode(['name' => $name, 'version' => '2.0.0', 'regions' => ['side' => 'Side'],
                'settings' => [['key' => 'tint', 'type' => 'color', 'default' => '#112233']]]),
            'components/home.html' => "<p class=\"tiny-home\">$extraHome{site[title]}</p><region blocks=\"{layout[side]}\" />{theme[style]}",
            'components/article.html' => '<h1>{article[title]}</h1>',
            'components/not-found.html' => '<p>Gone</p>',
            'assets/tiny.css' => 'body { color: var(--theme-tint); }',
        ];
    }

    // region Field and layout rules

    public function testFieldsKeepOnlySafeValues(): void
    {
        $color = Fields::Define(['key' => 'c', 'type' => 'color', 'default' => '#ABCDEF'], 'test');
        $this->assertSame('#abcdef', $color['default']);
        $this->assertSame('#abcdef', Fields::Clean($color, 'red; background: url(x)'));

        $url = Fields::Define(['key' => 'u', 'type' => 'url'], 'test');
        foreach (['javascript:alert(1)', '//evil.example', 'data:text/html,x', ' java script:x', 'https://ok" onmouseover="x'] as $bad)
            $this->assertSame('', Fields::Clean($url, $bad), $bad);
        foreach (['https://example.com/a', '/about', '#top', 'mailto:me@example.com'] as $good)
            $this->assertSame($good, Fields::Clean($url, $good));

        $number = Fields::Define(['key' => 'n', 'type' => 'number', 'min' => 10, 'max' => 20, 'default' => 15], 'test');
        $this->assertSame(20, Fields::Clean($number, '999'));
        $this->assertSame(15, Fields::Clean($number, 'lots'));

        $select = Fields::Define(['key' => 's', 'type' => 'select', 'options' => ['a' => 'A', 'b' => 'B']], 'test');
        $this->assertSame('a', $select['default']);
        $this->assertSame('a', Fields::Clean($select, 'z'));

        $links = Fields::Define(['key' => 'l', 'type' => 'links'], 'test');
        $this->assertSame("Home | /\nBlog | https://example.com", Fields::Clean($links, "Home | /\nBad | javascript:alert(1)\nBlog | https://example.com"));

        $html = Fields::Define(['key' => 'h', 'type' => 'html'], 'test');
        $this->assertStringNotContainsString('onclick', Fields::Clean($html, '<p onclick="x()">Hi</p><script>bad()</script>'));
    }

    public function testThemeManifestsAreChecked(): void
    {
        foreach ([
            ['regions' => []],
            ['name' => 'X', 'settings' => [['key' => 'Bad Key']]],
            ['name' => 'X', 'settings' => [['key' => 'style', 'type' => 'text']]],
            ['name' => 'X', 'settings' => [['key' => 'a', 'type' => 'script']]],
            ['name' => 'X', 'settings' => [['key' => 'a'], ['key' => 'a']]],
            ['name' => 'X', 'regions' => ['Not Valid' => 'x']],
        ] as $manifest)
        {
            try
            {
                Theme::FromManifest($manifest, 'x', '/tmp', false);
                $this->fail('Accepted ' . json_encode($manifest));
            }
            catch (ThemeException)
            {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLayoutsAreCleaned(): void
    {
        $layout = Blocks::CleanLayout([
            'side' => [
                ['type' => 'text', 'id' => 'aaaa1111', 'title' => 'Hi', 'body' => '<p>Ok</p><img src=x onerror=alert(1)>'],
                ['type' => 'evil', 'title' => 'dropped'],
                ['type' => 'links', 'id' => 'aaaa1111', 'links' => 'A | javascript:x', 'show' => 'nowhere'],
            ],
            'nope' => [['type' => 'text']],
        ], ['side' => ['label' => 'Side'], 'foot' => ['label' => 'Foot']]);

        $this->assertSame(['side', 'foot'], array_keys($layout));
        $this->assertCount(2, $layout['side']);
        $this->assertStringNotContainsString('onerror', $layout['side'][0]['body']);
        $this->assertNotSame($layout['side'][0]['id'], $layout['side'][1]['id'], 'ids stay unique');
        $this->assertSame('', $layout['side'][1]['links']);
        $this->assertSame('everywhere', $layout['side'][1]['show']);
    }

    // endregion

    // region Appearance

    public function testAppearanceNeedsSigningIn(): void
    {
        $this->Post('/admin/logout');
        foreach (['/admin/appearance', '/admin/appearance/default/customize', '/admin/appearance/default/layout', '/admin/appearance/default/editor', '/admin/plugins', '/admin/tools'] as $route)
            $this->assertStringStartsWith('/site/signin', (string)($this->Get($route)->headers['Location'] ?? null), $route);
        $this->assertStringStartsWith('/site/signin', (string)($this->Post('/admin/appearance/broadsheet/activate')->headers['Location'] ?? null));
    }

    public function testCustomizeChangesTheSite(): void
    {
        $this->assertStringContainsString('xepress Default', $this->Get('/admin/appearance')->body);
        $this->assertSame(200, $this->Get('/admin/appearance/default/customize')->status);

        $this->Post('/admin/appearance/default/customize', ['settings' => [
            'accent' => '#2563eb', 'show_hero' => '0', 'cards' => 'grid', 'width' => '5000', 'heading_font' => 'slab',
        ], 'css' => '.brand { letter-spacing: 1px } </style><script>x</script>']);
        $home = $this->Get('/')->body;
        $this->assertStringContainsString('--theme-accent: #2563eb;', $home);
        $this->assertStringContainsString('--theme-width: 1200px;', $home, 'numbers are clamped');
        $this->assertStringContainsString('Rockwell', $home, 'fonts become their stack');
        $this->assertStringContainsString('list-grid', $home);
        $this->assertStringNotContainsString('class="hero', $home, 'the hero is switched off');
        $this->assertStringNotContainsString('</style><script>', $home, 'additional CSS can\'t close the style element');

        $this->Post('/admin/appearance/default/customize/reset');
        $this->assertStringContainsString('--theme-accent: #c2410c;', $this->Get('/')->body);
    }

    public function testLayoutBlocksShowWhereTheyShould(): void
    {
        $this->Write('First story', '<p>One.</p>');
        $layout = [
            'sidebar' => [
                ['type' => 'recent', 'title' => 'Latest posts', 'count' => 3, 'dates' => true],
                ['type' => 'text', 'title' => 'Front only', 'body' => '<p>Welcome!</p>', 'show' => 'home'],
            ],
            'menu' => [['type' => 'links', 'links' => "Home | /\nAbout | /article/first-story", 'style' => 'inline']],
        ];
        $saved = $this->Post('/admin/appearance/default/layout', ['layout' => json_encode($layout)]);
        $this->assertSame(303, $saved->status);

        $home = $this->Get('/')->body;
        $this->assertStringContainsString('class="sidebar"', $home);
        $this->assertStringContainsString('Latest posts', $home);
        $this->assertStringContainsString('Welcome!', $home);
        $this->assertStringContainsString('href="/site/article/first-story"', $home, 'site links get the base path');

        $article = $this->Get('/article/first-story')->body;
        $this->assertStringContainsString('Latest posts', $article);
        $this->assertStringNotContainsString('Welcome!', $article, 'a front-page-only block stays off articles');

        $this->Post('/admin/appearance/default/layout/reset');
        $this->assertStringNotContainsString('class="sidebar"', $this->Get('/')->body);
    }

    public function testActivatingAndPreviewingThemes(): void
    {
        $this->assertStringNotContainsString('masthead', $this->GetSignedOut('/', ['preview' => 'broadsheet']), 'visitors can\'t preview');
        $this->assertStringContainsString('masthead', $this->Get('/', ['preview' => 'broadsheet'])->body, 'the owner can');

        $this->Post('/admin/appearance/broadsheet/activate');
        $this->assertStringContainsString('masthead', $this->GetSignedOut('/'));
        $this->assertStringContainsString('Broadsheet', $this->Get('/admin/appearance')->body);
    }

    private function GetSignedOut(string $route, array $query = []): string
    {
        $session = clone $this->session;
        $this->Post('/admin/logout');
        $body = $this->Get($route, $query)->body;
        $this->session = $session;
        $this->Boot();
        return $body;
    }

    public function testBuiltInThemesAreReadOnlyButCanBeCopied(): void
    {
        $refused = $this->Post('/admin/appearance/default/editor', ['path' => 'components/home.html', 'contents' => 'x']);
        $this->assertSame(303, $refused->status);
        $this->assertStringContainsString('ships with xepress', $this->session->TakeFlash()['text'] ?? '');

        $copy = $this->Post('/admin/appearance/default/copy', ['name' => 'Mine']);
        $this->assertStringContainsString('/admin/appearance/mine/editor', $copy->headers['Location']);
        $this->assertFileExists("$this->storage/themes/mine/theme.json");
        $this->assertStringContainsString('"Mine"', (string)file_get_contents("$this->storage/themes/mine/theme.json"));
        $this->Post('/admin/appearance/mine/activate');
        $this->assertSame(200, $this->Get('/')->status);
    }

    public function testEditingAThemeAndABrokenTemplateKeepsTheSiteUp(): void
    {
        $this->Post('/admin/appearance/default/copy', ['name' => 'Editable']);
        $this->Post('/admin/appearance/editable/activate');

        $home = (string)file_get_contents("$this->storage/themes/editable/components/home.html");
        $result = $this->Post('/admin/appearance/editable/editor', ['path' => 'components/home.html', 'contents' => str_replace('<div class="articles">', '<div class="articles"><p>Edited!</p>', $home)], true);
        $this->assertSame(303, $result->status);
        $this->assertStringContainsString('Edited!', $this->Get('/')->body);

        // A template that doesn't compile is saved, but the site keeps the last good build.
        $json = $this->app->Handle(new \Xepress\Http\Request('POST', '/admin/appearance/editable/editor', ['format' => 'json'],
            ['_token' => $this->session->Get('_csrf'), 'path' => 'components/home.html', 'contents' => '<if cond="{oops">'], '/site', '/site'));
        $data = json_decode($json->body, true);
        $this->assertTrue($data['saved']);
        $this->assertFalse($data['built']);
        $this->assertStringContainsString('home.html', $data['error']);
        $this->assertStringContainsString('Edited!', $this->Get('/')->body, 'the live site still works');
        $this->assertStringContainsStringIgnoringCase('last build failed', $this->Get('/admin/appearance')->body);

        // New files, and files the editor won't touch.
        $this->Post('/admin/appearance/editable/editor/new', ['path' => 'components/promo-box.html']);
        $this->assertFileExists("$this->storage/themes/editable/components/promo-box.html");
        foreach (['../../config.php', 'components/x.php', 'assets/.htaccess', 'evil.html', 'assets/a.php'] as $path)
        {
            $this->Post('/admin/appearance/editable/editor', ['path' => $path, 'contents' => '<?php echo 1;']);
            $this->assertFileDoesNotExist("$this->storage/themes/editable/" . ltrim($path, './'), $path);
        }
        $this->assertFileDoesNotExist("$this->storage/config.php.bak");
    }

    public function testDeletingThemes(): void
    {
        $this->Post('/admin/appearance/default/copy', ['name' => 'Spare']);
        $this->Post('/admin/appearance/default/delete');
        $this->assertDirectoryExists(dirname(__DIR__) . '/themes/default', 'built-in themes can\'t be deleted');
        $this->Post('/admin/appearance/spare/delete');
        $this->assertDirectoryDoesNotExist("$this->storage/themes/spare");
    }

    public function testThemeAssets(): void
    {
        preg_match('#href="(/site/theme/default/[^"]+/theme\.css)"#', $this->Get('/')->body, $m);
        $this->assertNotEmpty($m, 'the layout links its stylesheet');
        $css = $this->Get(substr($m[1], strlen('/site')));
        $this->assertSame(200, $css->status);
        $this->assertStringStartsWith('text/css', $css->headers['Content-Type']);
        $this->assertStringContainsString('immutable', $css->headers['Cache-Control']);

        foreach (['/theme/default/x/../theme.json', '/theme/default/x/../../src/App.php', '/theme/default/x/theme.json', '/theme/nope/x/theme.css'] as $route)
            $this->assertSame(404, $this->Get($route)->status, $route);
    }

    // endregion

    // region Securing theme code

    public function testChangingThemeCodeNeedsARecentPassword(): void
    {
        $this->Post('/admin/appearance/default/copy', ['name' => 'Guarded']);
        $this->session->Set('_confirmed_until', time() - 1);   // the 15 minutes are up
        $file = "$this->storage/themes/guarded/assets/theme.css";
        $before = (string)file_get_contents($file);

        $json = fn(array $data) => json_decode($this->app->Handle(new \Xepress\Http\Request('POST', '/admin/appearance/guarded/editor', ['format' => 'json'],
            $data + ['_token' => $this->session->Get('_csrf'), 'path' => 'assets/theme.css'], '/site', '/site', false, '203.0.113.9'))->body, true);

        $refused = $json(['contents' => 'body { color: red }']);
        $this->assertFalse($refused['saved']);
        $this->assertTrue($refused['needsConfirm']);
        $this->assertSame($before, file_get_contents($file));

        $this->assertFalse($json(['contents' => 'x', 'password' => 'wrong-password'])['saved']);
        $this->assertTrue($json(['contents' => 'body { color: red }', 'password' => 'correct-horse-battery'])['saved'], 'the password can come with the change');
        $this->assertTrue($json(['contents' => 'body { color: blue }'])['saved'], 'and lasts a while');

        // The same through /admin/confirm.
        $this->session->Set('_confirmed_until', time() - 1);
        $this->assertSame(422, $this->app->Handle(new \Xepress\Http\Request('POST', '/admin/confirm', ['format' => 'json'], ['_token' => $this->session->Get('_csrf'), 'password' => 'nope'], '/site', '/site'))->status);
        $this->assertSame(200, $this->app->Handle(new \Xepress\Http\Request('POST', '/admin/confirm', ['format' => 'json'], ['_token' => $this->session->Get('_csrf'), 'password' => 'correct-horse-battery'], '/site', '/site'))->status);

        // Uploads and new files ask too.
        $this->session->Set('_confirmed_until', time() - 1);
        $this->PostFile('/admin/plugins/themes', 'tiny.zip', $this->Zip(self::ThemeFiles()));
        $this->assertStringContainsString('Confirm your password', $this->session->TakeFlash()['text'] ?? '');
        $this->Post('/admin/appearance/guarded/editor/new', ['path' => 'components/sneaky.html']);
        $this->assertFileDoesNotExist("$this->storage/themes/guarded/components/sneaky.html");

        // Everything is in the log, with the address it came from.
        $log = $this->Database()->All('SELECT action, subject, ip FROM admin_log ORDER BY id');
        $actions = array_column($log, 'action');
        foreach (['theme.copy', 'confirm.failed', 'confirm.ok', 'file.save'] as $action)
            $this->assertContains($action, $actions);
        $this->assertContains('203.0.113.9', array_column($log, 'ip'));
        $this->assertStringContainsString('Saved a theme file', $this->Get('/admin/tools')->body);
        $this->assertStringContainsString('Changes to this theme', $this->Get('/admin/appearance/guarded/editor', ['file' => 'assets/theme.css'])->body);
    }

    public function testThemeCodeCanBeSwitchedOffOnTheServer(): void
    {
        $this->Post('/admin/appearance/default/copy', ['name' => 'Locked']);
        putenv('XEPRESS_THEME_CODE=0');
        try
        {
            $this->Boot();
            $file = "$this->storage/themes/locked/assets/theme.css";
            $before = (string)file_get_contents($file);
            $this->Post('/admin/appearance/locked/editor', ['path' => 'assets/theme.css', 'contents' => 'x', 'password' => 'correct-horse-battery']);
            $this->assertSame($before, file_get_contents($file), 'not even with the password');
            $this->PostFile('/admin/plugins/themes', 'tiny.zip', $this->Zip(self::ThemeFiles()));
            $this->assertStringContainsString('switched off', $this->session->TakeFlash()['text'] ?? '');
            $this->assertDirectoryDoesNotExist("$this->storage/themes/tiny");
            $this->assertStringContainsString('switched off', $this->Get('/admin/appearance/locked/editor')->body);

            // Customizing and arranging still work: they aren't code.
            $this->Post('/admin/appearance/locked/customize', ['settings' => ['accent' => '#111111']]);
            $this->Post('/admin/appearance/locked/activate');
            $this->assertStringContainsString('--theme-accent: #111111;', $this->Get('/')->body);
        }
        finally
        {
            putenv('XEPRESS_THEME_CODE');
        }
    }

    /** Template text is data: whatever a theme writes, the compiled PHP never runs it. */
    public function testHostileTemplatesCompileToHarmlessText(): void
    {
        $payloads = [
            "'; \$GLOBALS['xepress_pwned'] = 1; '",
            "\\'; \$GLOBALS['xepress_pwned'] = 1; //",
            '"; $GLOBALS["xepress_pwned"] = 1; //',
            '{$GLOBALS} $x {$x} \x41 \u0041 `id`',
            "?> <?= 1 ?> <% echo 1 %>",
        ];
        $text = '';
        foreach ($payloads as $payload)
            $text .= '<p class="p" title="' . htmlspecialchars($payload) . '">' . htmlspecialchars($payload, ENT_NOQUOTES) . "</p>\n";
        $text = str_replace(['<?=', '<%'], ['&lt;?=', '&lt;%'], $text);   // phpxe refuses PHP tags outright (tested below)
        $files = ['components/home.html' => "<div>$text</div>"] + self::ThemeFiles();
        $this->PostFile('/admin/plugins/themes', 'tiny.zip', $this->Zip($files));
        $this->assertSame('success', $this->session->TakeFlash()['type'] ?? null);
        $this->Post('/admin/appearance/tiny/activate');

        unset($GLOBALS['xepress_pwned']);
        $home = $this->Get('/')->body;
        $this->assertArrayNotHasKey('xepress_pwned', $GLOBALS);
        $this->assertStringContainsString("\$GLOBALS['xepress_pwned'] = 1;", html_entity_decode($home, ENT_QUOTES));
        foreach (['<p><?php echo 1; ?></p>', '<p><?= 1 ?></p>', '<script language="php">echo 1;</script>'] as $php)
        {
            $this->Post('/admin/appearance/tiny/editor', ['path' => 'components/home.html', 'contents' => $php]);
            $this->assertStringNotContainsString('<?php echo 1', (string)@file_get_contents(dirname(__DIR__) . '/build/themes/tiny/home.php'), $php);
        }
    }

    // endregion

    // region Tools

    public function testToolsRunTheWebCommandsOnly(): void
    {
        $this->assertStringContainsString('Command line only', $this->Get('/admin/tools')->body);
        $this->Post('/admin/tools', ['command' => 'schema status']);
        $page = $this->Get('/admin/tools')->body;
        $this->assertStringContainsString('Up to date.', $page);
        $this->assertStringContainsString('is-success', $page);

        $this->Post('/admin/tools', ['command' => 'schema cut']);
        $this->assertStringContainsString('command line', $this->session->TakeFlash()['text'] ?? '');
        $this->Post('/admin/tools', ['command' => 'rm -rf /']);
        $this->assertStringContainsString('command line', $this->session->TakeFlash()['text'] ?? '');
        $this->assertSame(419, $this->Post('/admin/tools', ['command' => 'build'], false)->status);
    }

    // endregion

    // region Plugins: submitting themes

    public function testSubmittingAThemeZip(): void
    {
        $zip = $this->Zip(array_combine(array_map(fn($p) => "tiny/$p", array_keys(self::ThemeFiles())), self::ThemeFiles()));
        $response = $this->PostFile('/admin/plugins/themes', 'tiny.zip', $zip, ['notes' => 'From a friend']);
        $this->assertSame(303, $response->status);
        $this->assertStringContainsString('Added Tiny 2.0.0', $this->session->TakeFlash()['text'] ?? '');

        $plugins = $this->Get('/admin/plugins/themes')->body;
        $this->assertStringContainsString('Tiny', $plugins);
        $this->assertStringContainsString('From a friend', $plugins);
        $this->assertSame('upload', $this->Database()->Value("SELECT source FROM plugins WHERE slug = 'tiny'"));

        $this->Post('/admin/appearance/tiny/activate');
        $home = $this->Get('/')->body;
        $this->assertStringContainsString('tiny-home', $home);
        $this->assertStringContainsString('--theme-tint: #112233;', $home);

        // The same name again needs "replace".
        $this->PostFile('/admin/plugins/themes', 'tiny.zip', $zip);
        $this->assertStringContainsString('already installed', $this->session->TakeFlash()['text'] ?? '');
        $files = self::ThemeFiles('Tiny', 'v2 ');
        $this->PostFile('/admin/plugins/themes', 'tiny.zip', $this->Zip(array_combine(array_map(fn($p) => "tiny/$p", array_keys($files)), $files)), ['replace' => '1']);
        $this->assertStringContainsString('Updated Tiny', $this->session->TakeFlash()['text'] ?? '');
        $this->assertStringContainsString('v2 Test Site', $this->Get('/')->body);

        // Download it again.
        $download = $this->Get('/admin/plugins/themes/tiny/download');
        $this->assertSame('application/zip', $download->headers['Content-Type']);
        $this->assertStringStartsWith('PK', $download->body);
    }

    public function testThemeZipsThatAreRefused(): void
    {
        $cases = [
            'PHP inside' => self::ThemeFiles() + ['assets/shell.php' => '<?php system($_GET[1]);'],
            'phtml template' => self::ThemeFiles() + ['components/x.phtml' => '<?php'],
            '.htaccess' => self::ThemeFiles() + ['assets/.htaccess' => 'AddHandler php .css'],
            'climbing out' => self::ThemeFiles() + ['../../evil.html' => 'x'],
            'no theme.json' => array_diff_key(self::ThemeFiles(), ['theme.json' => 1]),
            'missing article.html' => array_diff_key(self::ThemeFiles(), ['components/article.html' => 1]),
            'doesn\'t compile' => ['components/home.html' => '<if cond="{x">'] + self::ThemeFiles(),
            'PHP in a template' => ['components/home.html' => '<p><?php echo 1; ?></p>'] + self::ThemeFiles(),
            'a built-in name' => ['theme.json' => json_encode(['name' => 'X', 'slug' => 'broadsheet'])] + self::ThemeFiles(),
        ];
        foreach ($cases as $label => $files)
        {
            $this->PostFile('/admin/plugins/themes', 'theme.zip', $this->Zip($files));
            $flash = $this->session->TakeFlash();
            $this->assertSame('danger', $flash['type'] ?? null, "$label: " . json_encode($flash));
            $this->assertDirectoryDoesNotExist("$this->storage/themes/tiny", $label);
        }
        $this->PostFile('/admin/plugins/themes', 'theme.zip', 'not a zip at all');
        $this->assertStringContainsString('isn\'t a .zip', $this->session->TakeFlash()['text'] ?? '');
        $this->assertSame([], glob("$this->storage/themes/.incoming-*") ?: [], 'nothing is left behind');
        $this->assertFileDoesNotExist(dirname(__DIR__) . '/build/themes/tiny.error');
    }

    // endregion
}
