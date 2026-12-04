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
        $state = match ($row['status']) { ArticleRepository::DRAFT => 'draft', ArticleRepository::PENDING => 'pending', default => $scheduled ? 'scheduled' : 'published' };

        return [
            'id' => (int)$row['id'],
            'slug' => $row['slug'],
            'title' => $row['title'],
            'excerpt' => $row['excerpt'],
            'body' => View::Html($row['body_html']),
            'author' => $row['author_name'] ?? '',
            // Their page at /author/<slug> (every active writer of a published article has one).
            'authorUrl' => ($row['author_slug'] ?? '') !== '' && ($row['author_status'] ?? 'active') === 'active'
                ? self::AuthorUrl($row['author_slug'], $request) : '',
            'comments' => (int)($row['comment_count'] ?? 0),
            'commentsUrl' => $request->Url('/article/' . rawurlencode($row['slug'])) . '#comments',
            'date' => Clock::Human($row['published_at'] ?? $row['updated_at']),
            'datetime' => str_replace(' ', 'T', $row['published_at'] ?? $row['updated_at']) . 'Z',
            'updated' => Clock::Human($row['updated_at']),
            'minutes' => max(1, (int)ceil($row['words'] / 200)),
            'words' => (int)$row['words'],
            'state' => $state,
            'url' => $request->Url('/article/' . rawurlencode($row['slug'])),
            'editUrl' => $request->Url('/admin/articles/' . $row['id'] . '/edit'),
            'category' => ($row['category_slug'] ?? null) === null ? null : [
                'name' => $row['category_name'],
                'slug' => $row['category_slug'],
                'url' => self::CategoryUrl($row['category_slug'], $request),
            ],
            'cover' => ($row['cover_path'] ?? null) === null ? null : [
                'id' => (int)$row['cover_id'],
                'url' => self::UploadUrl($row['cover_path'], $request),
                ...self::Sizes($row['cover_path'], $row['cover_variants'] ?? null, isset($row['cover_width']) ? (int)$row['cover_width'] : null, $request),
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
            'owner' => isset($row['uploaded_by']) ? (int)$row['uploaded_by'] : null,
            ...self::Sizes($row['path'], $row['variants'] ?? null, $row['width'] === null ? null : (int)$row['width'], $request),
            'deleteUrl' => $request->Url('/admin/media/' . $row['id'] . '/delete'),
            'updateUrl' => $request->Url('/admin/media/' . $row['id']),
        ];
    }

    public static function AuthorUrl(string $slug, Request $request): string
    {
        return $request->Url('/author/' . rawurlencode($slug));
    }

    /**
     * A person's author page, shaped like a feed page ({content[...]}) so every theme's page template draws it: their
     * name as the title, their picture, bio and website as the text, then their articles. `author` says whose it is.
     */
    public static function Author(array $user, int $articles, Request $request): array
    {
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES);
        $avatar = (string)(\Xepress\Controller\AccountController::AvatarUrl($user, $request) ?? '');
        $website = trim((string)($user['website'] ?? ''));
        $website = $website !== '' && \Xepress\Theme\Fields::SafeUrl($website) && preg_match('#^https?://#i', $website) ? $website : '';
        $bio = trim((string)($user['bio'] ?? ''));
        $html = '<div class="author-profile">';
        if ($avatar !== '')
            $html .= '<img class="author-avatar" src="' . $e($avatar) . '" alt="" width="96" height="96">';
        if ($bio !== '')
            $html .= '<div class="author-bio">' . \Xepress\Controller\CommentsController::BodyHtml($bio) . '</div>';
        if ($website !== '')
            $html .= '<p class="author-website"><a href="' . $e($website) . '" rel="me noopener">' . $e(preg_replace('#^https?://(www\.)?#i', '', rtrim($website, '/'))) . '</a></p>';
        $html .= '</div>';
        $content = self::Page([
            'id' => 0, 'slug' => $user['slug'], 'title' => $user['name'], 'description' => mb_substr(preg_replace('/\s+/u', ' ', $bio), 0, 300),
            'kind' => \Xepress\Repository\PageRepository::FEED, 'body_html' => $html, 'updated_at' => Clock::Now(),
        ], $request);
        $content['url'] = $content['article']['url'] = self::AuthorUrl($user['slug'], $request);
        $content['editUrl'] = $content['article']['editUrl'] = $request->Url('/admin/users/' . $user['id']);
        $content['isAuthor'] = true;
        $content['author'] = [
            'name' => $user['name'], 'slug' => $user['slug'], 'url' => $content['url'], 'avatar' => $avatar, 'bio' => $bio,
            'website' => $website, 'articles' => $articles,
        ];
        return $content;
    }

    public static function CategoryUrl(string $slug, Request $request): string
    {
        return $request->Url('/category/' . rawurlencode($slug));
    }

    /**
     * A category's page, shaped like a feed page ({content[...]}) so every theme's page template draws it: the title,
     * the description, its sub-categories as links, then its articles. `category` says what it is.
     */
    public static function Category(array $category, array $children, ?array $parent, Request $request): array
    {
        $html = '';
        if ($children !== [])
        {
            $html .= '<ul class="category-children">';
            foreach ($children as $child)
                $html .= '<li><a href="' . htmlspecialchars(self::CategoryUrl($child['slug'], $request), ENT_QUOTES) . '">'
                    . htmlspecialchars($child['name'], ENT_QUOTES) . '</a></li>';
            $html .= '</ul>';
        }
        $content = self::Page([
            'id' => 0, 'slug' => $category['slug'], 'title' => $category['name'], 'description' => $category['description'],
            'kind' => \Xepress\Repository\PageRepository::FEED, 'body_html' => $html, 'updated_at' => Clock::Now(),
        ], $request);
        $content['url'] = $content['article']['url'] = self::CategoryUrl($category['slug'], $request);
        $content['editUrl'] = $content['article']['editUrl'] = $request->Url('/admin/articles/categories');
        $content['isCategory'] = true;
        $content['category'] = ['name' => $category['name'], 'slug' => $category['slug'], 'url' => $content['url']];
        $content['parentName'] = $parent['name'] ?? '';
        $content['parentUrl'] = $parent === null ? '' : self::CategoryUrl($parent['slug'], $request);
        return $content;
    }

    /**
     * An image's smaller copies for templates: `thumb` (small: lists, cards) and `medium` (pages) URLs (the original's
     * when it has none), `srcset` ("… 480w, … 1600w, … <width>w"; '' without copies) and `sizes`.
     */
    public static function Sizes(string $path, ?string $variants, ?int $width, Request $request): array
    {
        $url = self::UploadUrl($path, $request);
        $list = json_decode((string)$variants, true);
        $list = is_array($list) ? $list : [];
        $set = [];
        foreach ($list as $variant)
            if (is_array($variant) && is_string($variant['path'] ?? null) && (int)($variant['width'] ?? 0) > 0)
                $set[(int)$variant['width']] = self::UploadUrl($variant['path'], $request) . ' ' . (int)$variant['width'] . 'w';
        if ($set !== [] && $width)
            $set[$width] = "$url {$width}w";
        ksort($set);
        return [
            'thumb' => isset($list['thumb']['path']) ? self::UploadUrl($list['thumb']['path'], $request) : $url,
            'medium' => isset($list['medium']['path']) ? self::UploadUrl($list['medium']['path'], $request) : $url,
            'srcset' => implode(', ', $set),
            'sizes' => $set === [] ? '' : '(max-width: 900px) 100vw, 900px',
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
            'isCategory' => false,
            'isAuthor' => false,
            'author' => null,
            'category' => null,
            'parentName' => '',
            'parentUrl' => '',
            'article' => [
                'id' => (int)$row['id'], 'slug' => $row['slug'], 'title' => $row['title'], 'excerpt' => $row['description'],
                'body' => $body, 'author' => '', 'authorUrl' => '', 'comments' => 0, 'commentsUrl' => '', 'date' => $date, 'datetime' => $datetime, 'updated' => $date,
                'minutes' => max(1, (int)ceil($words / 200)), 'words' => $words, 'state' => 'published', 'url' => $url,
                'editUrl' => $editUrl, 'cover' => null, 'category' => null,
            ],
        ];
    }
}
