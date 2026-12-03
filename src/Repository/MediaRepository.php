<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

final class MediaRepository
{
    public function __construct(private readonly Database $db) {}

    public function Add(string $path, string $originalName, string $mime, int $size, ?int $width, ?int $height, ?int $folder = null, ?int $uploadedBy = null, ?string $variants = null): int
    {
        return $this->db->Insert('INSERT INTO media (path, original_name, mime, size, width, height, alt, created_at, folder_id, uploaded_by, variants) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$path, $originalName, $mime, $size, $width, $height, pathinfo($originalName, PATHINFO_FILENAME), Clock::Now(), $folder, $uploadedBy, $variants]);
    }

    /** An image's smaller copies (JSON, see Images::Variants; null = none). */
    public function SetVariants(int $id, ?string $variants): void
    {
        $this->db->Run('UPDATE media SET variants = ? WHERE id = ?', [$variants, $id]);
    }

    /** After optimising: the file's new path, type, size and dimensions (and copies). */
    public function Replace(int $id, string $path, string $mime, int $size, ?int $width, ?int $height, ?string $variants): void
    {
        $this->db->Run('UPDATE media SET path = ?, mime = ?, size = ?, width = ?, height = ?, variants = ? WHERE id = ?', [$path, $mime, $size, $width, $height, $variants, $id]);
    }

    /**
     * A file got a new name (optimised into another format): links to it in articles, pages and settings (a theme's
     * CSS, layout HTML) follow. Paths are made of [a-z0-9-/.], so the stored HTML has them as they are.
     */
    public function RewriteReferences(string $old, string $new): void
    {
        foreach (['articles' => 'body_html', 'pages' => 'body_html', 'settings' => 'value'] as $table => $column)
            $this->db->Run("UPDATE $table SET $column = REPLACE($column, ?, ?) WHERE $column LIKE ?", ["/uploads/$old", "/uploads/$new", '%/uploads/' . $old . '%']);
    }

    /** Images (not in the bin) without smaller copies, for "media thumbnails". @return array<int, array> */
    public function WithoutVariants(): array
    {
        return $this->db->All("SELECT * FROM media WHERE deleted_at IS NULL AND variants IS NULL AND mime IN ('image/jpeg', 'image/png', 'image/webp', 'image/gif') ORDER BY id");
    }

    /** Live images whose path is one of $paths: path => row (for srcset in pages). @return array<string, array> */
    public function ByPaths(array $paths): array
    {
        if ($paths === [])
            return [];
        $rows = $this->db->All('SELECT path, width, height, variants FROM media WHERE deleted_at IS NULL AND variants IS NOT NULL AND path IN (' . implode(', ', array_fill(0, count($paths), '?')) . ')', array_values($paths));
        return array_column($rows, null, 'path');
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
        $where[] = 'deleted_at IS NULL';
        return $this->db->All('SELECT * FROM media WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC, id DESC', $params);
    }

    /** Files them into a folder (null = the top). Returns how many moved. */
    public function MoveTo(array $ids, ?int $folder): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
        if ($ids === [])
            return 0;
        return $this->db->Run('UPDATE media SET folder_id = ? WHERE deleted_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', [$folder, ...$ids]);
    }

    /** A file, in the library or in the bin (its address works either way). */
    public function Find(int $id): ?array
    {
        return $this->db->One('SELECT * FROM media WHERE id = ?', [$id]);
    }

    /** A file in the library (not in the bin). */
    public function FindLive(int $id): ?array
    {
        return $this->db->One('SELECT * FROM media WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    /** @return array<int, array> Newest first, optionally only images. */
    public function All(bool $imagesOnly = false): array
    {
        return $this->db->All('SELECT * FROM media WHERE deleted_at IS NULL' . ($imagesOnly ? " AND mime LIKE 'image/%'" : '') . ' ORDER BY created_at DESC, id DESC');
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

    /** Removes the row for good (the caller removes the file). */
    public function Delete(int $id): void
    {
        $this->db->Run('DELETE FROM media WHERE id = ?', [$id]);
    }

    /** @return array{count: int, bytes: int} files in the library (not the bin) */
    public function Totals(): array
    {
        $row = $this->db->One('SELECT COUNT(*) AS c, COALESCE(SUM(size), 0) AS b FROM media WHERE deleted_at IS NULL');
        return ['count' => (int)$row['c'], 'bytes' => (int)$row['b']];
    }

    // region Recycle bin

    /** Puts files in the bin. Returns how many went. */
    public function Bin(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
        if ($ids === [])
            return 0;
        return $this->db->Run('UPDATE media SET deleted_at = ? WHERE deleted_at IS NULL AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', [Clock::Now(), ...$ids]);
    }

    /**
     * Binned files directly in a place in the bin: null = the bin's top (files whose folder is in the library or the
     * top of it), else a binned folder.
     *
     * @param int[] $binnedFolders every folder in the bin
     */
    public function BinnedIn(?int $folder, array $binnedFolders): array
    {
        if ($folder !== null)
            return $this->db->All('SELECT * FROM media WHERE deleted_at IS NOT NULL AND folder_id = ? ORDER BY deleted_at DESC, id DESC', [$folder]);
        $rows = $this->db->All('SELECT * FROM media WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC, id DESC');
        return array_values(array_filter($rows, fn(array $r) => $r['folder_id'] === null || !in_array((int)$r['folder_id'], $binnedFolders, true)));
    }

    /** Takes a file out of the bin, into $folder (null = the top). */
    public function Restore(int $id, ?int $folder): void
    {
        $this->db->Run('UPDATE media SET deleted_at = NULL, folder_id = ? WHERE id = ?', [$folder, $id]);
    }

    /** @return array<int, array> every file in these folders, binned or not (for purging them) */
    public function InFolders(array $folders): array
    {
        if ($folders === [])
            return [];
        return $this->db->All('SELECT * FROM media WHERE folder_id IN (' . implode(',', array_fill(0, count($folders), '?')) . ')', array_values($folders));
    }

    /** @return array<int, array> every file in the bin */
    public function AllBinned(): array
    {
        return $this->db->All('SELECT * FROM media WHERE deleted_at IS NOT NULL');
    }

    /** @return array{count: int, bytes: int} files in the bin */
    public function BinTotals(): array
    {
        $row = $this->db->One('SELECT COUNT(*) AS c, COALESCE(SUM(size), 0) AS b FROM media WHERE deleted_at IS NOT NULL');
        return ['count' => (int)$row['c'], 'bytes' => (int)$row['b']];
    }

    // endregion
}
