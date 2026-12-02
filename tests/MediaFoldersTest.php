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

        // Deleting several things puts them in the recycle bin, a folder with what's in it.
        $this->Upload(['deep.png' => self::Png()], ['folder' => (string)$inner]);
        $deep = max($this->Ids());
        $deleted = $this->Json('/admin/media/delete', ['ids' => "$two", 'folders' => "$inner"]);
        $this->assertTrue($deleted['ok']);
        $this->assertStringContainsString('recycle bin', $deleted['message']);
        $this->assertNotNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$two]));
        $this->assertNotNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$deep]));
        $this->assertSame($inner, $this->FolderOf($deep), 'it stays in its folder, in the bin');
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

    public function testDeletedFoldersGoToTheRecycleBinWithEverythingInThem(): void
    {
        $outer = $this->Folder('Outer');
        $inner = $this->Folder('Inner', $outer);
        $deep = $this->Folder('Deep', $inner);
        $this->Upload(['a.png' => self::Png()], ['folder' => (string)$inner]);
        $this->Upload(['b.png' => self::Png()], ['folder' => (string)$deep]);
        $this->Upload(['loose.png' => self::Png()]);
        [$a, $b, $loose] = $this->Ids();
        $path = fn(int $id) => "$this->storage/uploads/" . $this->Database()->Value('SELECT path FROM media WHERE id = ?', [$id]);

        // A file deleted earlier from inside the folder keeps its own place in the bin.
        $this->Json('/admin/media/delete', ['ids' => "$a"]);
        $this->Database()->Run("UPDATE media SET deleted_at = '2026-01-01 00:00:00' WHERE id = ?", [$a]);   // a while ago
        $this->Post("/admin/media/folders/$inner/delete");
        $this->assertStringContainsString('recycle bin', $this->session->TakeFlash()['text'] ?? '');

        // Gone from the library, everything inside it too; the files are still there.
        $library = $this->Listing(['folder' => (string)$outer]);
        $this->assertSame([], $library['folders']);
        $this->assertSame([], array_values(array_intersect([$inner, $deep], array_column($library['tree'], 'id'))));
        $this->assertNotContains($b, array_column($this->Listing(['q' => 'b'])['files'], 'id'), 'search skips the bin');
        $this->assertFileExists($path($b));
        $this->assertSame(1, $library['binCount'], 'the folder counts once, with what was in it');

        // The bin's top: the folder, not what's in it.
        $bin = $this->Listing(['bin' => '1']);
        $this->assertTrue($bin['bin']);
        $this->assertSame(['Inner'], array_column($bin['folders'], 'name'));
        $this->assertSame([], $bin['files']);
        $this->assertSame(1, $bin['binCount']);
        $this->assertSame(2, $bin['binFiles']);
        // Inside the deleted folder, read-only.
        $inside = $this->Listing(['bin' => '1', 'folder' => (string)$inner]);
        $this->assertSame(['Deep'], array_column($inside['folders'], 'name'));
        $this->assertSame([$a], array_column($inside['files'], 'id'));
        $this->assertSame([['id' => $inner, 'name' => 'Inner']], $inside['path']);

        // Moving and uploading into a binned folder isn't possible.
        $this->assertFalse($this->Json('/admin/media/move', ['ids' => "$loose", 'folder' => (string)$inner])['ok']);

        // Restoring the folder brings back what went in with it, not the file deleted before.
        $this->Folder('Inner', $outer);   // the name's been taken since
        $restored = $this->Json('/admin/media/restore', ['folders' => "$inner"]);
        $this->assertTrue($restored['ok']);
        $row = $this->Database()->One('SELECT name, parent_id, deleted_at FROM media_folders WHERE id = ?', [$inner]);
        $this->assertSame(['name' => 'Inner (2)', 'parent_id' => $outer, 'deleted_at' => null], $row);
        $this->assertNull($this->Database()->Value('SELECT deleted_at FROM media_folders WHERE id = ?', [$deep]));
        $this->assertNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$b]));
        $this->assertNotNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$a]));
        $this->assertSame([$a], array_column($this->Listing(['bin' => '1'])['files'], 'id'), 'and is now at the top of the bin');
        // ... which now restores into the folder it came from.
        $this->Json('/admin/media/restore', ['ids' => "$a"]);
        $this->assertSame($inner, $this->FolderOf($a));
        $this->assertNull($this->Database()->Value('SELECT deleted_at FROM media WHERE id = ?', [$a]));

        // A file whose folder is gone comes back at the top.
        $this->Json('/admin/media/delete', ['ids' => "$a"]);
        $this->Json('/admin/media/delete', ['folders' => "$inner"]);
        $this->Json('/admin/media/restore', ['ids' => "$a"]);
        $this->assertNull($this->FolderOf($a));

        // Deleting for good removes the files from disk, the folder and everything inside it.
        $this->Json('/admin/media/delete', ['ids' => "$loose"]);
        $bPath = $path($b);
        $purged = $this->Json('/admin/media/purge', ['folders' => "$inner"]);
        $this->assertTrue($purged['ok']);
        $this->assertFileDoesNotExist($bPath);
        $this->assertNull($this->Database()->Value('SELECT id FROM media WHERE id = ?', [$b]));
        $this->assertNull($this->Database()->Value('SELECT id FROM media_folders WHERE id = ?', [$deep]));
        $this->assertNotNull($this->Database()->Value('SELECT id FROM media WHERE id = ?', [$loose]), 'only what was chosen');
        $this->assertNotNull($this->Database()->Value('SELECT id FROM media WHERE id = ?', [$a]), 'a restored file is safe');

        // Live files can't be purged, and emptying the bin takes the rest.
        $this->Json('/admin/media/purge', ['ids' => "$a"]);
        $this->assertNotNull($this->Database()->Value('SELECT id FROM media WHERE id = ?', [$a]));
        $loosePath = $path($loose);
        $this->assertTrue($this->Json('/admin/media/purge', ['all' => '1'])['ok']);
        $this->assertFileDoesNotExist($loosePath);
        $this->assertSame(0, $this->Listing(['bin' => '1'])['binCount']);
        $this->assertSame(1, (int)$this->Database()->Value('SELECT COUNT(*) FROM media'));
    }

    private function Listing(array $query): array
    {
        return json_decode($this->Get('/admin/media', ['format' => 'json'] + $query)->body, true);
    }

    public function testFoldersNeedSigningIn(): void
    {
        $this->Post('/admin/logout');
        $this->assertStringStartsWith('/site/signin', (string)($this->Post('/admin/media/folders', ['name' => 'x'])->headers['Location'] ?? null));
        $this->assertStringStartsWith('/site/signin', (string)($this->Post('/admin/media/move', ['ids' => '1'])->headers['Location'] ?? null));
    }
}
