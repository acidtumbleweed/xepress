<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

final class MediaRepository
{
    public function __construct(private readonly Database $db) {}

    public function Add(string $path, string $originalName, string $mime, int $size, ?int $width, ?int $height, ?int $folder = null): int
    {
        return $this->db->Insert('INSERT INTO media (path, original_name, mime, size, width, height, alt, created_at, folder_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$path, $originalName, $mime, $size, $width, $height, pathinfo($originalName, PATHINFO_FILENAME), Clock::Now(), $folder]);
    }

    /**
     * Files in one folder (null = the top of the library), newest first; or, with $search, files anywhere whose name
     * or description has every word.
     *
     * @return array<int, array>
     */
    public function InFolder(?int $folder, bool $imagesOnly = false, string $search = ''): array
    {
        $where = [];
        $params = [];
        if (trim($search) !== '')
        {
            foreach (preg_split('/\s+/', trim($search)) as $word)
            {
                $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)) . '%';
                $where[] = "(LOWER(original_name) LIKE ? ESCAPE '!' OR LOWER(alt) LIKE ? ESCAPE '!')";
                array_push($params, $like, $like);
            }
        }
        else
        {
            $where[] = $folder === null ? 'folder_id IS NULL' : 'folder_id = ?';
            if ($folder !== null)
                $params[] = $folder;
        }
        if ($imagesOnly)
            $where[] = "mime LIKE 'image/%'";
        return $this->db->All('SELECT * FROM media WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC, id DESC', $params);
    }

    /** Files them into a folder (null = the top). Returns how many moved. */
    public function MoveTo(array $ids, ?int $folder): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
        if ($ids === [])
            return 0;
        return $this->db->Run('UPDATE media SET folder_id = ? WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', [$folder, ...$ids]);
    }

    public function Find(int $id): ?array
    {
        return $this->db->One('SELECT * FROM media WHERE id = ?', [$id]);
    }

    /** @return array<int, array> Newest first, optionally only images. */
    public function All(bool $imagesOnly = false): array
    {
        return $this->db->All('SELECT * FROM media' . ($imagesOnly ? " WHERE mime LIKE 'image/%'" : '') . ' ORDER BY created_at DESC, id DESC');
    }

    public function SetAlt(int $id, string $alt): void
    {
        $this->db->Run('UPDATE media SET alt = ? WHERE id = ?', [$alt, $id]);
    }

    /** The name the library shows (the file's address stays as it was). */
    public function SetName(int $id, string $name): void
    {
        $this->db->Run('UPDATE media SET original_name = ? WHERE id = ?', [$name, $id]);
    }

    public function Delete(int $id): void
    {
        $this->db->Run('DELETE FROM media WHERE id = ?', [$id]);
    }

    /** @return array{count: int, bytes: int} */
    public function Totals(): array
    {
        $row = $this->db->One('SELECT COUNT(*) AS c, COALESCE(SUM(size), 0) AS b FROM media');
        return ['count' => (int)$row['c'], 'bytes' => (int)$row['b']];
    }
}
