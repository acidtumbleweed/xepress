<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

/**
 * Folders in the media library: a tree, as deep as you like. They're only for organising: files keep their
 * addresses wherever they're filed.
 *
 * Deleting a folder puts it in the recycle bin (deleted_at) with everything inside it, stamped with the same time;
 * All(), Children(), Tree() and the rest only see folders in the library. The bin's own methods are at the end.
 */
final class MediaFolderRepository
{
    private ?array $all = null;

    public function __construct(private readonly Database $db) {}

    /** @return array<int, array{id: int, parent_id: ?int, name: string}> by id */
    public function All(): array
    {
        if ($this->all === null)
        {
            $this->all = [];
            foreach ($this->db->All('SELECT id, parent_id, name FROM media_folders WHERE deleted_at IS NULL ORDER BY name COLLATE NOCASE') as $row)
                $this->all[(int)$row['id']] = ['id' => (int)$row['id'], 'parent_id' => $row['parent_id'] === null ? null : (int)$row['parent_id'], 'name' => $row['name']];
        }
        return $this->all;
    }

    public function Find(int $id): ?array
    {
        return $this->All()[$id] ?? null;
    }

    /** @return array<int, array> the folders directly in $parent (null = the top), by name */
    public function Children(?int $parent): array
    {
        return array_values(array_filter($this->All(), fn(array $f) => $f['parent_id'] === $parent));
    }

    /**
     * Every folder in tree order, each with its depth: for the folder tree and "move to" lists.
     *
     * @return array<int, array{id: int, parent_id: ?int, name: string, depth: int, path: string}>
     */
    public function Tree(?int $parent = null, int $depth = 0, string $path = ''): array
    {
        $out = [];
        foreach ($this->Children($parent) as $folder)
        {
            $here = $path === '' ? $folder['name'] : "$path / {$folder['name']}";
            $out[] = $folder + ['depth' => $depth, 'path' => $here];
            array_push($out, ...$this->Tree($folder['id'], $depth + 1, $here));
        }
        return $out;
    }

    /** @return array<int, array> the folder and the ones it's in, from the top down */
    public function Path(?int $id): array
    {
        $path = [];
        for ($folder = $id === null ? null : $this->Find($id); $folder !== null && count($path) < 50; $folder = $folder['parent_id'] === null ? null : $this->Find($folder['parent_id']))
            array_unshift($path, $folder);
        return $path;
    }

    /** @return int[] the folder and every folder inside it, however deep */
    public function Descendants(int $id): array
    {
        $ids = [$id];
        foreach ($this->Children($id) as $child)
            array_push($ids, ...$this->Descendants($child['id']));
        return $ids;
    }

    /** A folder's name, checked: one line, no slashes, 1-100 characters. */
    public static function CleanName(string $name): string
    {
        return mb_substr(trim((string)preg_replace('/[\s\/\\\\]+/u', ' ', $name)), 0, 100);
    }

    /** @throws \InvalidArgumentException with a message for the owner */
    public function Create(string $name, ?int $parent): int
    {
        $name = $this->CheckName($name, $parent, null);
        $id = $this->db->Insert('INSERT INTO media_folders (parent_id, name, created_at) VALUES (?, ?, ?)', [$parent, $name, Clock::Now()]);
        $this->all = null;
        return $id;
    }

    /** @throws \InvalidArgumentException */
    public function Rename(int $id, string $name): void
    {
        $folder = $this->Find($id) ?? throw new \InvalidArgumentException('That folder doesn\'t exist anymore.');
        $name = $this->CheckName($name, $folder['parent_id'], $id);
        $this->db->Run('UPDATE media_folders SET name = ? WHERE id = ?', [$name, $id]);
        $this->all = null;
    }

    /** Moves a folder (with everything in it) into another, or to the top. @throws \InvalidArgumentException */
    public function Move(int $id, ?int $parent): void
    {
        $folder = $this->Find($id) ?? throw new \InvalidArgumentException('That folder doesn\'t exist anymore.');
        if ($parent !== null && ($this->Find($parent) === null || in_array($parent, $this->Descendants($id), true)))
            throw new \InvalidArgumentException('A folder can\'t go inside itself.');
        $this->CheckName($folder['name'], $parent, $id);
        $this->db->Run('UPDATE media_folders SET parent_id = ? WHERE id = ?', [$parent, $id]);
        $this->all = null;
    }

    /**
     * Puts a folder in the recycle bin with everything inside it (folders and files, however deep), all stamped with
     * the same time so restoring it brings back exactly that.
     */
    public function Delete(int $id): void
    {
        $this->Find($id) ?? throw new \InvalidArgumentException('That folder doesn\'t exist anymore.');
        $ids = $this->Descendants($id);
        $now = Clock::Now();
        $in = implode(',', array_fill(0, count($ids), '?'));
        $this->db->Transaction(function (Database $db) use ($ids, $in, $now) {
            $db->Run("UPDATE media SET deleted_at = ? WHERE deleted_at IS NULL AND folder_id IN ($in)", [$now, ...$ids]);
            $db->Run("UPDATE media_folders SET deleted_at = ? WHERE id IN ($in)", [$now, ...$ids]);
        });
        $this->all = null;
    }

