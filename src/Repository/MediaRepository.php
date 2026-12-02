<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

final class MediaRepository
{
    public function __construct(private readonly Database $db) {}

    public function Add(string $path, string $originalName, string $mime, int $size, ?int $width, ?int $height): int
    {
        return $this->db->Insert('INSERT INTO media (path, original_name, mime, size, width, height, alt, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$path, $originalName, $mime, $size, $width, $height, pathinfo($originalName, PATHINFO_FILENAME), Clock::Now()]);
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
