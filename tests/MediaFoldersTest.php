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
        $this->assertStringContainsString('Library', $this->Get('/admin/media', ['folder' => (string)$year])->body);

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
