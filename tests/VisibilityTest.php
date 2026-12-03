<?php

namespace Xepress\Tests;

use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\ArraySession;
use Xepress\Security\Roles;
use Xepress\Security\Visibility;

/**
 * Who can see what: the site's level, then each category (a sub-category follows its parent), each article (follows
 * its category), each page, and each menu item's "Show to". Visitors are asked to sign in; signed-in people without
 * the role get "not found". Hidden things are left out of every list.
 */
final class VisibilityTest extends TestCase
{
    private const PASSWORD = 'a-long-enough-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
    }

    private function Owner(): void
    {
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'owner@example.com', 'password' => 'correct-horse-battery']);
    }

    private function Visitor(): void
    {
        $this->session = new ArraySession();
        $this->Boot();
    }

    private function As(string $role): void
    {
        $email = "$role." . bin2hex(random_bytes(3)) . '@example.com';
        (new UserRepository($this->Database()))->Create(ucfirst($role) . ' Person', $email, self::PASSWORD, $role);
        $this->Visitor();
        $this->assertSame(303, $this->Post('/signin', ['email' => $email, 'password' => self::PASSWORD])->status);
    }

    private function Category(string $name, array $extra = []): int
    {
        $this->assertSame(303, $this->Post('/admin/articles/categories', ['name' => $name] + $extra)->status);
        return (int)$this->Database()->Value('SELECT id FROM categories WHERE name = ?', [$name]);
    }

    private function Slug(int $id, string $table = 'articles'): string
    {
        return (string)$this->Database()->Value("SELECT slug FROM $table WHERE id = ?", [$id]);
    }

    public function testLevels(): void
    {
        $visitor = new Visibility(null);
        $this->assertTrue($visitor->Sees(Visibility::PUBLIC));
        $this->assertFalse($visitor->Sees(Roles::MEMBER));
        $author = new Visibility(Roles::AUTHOR);
        $this->assertTrue($author->Sees(Roles::CONTRIBUTOR));
        $this->assertFalse($author->Sees(Roles::EDITOR));
        $this->assertSame(['public', 'member', 'contributor', 'author'], $author->Levels());
        $this->assertTrue((new Visibility(Roles::OWNER))->Sees(Roles::ADMIN));
        // NULL follows the site.
        $this->assertFalse((new Visibility(null, Roles::MEMBER))->Sees(null));
        $this->assertSame('member', (new Visibility(null))->ArticleLevel(['visibility' => null], ['visibility' => null], ['visibility' => 'member']));
        $this->assertSame('public', (new Visibility(null, 'member'))->ArticleLevel(['visibility' => 'public'], ['visibility' => 'editor']));
        $this->assertNull(Visibility::Clean('owner'), 'the owner sees everything; it isn\'t a level');
        $this->assertNull(Visibility::Clean('nonsense'));
    }

    public function testAMembersOnlyCategoryAndItsArticles(): void
    {
        $this->Owner();
        $club = $this->Category('Club', ['visibility' => 'member']);
        $inner = $this->Category('Inner circle', ['parent_id' => (string)$club]);
        $news = $this->Category('News');
        $secret = $this->Write('Club notes', 'Members only text.', 'publish', ['category_id' => (string)$club]);
        $deeper = $this->Write('Inner notes', 'Deeper text.', 'publish', ['category_id' => (string)$inner]);
        $open = $this->Write('Open day', 'Everyone welcome.', 'publish', ['category_id' => (string)$club, 'visibility' => 'public']);
        $public = $this->Write('Public news', 'Hello all.', 'publish', ['category_id' => (string)$news]);
        $this->assertSame('member', $this->Database()->Value('SELECT visibility FROM categories WHERE id = ?', [$club]));
        $this->assertNull($this->Database()->Value('SELECT visibility FROM categories WHERE id = ?', [$inner]));
        $this->assertSame('public', $this->Database()->Value('SELECT visibility FROM articles WHERE id = ?', [$open]));
        $this->assertStringContainsString('Seen by: People signed in', $this->Get('/admin/articles/categories')->body);

        $this->Visitor();
        $home = $this->Get('/')->body;
        $this->assertStringContainsString('Public news', $home);
        $this->assertStringContainsString('Open day', $home, 'its own level wins over its category\'s');
        $this->assertStringNotContainsString('Club notes', $home);
        $this->assertStringNotContainsString('Inner notes', $home, 'a sub-category follows its parent');
        $page = $this->Get('/article/' . $this->Slug($secret));
        $this->assertSame(403, $page->status);
        $this->assertStringContainsString('Sign in to see this', $page->body);
        $this->assertStringContainsString('/site/signin?next=', $page->body);
        $this->assertStringNotContainsString('Members only text', $page->body);
        $this->assertSame(403, $this->Get('/article/' . $this->Slug($deeper))->status);
        $this->assertSame(403, $this->Get('/category/club')->status);
        $this->assertSame(200, $this->Get('/article/' . $this->Slug($open))->status);
        $this->assertSame(200, $this->Get('/category/news')->status);
        // No neighbour links into what they can't see.
        $this->assertStringNotContainsString('Club notes', $this->Get('/article/' . $this->Slug($public))->body);
        $this->assertStringNotContainsString('Inner notes', $this->Get('/article/' . $this->Slug($open))->body);

        $this->As(Roles::MEMBER);
        $this->assertSame(200, $this->Get('/article/' . $this->Slug($secret))->status);
        $this->assertStringContainsString('Members only text', $this->Get('/article/' . $this->Slug($secret))->body);
        $this->assertSame(200, $this->Get('/category/club')->status);
        $this->assertStringContainsString('Inner notes', $this->Get('/category/club')->body);
        $this->assertStringContainsString('Club notes', $this->Get('/')->body);
    }

    public function testRolesAboveMembers(): void
    {
        $this->Owner();
        $staff = $this->Write('Staff memo', 'For editors.', 'publish', ['visibility' => 'editor']);
        $slug = $this->Slug($staff);

        $this->As(Roles::AUTHOR);
        $this->assertSame(404, $this->Get("/article/$slug")->status, 'signed in without the role: as if it weren\'t there');
        $this->assertStringNotContainsString('Staff memo', $this->Get('/')->body);
        $this->As(Roles::EDITOR);
        $this->assertSame(200, $this->Get("/article/$slug")->status);
        $this->Owner();
        $this->assertSame(200, $this->Get("/article/$slug")->status);
    }

    public function testAPrivateSite(): void
    {
        $this->Owner();
        $about = $this->Post('/admin/pages', ['title' => 'About', 'kind' => 'content', 'body' => '<p>Who we are.</p>', 'action' => 'publish', 'in_menu' => '1', 'front' => '0']);
        $this->assertSame(303, $about->status);
        $hello = $this->Post('/admin/pages', ['title' => 'Hello', 'kind' => 'content', 'body' => '<p>Come in.</p>', 'action' => 'publish', 'in_menu' => '1', 'front' => '0', 'visibility' => 'public']);
        $this->assertSame(303, $hello->status);
        $this->assertSame('public', $this->Database()->Value("SELECT visibility FROM pages WHERE slug = 'hello'"));
        $this->Write('Members news', 'Inside.');
        (new SettingsRepository($this->Database()))->Save(['visibility' => 'member']);

        $this->Visitor();
        $home = $this->Get('/');
        $this->assertSame(403, $home->status);
        $this->assertStringContainsString('Sign in to see this', $home->body);
        $this->assertStringNotContainsString('Members news', $home->body);
        $this->assertSame(403, $this->Get('/about')->status);
        $this->assertSame(200, $this->Get('/hello')->status, 'a page can stay open on a private site');
        $this->assertSame(200, $this->Get('/signin')->status, 'signing in always works');
        $this->assertStringNotContainsString('>About<', $home->body, 'the menu leaves out what they can\'t see');
        $this->assertStringContainsString('>Hello<', $home->body);

        $this->As(Roles::MEMBER);
        $this->assertSame(200, $this->Get('/')->status);
        $this->assertStringContainsString('Members news', $this->Get('/')->body);
        $this->assertSame(200, $this->Get('/about')->status);
    }

    public function testTheSettingAndTheEditors(): void
    {
        $this->Owner();
        $settings = $this->Get('/admin/settings')->body;
        $this->assertStringContainsString('id="site-visibility"', $settings);
        $this->assertStringContainsString('<option value="member">People signed in</option>', $settings);
        $this->assertStringContainsString('id="page-visibility"', $this->Get('/admin/pages/new')->body);
        $editor = $this->Get('/admin/articles/new')->body;
        $this->assertStringContainsString('Who can see it', $editor);
        $this->assertStringContainsString('Like its category', $editor);
        // Nonsense isn't stored.
        $id = $this->Write('Odd', 'Text.', 'publish', ['visibility' => 'owner']);
        $this->assertNull($this->Database()->Value('SELECT visibility FROM articles WHERE id = ?', [$id]));
    }

    public function testMenuItemsShowToSomeOnly(): void
    {
        $this->Owner();
        $this->Post('/admin/pages/menu', ['menu' => json_encode([
            ['kind' => 'home', 'label' => 'Home'],
            ['kind' => 'link', 'label' => 'Join the club', 'url' => '/join', 'show' => 'visitors'],
            ['kind' => 'link', 'label' => 'Staff room', 'url' => '/admin', 'show' => 'editor'],
            ['kind' => 'link', 'label' => 'Odd', 'url' => '/x', 'show' => 'nonsense'],
        ])]);
        $this->assertStringContainsString('"show":"editor"', (string)$this->Database()->Value("SELECT value FROM settings WHERE name = 'menu'"));
        $this->assertStringContainsString('Only editors and up', $this->Get('/admin/pages/menu')->body);
        $owner = $this->Get('/')->body;
        $this->assertStringContainsString('>Staff room<', $owner);
        $this->assertStringNotContainsString('>Join the club<', $owner);
        $this->assertStringContainsString('>Odd<', $owner, 'an unknown rule = shown to everyone');

        $this->Visitor();
        $visitor = $this->Get('/')->body;
        $this->assertStringContainsString('>Join the club<', $visitor);
        $this->assertStringNotContainsString('>Staff room<', $visitor);
        $this->As(Roles::AUTHOR);
        $this->assertStringNotContainsString('>Staff room<', $this->Get('/')->body);
        $this->assertStringNotContainsString('>Join the club<', $this->Get('/')->body);
    }

    public function testContentFilesCarryIt(): void
    {
        $this->Owner();
        $club = $this->Category('Club', ['visibility' => 'member']);
        $this->Write('Club notes', 'Text.', 'publish', ['category_id' => (string)$club]);
        $this->Write('Staff memo', 'Text.', 'publish', ['visibility' => 'editor']);
        $this->Post('/admin/pages', ['title' => 'Inside', 'kind' => 'content', 'body' => '<p>x</p>', 'action' => 'publish', 'in_menu' => '0', 'front' => '0', 'visibility' => 'author']);
        $this->Post('/admin/pages/menu', ['menu' => json_encode([['kind' => 'link', 'label' => 'Join', 'url' => '/join', 'show' => 'visitors']])]);
        (new SettingsRepository($this->Database()))->Save(['visibility' => 'member']);

        $data = json_decode($this->Get('/admin/tools/content/export', ['as' => 'json'])->body, true);
        $this->assertSame('member', $data['site']['visibility']);
        $this->assertSame('member', $data['categories'][0]['visibility']);
        $articles = array_column($data['articles'], null, 'slug');
        $this->assertArrayNotHasKey('visibility', $articles['club-notes'], 'it follows its category');
        $this->assertSame('editor', $articles['staff-memo']['visibility']);
        $this->assertSame('author', array_column($data['pages'], null, 'slug')['inside']['visibility']);
        $this->assertSame('visitors', $data['menu'][0]['show']);

        // Into a new site.
        $json = json_encode($data);
        $this->tearDown();
        $this->setUp();
        $this->Owner();
        $this->PostFile('/admin/tools/content/check', 'content.json', $json);
        $this->assertSame(303, $this->Post('/admin/tools/content/import', ['mode' => 'skip', 'site' => '1', 'theme' => '1', 'menu' => '1'])->status);
        $this->assertSame(200, $this->Get('/admin/tools/content')->status, 'the page shows what was imported');
        $db = $this->Database();
        $this->assertSame('member', $db->Value("SELECT value FROM settings WHERE name = 'visibility'"));
        $this->assertSame('member', $db->Value("SELECT visibility FROM categories WHERE slug = 'club'"));
        $this->assertNull($db->Value("SELECT visibility FROM articles WHERE slug = 'club-notes'"));
        $this->assertSame('editor', $db->Value("SELECT visibility FROM articles WHERE slug = 'staff-memo'"));
        $this->assertSame('author', $db->Value("SELECT visibility FROM pages WHERE slug = 'inside'"));
        $this->assertStringContainsString('"show":"visitors"', (string)$db->Value("SELECT value FROM settings WHERE name = 'menu'"));

        // A level xepress doesn't know stops the import.
        $data['articles'][0]['visibility'] = 'friends';
        $this->assertStringContainsString('"visibility" is one of public, member', self::Text($this->PostFile('/admin/tools/content/check', 'content.json', json_encode($data))));
    }
}
