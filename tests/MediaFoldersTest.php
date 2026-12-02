<?php

namespace Xepress\Tests;

/**
 * Folders in the media library: nested, renamed, moved and deleted without losing a file, and files filed into them.
 */
final class MediaFoldersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->Install();
    }

    private function Folder(string $name, ?int $parent = null): int
    {
        $response = $this->Post('/admin/media/folders', ['name' => $name, 'parent' => (string)($parent ?? '')]);
        preg_match('#folder=(\d+)#', $response->headers['Location'] ?? '', $m);
        $this->assertNotEmpty($m, json_encode($this->session->TakeFlash()));
        return (int)$m[1];
    }

    private function Ids(): array
    {
        return array_map('intval', $this->Database()->Value("SELECT COUNT(*) FROM media") ? array_column($this->Database()->All('SELECT id FROM media ORDER BY id'), 'id') : []);
    }

    private function FolderOf(int $id): ?int
    {
        $value = $this->Database()->Value('SELECT folder_id FROM media WHERE id = ?', [$id]);
        return $value === null ? null : (int)$value;
    }

    public function testFoldersAndFilingFiles(): void
    {
        $photos = $this->Folder('Photos');
        $year = $this->Folder('2026', $photos);
        $page = $this->Get('/admin/media', ['folder' => (string)$year])->body;
        $this->assertStringContainsString('data-explorer', $page);
        preg_match('/data-config="([^"]+)"/', $page, $m);
        $config = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertSame($year, $config['folder']);
        $this->assertSame(['Photos', '2026'], array_column($config['listing']['path'], 'name'));

        // Uploads land in the folder they're sent to.
        $this->Upload(['cat.png' => self::Png()], ['folder' => (string)$year]);
        $this->Upload(['dog.png' => self::Png(), 'notes.txt' => "hello\n"]);
        [$cat, $dog, $notes] = $this->Ids();
        $this->assertSame($year, $this->FolderOf($cat));
        $this->assertNull($this->FolderOf($dog));

        // Moving files keeps their address.
        $before = $this->Database()->Value('SELECT path FROM media WHERE id = ?', [$dog]);
        $this->Post('/admin/media/move', ['ids' => "$dog,$notes", 'folder' => (string)$photos]);
        $this->assertSame($photos, $this->FolderOf($dog));
        $this->assertSame($before, $this->Database()->Value('SELECT path FROM media WHERE id = ?', [$dog]));

        // The pickers browse folders.
        $json = json_decode($this->Get('/admin/media', ['format' => 'json', 'folder' => (string)$photos])->body, true);
        $this->assertSame(['2026'], array_column($json['folders'], 'name'));
        $this->assertCount(2, $json['files']);
        $this->assertSame(['Photos'], array_column($json['path'], 'name'));
        $images = json_decode($this->Get('/admin/media', ['format' => 'json', 'folder' => (string)$photos, 'type' => 'images'])->body, true);
        $this->assertCount(1, $images['files'], 'images only');

        // Search looks in every folder.
        $found = json_decode($this->Get('/admin/media', ['format' => 'json', 'q' => 'cat'])->body, true);
        $this->assertSame(['cat.png'], array_column($found['files'], 'name'));
    }

    private function Json(string $route, array $data): array
    {
        $data += ['_token' => $this->session->Get('_csrf')];
        return json_decode($this->app->Handle(new \Xepress\Http\Request('POST', $route, ['format' => 'json'], $data, '/site', '/site'))->body, true);
    }

    public function testTheFileManagerMovesAndDeletesFoldersAndFiles(): void
    {
        $a = $this->Folder('A');
        $b = $this->Folder('B');
        $inner = $this->Folder('Inner', $a);
        $this->Upload(['one.png' => self::Png(), 'two.txt' => "Some notes.\n"]);
        [$one, $two] = $this->Ids();

        // Folders and files together, dragged onto B.
        $moved = $this->Json('/admin/media/move', ['folders' => "$a", 'ids' => "$one", 'folder' => (string)$b]);
        $this->assertTrue($moved['ok']);
        $this->assertSame(2, $moved['moved']);
        $this->assertSame($b, (int)$this->Database()->Value('SELECT parent_id FROM media_folders WHERE id = ?', [$a]));
        $this->assertSame($b, $this->FolderOf($one));

        // Never into itself or a folder inside it.
        $refused = $this->Json('/admin/media/move', ['folders' => "$b", 'folder' => (string)$inner]);
        $this->assertFalse($refused['ok']);
        $this->assertStringContainsString('inside itself', $refused['message']);

        // Renaming a file changes its name, not its address.
        $path = $this->Database()->Value('SELECT path FROM media WHERE id = ?', [$two]);
        $renamed = $this->Json("/admin/media/$two", ['name' => 'Notes for later.txt']);
        $this->assertSame('Notes for later.txt', $renamed['file']['name']);
        $this->assertSame($path, $this->Database()->Value('SELECT path FROM media WHERE id = ?', [$two]));
        $this->assertFalse($this->Json("/admin/media/$two", ['name' => '  '])['ok']);

        // Deleting several things: files go, folders' contents move up.
        $this->Upload(['deep.png' => self::Png()], ['folder' => (string)$inner]);
        $deep = max($this->Ids());
        $deleted = $this->Json('/admin/media/delete', ['ids' => "$two", 'folders' => "$inner"]);
        $this->assertTrue($deleted['ok']);
        $this->assertNull($this->Database()->Value('SELECT id FROM media WHERE id = ?', [$two]));
        $this->assertSame($a, $this->FolderOf($deep), 'the deleted folder\'s file moved up into A');
    }

    public function testFolderNamesAndMoves(): void
    {
        $a = $this->Folder('Work');
        $b = $this->Folder('Clients', $a);
        $this->Post('/admin/media/folders', ['name' => 'work', 'parent' => '']);
        $this->assertStringContainsString('already a folder', $this->session->TakeFlash()['text'] ?? '', 'names are unique in their folder');
        $this->Post('/admin/media/folders', ['name' => '  /  ', 'parent' => '']);
        $this->assertStringContainsString('Give the folder a name', $this->session->TakeFlash()['text'] ?? '');

        $this->Post("/admin/media/folders/$a", ['parent' => (string)$b]);
        $this->assertStringContainsString('can\'t go inside itself', $this->session->TakeFlash()['text'] ?? '');
        $this->Post("/admin/media/folders/$b", ['name' => 'Customers', 'parent' => '']);
        $row = $this->Database()->One('SELECT name, parent_id FROM media_folders WHERE id = ?', [$b]);
        $this->assertSame(['name' => 'Customers', 'parent_id' => null], $row);
    }

    public function testDeletingAFolderKeepsWhatsInIt(): void
    {
        $outer = $this->Folder('Outer');
        $inner = $this->Folder('Inner', $outer);
        $deep = $this->Folder('Deep', $inner);
        $this->Folder('Deep', $outer);   // the same name, one level up
        $this->Upload(['a.png' => self::Png()], ['folder' => (string)$inner]);
        [$file] = $this->Ids();

        $this->Post("/admin/media/folders/$inner/delete");
        $this->assertSame($outer, $this->FolderOf($file), 'its files move up');
        $this->assertFileExists("$this->storage/uploads/" . $this->Database()->Value('SELECT path FROM media WHERE id = ?', [$file]));
        $moved = $this->Database()->One('SELECT name, parent_id FROM media_folders WHERE id = ?', [$deep]);
        $this->assertSame($outer, (int)$moved['parent_id'], 'and its folders');
        $this->assertSame('Deep (2)', $moved['name'], 'renamed rather than clashing');
    }

    public function testFoldersNeedSigningIn(): void
    {
        $this->Post('/admin/logout');
        $this->assertSame('/site/admin/login', $this->Post('/admin/media/folders', ['name' => 'x'])->headers['Location'] ?? null);
        $this->assertSame('/site/admin/login', $this->Post('/admin/media/move', ['ids' => '1'])->headers['Location'] ?? null);
    }
}
