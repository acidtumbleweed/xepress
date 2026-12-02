<?php

namespace Xepress\View;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Repository\ArticleRepository;

/**
 * Shapes database rows into what templates use: URLs, readable dates, reading time, status labels.
 */
final class Present
{
    public static function Article(array $row, Request $request): array
    {
        $scheduled = $row['status'] === ArticleRepository::PUBLISHED && $row['published_at'] > Clock::Now();
        $state = $row['status'] === ArticleRepository::DRAFT ? 'draft' : ($scheduled ? 'scheduled' : 'published');

        return [
            'id' => (int)$row['id'],
            'slug' => $row['slug'],
            'title' => $row['title'],
            'excerpt' => $row['excerpt'],
            'body' => View::Html($row['body_html']),
            'author' => $row['author_name'] ?? '',
            'date' => Clock::Human($row['published_at'] ?? $row['updated_at']),
            'datetime' => str_replace(' ', 'T', $row['published_at'] ?? $row['updated_at']) . 'Z',
            'updated' => Clock::Human($row['updated_at']),
            'minutes' => max(1, (int)ceil($row['words'] / 200)),
            'words' => (int)$row['words'],
            'state' => $state,
            'url' => $request->Url('/article/' . rawurlencode($row['slug'])),
            'editUrl' => $request->Url('/admin/articles/' . $row['id'] . '/edit'),
        ];
    }

    /** @return array<int, array> */
    public static function Articles(array $rows, Request $request): array
    {
        return array_map(fn(array $row) => self::Article($row, $request), $rows);
    }

    /**
     * What a pagination component needs: current/total pages, previous/next URLs.
     */
    public static function Pagination(int $page, int $total, int $perPage, string $url): array
    {
        $pages = max(1, (int)ceil($total / max(1, $perPage)));
        $link = fn(int $n) => $n === 1 ? $url : $url . (str_contains($url, '?') ? '&' : '?') . "page=$n";
        return [
            'current' => $page,
            'total' => $pages,
            'prev' => $page > 1 ? $link($page - 1) : null,
            'next' => $page < $pages ? $link($page + 1) : null,
        ];
    }
}