    /** Files directly in each folder: id => count (null key = the top). */
    public function FileCounts(): array
    {
        $counts = [];
        foreach ($this->db->All('SELECT folder_id, COUNT(*) AS n FROM media WHERE deleted_at IS NULL GROUP BY folder_id') as $row)
            $counts[$row['folder_id'] === null ? 0 : (int)$row['folder_id']] = (int)$row['n'];
        return $counts;
    }

    // region Recycle bin

    /** @return array<int, array{id: int, parent_id: ?int, name: string, deleted_at: ?string}> every folder, binned or not */
    private function Everything(): array
    {
        $all = [];
        foreach ($this->db->All('SELECT id, parent_id, name, deleted_at FROM media_folders ORDER BY name COLLATE NOCASE') as $row)
            $all[(int)$row['id']] = ['id' => (int)$row['id'], 'parent_id' => $row['parent_id'] === null ? null : (int)$row['parent_id'], 'name' => $row['name'], 'deleted_at' => $row['deleted_at']];
        return $all;
    }

    /** A folder in the bin, else null. */
    public function FindBinned(int $id): ?array
    {
        $folder = $this->Everything()[$id] ?? null;
        return $folder !== null && $folder['deleted_at'] !== null ? $folder : null;
    }

    /**
     * Folders in the bin directly under $parent: with null, the bin's top (folders whose parent is in the library or
     * at the top); with a binned folder, the binned folders in it.
     *
     * @return array<int, array{id: int, parent_id: ?int, name: string, deleted_at: string}>
     */
    public function BinnedIn(?int $parent): array
    {
        $all = $this->Everything();
        $out = [];
        foreach ($all as $folder)
        {
            if ($folder['deleted_at'] === null)
                continue;
            $parentBinned = $folder['parent_id'] !== null && ($all[$folder['parent_id']]['deleted_at'] ?? null) !== null;
            if ($parent === null ? !$parentBinned : $folder['parent_id'] === $parent)
                $out[] = $folder;
        }
        return $out;
    }

    /** @return int[] a folder and every folder inside it, binned or not */
    public function AllInside(int $id): array
    {
        $all = $this->Everything();
        $ids = [$id];
        for ($i = 0; $i < count($ids); $i++)
            foreach ($all as $folder)
                if ($folder['parent_id'] === $ids[$i])
                    $ids[] = $folder['id'];
        return $ids;
    }

    /** @return array<int, array> the binned folder and the binned ones it's in, from the top of the bin down */
    public function BinPath(?int $id): array
    {
        $all = $this->Everything();
        $path = [];
        for ($folder = $id === null ? null : ($all[$id] ?? null); $folder !== null && $folder['deleted_at'] !== null && count($path) < 50; $folder = $folder['parent_id'] === null ? null : ($all[$folder['parent_id']] ?? null))
            array_unshift($path, $folder);
        return $path;
    }

    /**
     * Takes a folder out of the bin with what went in with it (the same deleted_at), back where it was; to the top of
     * the library when the folder it was in is still in the bin. A clashing name gets " (2)". Returns where it went.
     */
    public function Restore(int $id): ?int
    {
        $folder = $this->FindBinned($id) ?? throw new \InvalidArgumentException('That folder isn\'t in the bin anymore.');
        $parent = $folder['parent_id'] !== null && $this->Find($folder['parent_id']) !== null ? $folder['parent_id'] : null;
        $name = $folder['name'];
        for ($n = 2; $this->NameTaken($name, $parent, $id); $n++)
            $name = "{$folder['name']} ($n)";
        $all = $this->Everything();
        $ids = array_values(array_filter($this->AllInside($id), fn(int $f) => $all[$f]['deleted_at'] === $folder['deleted_at']));
        $in = implode(',', array_fill(0, count($ids), '?'));
        $this->db->Transaction(function (Database $db) use ($ids, $in, $folder, $parent, $name, $id) {
            $db->Run("UPDATE media SET deleted_at = NULL WHERE deleted_at = ? AND folder_id IN ($in)", [$folder['deleted_at'], ...$ids]);
            $db->Run("UPDATE media_folders SET deleted_at = NULL WHERE id IN ($in)", $ids);
            $db->Run('UPDATE media_folders SET parent_id = ?, name = ? WHERE id = ?', [$parent, $name, $id]);
        });
        $this->all = null;
        return $parent;
    }

    /** Removes folders' rows for good (the caller has removed their files). */
    public function Purge(array $ids): void
    {
        if ($ids === [])
            return;
        $this->db->Run('UPDATE media_folders SET parent_id = NULL WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $this->db->Run('DELETE FROM media_folders WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $this->all = null;
    }

    /** @return int[] every folder in the bin */
    public function AllBinned(): array
    {
        return array_map('intval', array_column($this->db->All('SELECT id FROM media_folders WHERE deleted_at IS NOT NULL'), 'id'));
    }

    // endregion

    private function CheckName(string $name, ?int $parent, ?int $self): string
    {
        $name = self::CleanName($name);
        if ($name === '')
            throw new \InvalidArgumentException('Give the folder a name.');
        if ($this->NameTaken($name, $parent, $self))
            throw new \InvalidArgumentException("There's already a folder called “{$name}” here.");
        return $name;
    }

    private function NameTaken(string $name, ?int $parent, ?int $self, ?int $ignore = null): bool
    {
        foreach ($this->Children($parent) as $folder)
            if ($folder['id'] !== $self && $folder['id'] !== $ignore && mb_strtolower($folder['name']) === mb_strtolower($name))
                return true;
        return false;
    }
}
