<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

/**
 * Folders in the media library: a tree, as deep as you like. They're only for organising: files keep their
 * addresses wherever they're filed.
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
            foreach ($this->db->All('SELECT id, parent_id, name FROM media_folders ORDER BY name COLLATE NOCASE') as $row)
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

    /** Deletes a folder: its files and folders move up into its parent first, so nothing is lost. */
    public function Delete(int $id): void
    {
        $folder = $this->Find($id) ?? throw new \InvalidArgumentException('That folder doesn\'t exist anymore.');
        $this->db->Transaction(function (Database $db) use ($folder, $id) {
            $db->Run('UPDATE media SET folder_id = ? WHERE folder_id = ?', [$folder['parent_id'], $id]);
            foreach ($this->Children($id) as $child)
            {
                // A sub-folder with the same name as one in the parent gets " (2)".
                $name = $child['name'];
                for ($n = 2; $this->NameTaken($name, $folder['parent_id'], $child['id'], $id); $n++)
                    $name = "{$child['name']} ($n)";
                $db->Run('UPDATE media_folders SET parent_id = ?, name = ? WHERE id = ?', [$folder['parent_id'], $name, $child['id']]);
            }
            $db->Run('DELETE FROM media_folders WHERE id = ?', [$id]);
        });
        $this->all = null;
    }

    /** Files directly in each folder: id => count (null key = the top). */
    public function FileCounts(): array
    {
        $counts = [];
        foreach ($this->db->All('SELECT folder_id, COUNT(*) AS n FROM media GROUP BY folder_id') as $row)
            $counts[$row['folder_id'] === null ? 0 : (int)$row['folder_id']] = (int)$row['n'];
        return $counts;
    }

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
