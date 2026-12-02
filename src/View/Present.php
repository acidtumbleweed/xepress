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
            'cover' => ($row['cover_path'] ?? null) === null ? null : [
                'id' => (int)$row['cover_id'],
                'url' => self::UploadUrl($row['cover_path'], $request),
                'alt' => $row['cover_alt'] ?? '',
                'width' => $row['cover_width'],
                'height' => $row['cover_height'],
            ],
        ];
    }

    /** A media library item for templates and the editor's picker. */
    public static function Media(array $row, Request $request): array
    {
        $image = str_starts_with($row['mime'], 'image/');
        return [
            'id' => (int)$row['id'],
            'url' => self::UploadUrl($row['path'], $request),
            'name' => $row['original_name'],
            'alt' => $row['alt'],
            'mime' => $row['mime'],
            'type' => strtoupper(pathinfo($row['path'], PATHINFO_EXTENSION)),
            'isImage' => $image,
            'size' => \Xepress\Content\MediaStore::Bytes((int)$row['size']),
            'dimensions' => $image && $row['width'] ? "{$row['width']} × {$row['height']}" : '',
            'width' => $row['width'] === null ? null : (int)$row['width'],
            'height' => $row['height'] === null ? null : (int)$row['height'],
            'date' => Clock::Human($row['created_at']),
            'bytes' => (int)$row['size'],
            'created' => $row['created_at'],
            'folder' => isset($row['folder_id']) ? (int)$row['folder_id'] : null,
            'deleteUrl' => $request->Url('/admin/media/' . $row['id'] . '/delete'),
            'updateUrl' => $request->Url('/admin/media/' . $row['id']),
        ];
    }

    public static function UploadUrl(string $path, Request $request): string
    {
        return $request->assetBase . '/uploads/' . implode('/', array_map('rawurlencode', explode('/', $path)));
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

    /** A page for templates: {content[...]}, plus an article-shaped version for themes without a page template. */
    public static function Page(array $row, Request $request, bool $front = false): array
    {
        $url = $front ? $request->Url('/') : $request->Url('/' . rawurlencode($row['slug']));
        $body = View::Html($row['body_html']);
        $hasBody = trim(strip_tags($row['body_html'], '<img><iframe><video><audio><table><hr>')) !== '';
        $date = Clock::Human($row['updated_at']);
        $datetime = str_replace(' ', 'T', $row['updated_at']) . 'Z';
        $editUrl = $request->Url('/admin/pages/' . $row['id'] . '/edit');
        $words = \Xepress\Content\Html::Words($row['body_html']);
        return [
            'id' => (int)$row['id'],
            'slug' => $row['slug'],
            'title' => $row['title'],
            'description' => $row['description'],
            'kind' => $row['kind'],
            'feed' => $row['kind'] === \Xepress\Repository\PageRepository::FEED,
            'body' => $body,
            'hasBody' => $hasBody,
            'url' => $url,
            'front' => $front,
            'editUrl' => $editUrl,
            'updated' => $date,
            'article' => [
                'id' => (int)$row['id'], 'slug' => $row['slug'], 'title' => $row['title'], 'excerpt' => $row['description'],
                'body' => $body, 'author' => '', 'date' => $date, 'datetime' => $datetime, 'updated' => $date,
                'minutes' => max(1, (int)ceil($words / 200)), 'words' => $words, 'state' => 'published', 'url' => $url,
                'editUrl' => $editUrl, 'cover' => null,
            ],
        ];
    }
}
