<?php

namespace Xepress\Controller;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Repository\PageRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Roles;
use Xepress\Security\Session;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * Articles in the admin, and site settings. Who may do what to an article (Roles):
 *   - contributors write their own drafts and send them for review (status pending); they can change them until
 *     they're published, and withdraw them (back to draft);
 *   - authors also publish, unpublish and delete their own;
 *   - editors and up do anything to anyone's, and review what's waiting.
 */
final class AdminController
{
    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly SettingsRepository $settings,
        private readonly UserRepository $users,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly MediaRepository $media,
        private readonly ?CategoryRepository $categories = null,
        private readonly ?PageRepository $pages = null,
    ) {}

    // region Articles

    /** The articles, optionally only one category's (?category=<id>, or "none"). */
    /** Views per article for the list (set by App; shown to people who may see analytics). */
    public ?\Xepress\Analytics\Analytics $analytics = null;

    public function Dashboard(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $filter = $request->Query('category');
        $all = Roles::Scope($this->auth->User()['role'] ?? null, 'articles.read') === Roles::EVERY;
        $me = (int)$this->auth->User()['id'];
        $rows = $this->articles->All();
        if (!$all)
            $rows = array_values(array_filter($rows, fn(array $r) => (int)$r['author_id'] === $me));
        $waiting = $request->Query('status') === 'pending';
        if ($waiting)
            $rows = array_values(array_filter($rows, fn(array $r) => $r['status'] === ArticleRepository::PENDING));
        if ($filter === 'none')
            $rows = array_values(array_filter($rows, fn(array $r) => $r['category_id'] === null));
        elseif (ctype_digit($filter) && $this->categories?->Find((int)$filter) !== null)
        {
            $family = $this->categories->Family((int)$filter);
            $rows = array_values(array_filter($rows, fn(array $r) => in_array((int)$r['category_id'], $family, true)));
        }
        else
            $filter = '';
        $filters = [['value' => '', 'label' => 'Every category', 'selected' => $filter === '']];
        foreach ($this->categories?->Options() ?? [] as $option)
            $filters[] = ['value' => (string)$option['id'], 'label' => $option['label'], 'selected' => (string)$option['id'] === $filter];
        if (count($filters) > 1)
            $filters[] = ['value' => 'none', 'label' => 'No category', 'selected' => $filter === 'none'];
        return $this->view->Render('admin/dashboard', [
            'articles' => $this->WithViews(Present::Articles($rows, $request)),
            'counts' => $this->articles->Counts($all ? null : $me),
            'mineOnly' => !$all,
            'canWrite' => $this->auth->Can('articles.create'),
            'waiting' => $waiting,
            'pendingUrl' => $request->Url('/admin') . '?status=pending',
            'filters' => count($filters) > 1 ? $filters : [],
            'filtered' => $filter !== '',
            'tabs' => $this->auth->Can('categories') ? self::Tabs($request) : [],
            'tabCurrent' => $request->Url('/admin'),
        ]);
    }

    /** Articles | Categories */
    public static function Tabs(Request $request): array
    {
        return [
            ['text' => 'Articles', 'url' => $request->Url('/admin')],
            ['text' => 'Categories', 'url' => $request->Url('/admin/articles/categories')],
        ];
    }

    public function NewArticle(Request $request): Response
    {
        return $this->Guard($request) ?? $this->Editor($request, null, [
            'title' => '', 'slug' => '', 'excerpt' => '', 'body' => '', 'status' => ArticleRepository::DRAFT, 'published_at' => '', 'cover_id' => '',
            'category_id' => $request->Query('category'), 'visibility' => '', 'comments_open' => true, 'opened_at' => '',
        ]);
    }

    public function EditArticle(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $row = $this->articles->Find($id);
        if ($row === null)
            return $this->NotFound($request);
        if (!$this->CanEdit($row))
            return $this->NotYours($request, $row);

        return $this->Editor($request, $row, [
            'title' => $row['title'],
            'slug' => $row['slug'],
            'excerpt' => $row['excerpt'],
            'body' => $row['body_html'],
            'cover_id' => $row['cover_id'] === null ? '' : (string)$row['cover_id'],
            'status' => $row['status'],
            'published_at' => Clock::ToInput($row['published_at']),
            'category_id' => $row['category_id'] === null ? '' : (string)$row['category_id'],
            'visibility' => (string)($row['visibility'] ?? ''),
            'comments_open' => !(int)($row['comments_closed'] ?? 0),
            'opened_at' => (string)$row['updated_at'],
        ]);
    }

    public function Save(Request $request, ?int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $row = $id === null ? null : $this->articles->Find($id);
        if ($id !== null && $row === null)
            return $this->NotFound($request);
        if ($row !== null && !$this->CanEdit($row))
            return $this->NotYours($request, $row);
        if ($row === null && !$this->auth->Can('articles.create'))
            return Response::Text('Your role can\'t write articles.', 403);

        $form = [
            'title' => $request->Input('title'),
            'slug' => $request->Input('slug'),
            'excerpt' => $request->Input('excerpt'),
            'body' => str_replace("\r\n", "\n", (string)($request->post['body'] ?? '')),
            'status' => $this->NewStatus($request->Input('action'), $row),
            'published_at' => $request->Input('published_at'),
            'cover_id' => $request->Input('cover_id'),
            'category_id' => $request->Input('category_id'),
            'visibility' => (string)(\Xepress\Security\Visibility::Clean($request->Input('visibility')) ?? ''),
            // The editor always sends comments_shown; without it (an older form) the article keeps its setting.
            'comments_open' => $request->Input('comments_shown') === '1' ? $request->Input('comments_open') === '1' : !(int)($row['comments_closed'] ?? 0),
        ];

        $errors = [];
        if ($form['title'] === '')
            $errors[] = 'Give the article a title.';
        if (mb_strlen($form['title']) > 255)
            $errors[] = 'Keep the title under 255 characters.';
        $publishedAt = $form['published_at'] === '' ? null : Clock::FromInput($form['published_at']);
        if ($form['published_at'] !== '' && $publishedAt === null)
            $errors[] = 'The publish date isn\'t a valid date and time.';
        $cover = ctype_digit($form['cover_id']) ? $this->media->FindLive((int)$form['cover_id']) : null;
        if ($form['cover_id'] !== '' && $form['cover_id'] === (string)($row['cover_id'] ?? ''))
            $cover ??= $this->media->Find((int)$form['cover_id']);   // a cover since moved to the recycle bin stays
        if ($form['cover_id'] !== '' && ($cover === null || !str_starts_with($cover['mime'], 'image/')))
            $errors[] = 'The cover image no longer exists. Choose another one.';
        $category = ctype_digit($form['category_id']) ? $this->categories?->Find((int)$form['category_id']) : null;
        if ($form['category_id'] !== '' && $form['category_id'] !== '0' && $category === null)
            $errors[] = 'That category doesn\'t exist anymore. Choose another one.';
        // Saved in another window (or tab) since this editor opened it: say so instead of quietly replacing that
        // version. The form then carries the newer time, so saving again is a deliberate choice.
        $form['opened_at'] = $request->Input('opened_at');
        if ($row !== null && $form['opened_at'] !== '' && $form['opened_at'] !== (string)$row['updated_at'])
        {
            $errors[] = 'This article was saved somewhere else (another window or tab) after you opened it here, at ' . Clock::Human($row['updated_at'])
                . '. Save again to replace that version with yours, or use “View as saved” to look at it first.';
            $form['opened_at'] = (string)$row['updated_at'];
        }
        if ($errors !== [])
            return $this->Editor($request, $row, $form, $errors);

        $id = $this->articles->Save($id, ['published_at' => $publishedAt, 'cover_id' => $cover === null ? null : (int)$cover['id'],
            'category_id' => $category === null ? null : $category['id'], 'comments_closed' => !$form['comments_open']] + $form, (int)$this->auth->User()['id']);
        $saved = $this->articles->Find($id);
        // Other windows showing it reload; editors of it say it changed (public/assets/windows.js, admin.js).
        $this->session->Set('_xp_saved', ['kind' => 'article', 'id' => $id, 'urls' => array_values(array_unique(array_map(
            fn(string $url) => (string)parse_url($url, PHP_URL_PATH), [$request->Url('/article/' . rawurlencode($saved['slug'])), $request->Url("/admin/articles/$id/preview")])))]);

        $this->session->Flash('success', match (true)
        {
            $form['status'] === ArticleRepository::PENDING => $row !== null && $row['status'] === ArticleRepository::PENDING ? 'Saved. It\'s still waiting for review.' : 'Sent for review. An editor will publish it or send it back.',
            $form['status'] === ArticleRepository::DRAFT => $row !== null && $row['status'] !== ArticleRepository::DRAFT ? 'Back to draft.' : 'Draft saved.',
            $saved['published_at'] > Clock::Now() => 'Scheduled for ' . Clock::Human($saved['published_at']) . '.',
            default => 'Published.',
        });
        return Response::Redirect($request->Url("/admin/articles/$id/edit"));
    }

    /** Draws previews with the site's theme (set by App). */
    public ?SiteController $site = null;

    /**
     * POST /admin/articles/preview and /admin/articles/{id}/preview: the editor's form as the site would show it,
     * without saving anything (the editor's Preview opens it in another tab). GET /admin/articles/{id}/preview: the
     * article as it's saved (a draft, one waiting for review, or a scheduled one).
     */
    public function Preview(Request $request, ?int $id): Response
    {
        $post = $request->method === 'POST';
        if ($guard = $this->Guard($request, $post))
            return $guard;
        $row = $id === null ? null : $this->articles->Find($id);
        if ($id !== null && ($row === null || !$this->May('read', $row)))
            return $this->NotFound($request);
        if ($row === null && !$this->auth->Can('articles.create'))
            return Response::Text('Your role can\'t write articles.', 403);
        if ($this->site === null)
            return $this->NotFound($request);

        $user = $this->auth->User();
        $now = Clock::Now();
        $row ??= ['id' => 0, 'slug' => 'preview', 'status' => ArticleRepository::DRAFT, 'published_at' => null, 'created_at' => $now,
            'updated_at' => $now, 'author_id' => $user['id'] ?? null, 'author_name' => $user['name'] ?? '', 'author_slug' => $user['slug'] ?? '',
            'author_status' => 'active', 'comments_closed' => 0, 'cover_id' => null, 'category_id' => null, 'excerpt' => '', 'title' => '', 'body_html' => '', 'words' => 0];
        $editUrl = $row['id'] ? $request->Url("/admin/articles/{$row['id']}/edit") : $request->Url('/admin/articles/new');
        if (!$post)
        {
            $note = match (true) {
                $row['status'] === ArticleRepository::DRAFT => 'This is a draft: only people who can edit it see it.',
                $row['status'] === ArticleRepository::PENDING => 'This is waiting for review: only people who can edit it see it.',
                $row['published_at'] > $now => 'This is scheduled for ' . Clock::Human($row['published_at']) . '.',
                default => 'This is how it\'s published.',
            };
            return $this->site->PreviewArticle($request, $row, $note, $this->CanEdit($row) ? $editUrl : '');
        }

        $body = (new \Xepress\Content\Html())->Clean(str_replace("\r\n", "\n", (string)($request->post['body'] ?? '')));
        $row = ['title' => $request->Input('title') !== '' ? $request->Input('title') : 'Untitled', 'body_html' => $body,
            'words' => \Xepress\Content\Html::Words($body), 'updated_at' => $now] + $row;
        $row['excerpt'] = $request->Input('excerpt') !== '' ? $request->Input('excerpt') : \Xepress\Content\Html::Excerpt($body);
        if (($at = Clock::FromInput($request->Input('published_at'))) !== null)
            $row['published_at'] = $at;
        $cover = ctype_digit($request->Input('cover_id')) ? $this->media->Find((int)$request->Input('cover_id')) : null;
        $cover = $cover !== null && str_starts_with($cover['mime'], 'image/') ? $cover : null;
        $row = ['cover_id' => $cover['id'] ?? null, 'cover_path' => $cover['path'] ?? null, 'cover_alt' => $cover['alt'] ?? null,
            'cover_width' => $cover['width'] ?? null, 'cover_height' => $cover['height'] ?? null, 'cover_variants' => $cover['variants'] ?? null] + $row;
        $category = ctype_digit($request->Input('category_id')) ? $this->categories?->Find((int)$request->Input('category_id')) : null;
        $row = ['category_id' => $category['id'] ?? null, 'category_slug' => $category['slug'] ?? null, 'category_name' => $category['name'] ?? null] + $row;
        return $this->site->PreviewArticle($request, $row, 'Your changes, not saved yet: close this tab to go back to editing.', '');
    }

    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $row = $this->articles->Find($id);
        if ($row !== null && !$this->CanDelete($row))
            return $this->NotYours($request, $row);
        if ($row !== null && $this->articles->Delete($id))
            $this->session->Flash('success', "Deleted “{$row['title']}”.");
        return Response::Redirect($request->Url('/admin'));
    }

    // region Who may

    private function Mine(array $row): bool
    {
        return (int)$row['author_id'] === (int)$this->auth->User()['id'];
    }

    /** The role's scope for an article: everyone's, or their own (Roles::MATRIX articles). */
    private function May(string $action, array $row): bool
    {
        return Roles::Allows($this->auth->User(), 'articles', $action, $row['author_id'] === null ? null : (int)$row['author_id']);
    }

    /**
     * Whether this person may change an article: within their `update` scope, and a published one only if they may
     * also publish it (a contributor's own article is theirs until it's published).
     */
    private function CanEdit(array $row): bool
    {
        if (!$this->May('update', $row))
            return false;
        return $row['status'] !== ArticleRepository::PUBLISHED || $this->May('publish', $row);
    }

    /** Within their `delete` scope; a published or waiting one only if they may publish it (else drafts only). */
    private function CanDelete(array $row): bool
    {
        return $this->May('delete', $row) && ($row['status'] === ArticleRepository::DRAFT || $this->May('publish', $row));
    }

    /**
     * The status a save leads to. publish: published (or pending, for someone who can't publish); submit: pending;
     * save: as it was (a contributor's published one can't be reached here); unpublish/withdraw: draft; draft: draft.
     */
    private function NewStatus(string $action, ?array $row): string
    {
        $canPublish = $this->May('publish', $row ?? ['author_id' => $this->auth->User()['id']]);
        $current = $row['status'] ?? ArticleRepository::DRAFT;
        return match ($action)
        {
            'publish' => $canPublish ? ArticleRepository::PUBLISHED : ArticleRepository::PENDING,
            'submit' => $current === ArticleRepository::PUBLISHED && $canPublish ? ArticleRepository::PUBLISHED : ArticleRepository::PENDING,
            'save' => $current === ArticleRepository::PUBLISHED && !$canPublish ? ArticleRepository::PENDING : $current,
            default => ArticleRepository::DRAFT,
        };
    }

    private function NotYours(Request $request, array $row): Response
    {
        $this->session->Flash('warning', $this->Mine($row)
            ? "Your role can't change “{$row['title']}” now that it's published. Ask an editor."
            : "“{$row['title']}” isn't yours: your role can only change your own articles.");
        return Response::Redirect($request->Url('/admin'));
    }

    // endregion

    private function Editor(Request $request, ?array $row, array $form, array $errors = []): Response
    {
        $article = $row === null ? null : Present::Article($row, $request);
        $cover = ctype_digit((string)$form['cover_id']) ? $this->media->Find((int)$form['cover_id']) : null;
        return $this->view->Render('admin/editor', [
            'article' => $article,
            'form' => $form,
            'cover' => $cover === null ? null : Present::Media($cover, $request),
            'libraryUrl' => $request->Url('/admin/media') . '?format=json',
            'uploadUrl' => $request->Url('/admin/media') . '?format=json',
            'errors' => $errors,
            'action' => $request->Url($row === null ? '/admin/articles' : '/admin/articles/' . $row['id']),
            'previewAction' => $request->Url($row === null ? '/admin/articles/preview' : '/admin/articles/' . $row['id'] . '/preview'),
            // The saved article: on the site once it's out, else drawn like the site would (a draft, waiting, scheduled).
            'viewUrl' => $row === null ? null : ($row['status'] === ArticleRepository::PUBLISHED && $row['published_at'] <= Clock::Now()
                ? $request->Url('/article/' . rawurlencode($row['slug'])) : $request->Url('/admin/articles/' . $row['id'] . '/preview')),
            'viewLabel' => $row === null ? '' : ($row['status'] === ArticleRepository::PUBLISHED && $row['published_at'] <= Clock::Now() ? 'View on the site' : 'View as saved'),
            'deleteAction' => $row === null || !$this->CanDelete($row) ? null : $request->Url('/admin/articles/' . $row['id'] . '/delete'),
            'canPublish' => $this->May('publish', $row ?? ['author_id' => $this->auth->User()['id']]),
            'reviewing' => $row !== null && $row['status'] === ArticleRepository::PENDING && $this->May('publish', $row) && !$this->Mine($row),
            'writer' => $row === null || $this->Mine($row) ? null : ($row['author_name'] ?? 'someone whose account was deleted'),
            'canCategories' => $this->auth->Can('categories'),
            'categories' => PagesController::CategoryChoices($this->categories, (int)($form['category_id'] ?? 0), 'None'),
            'categoriesUrl' => $request->Url('/admin/articles/categories'),
            'visibilityChoices' => \Xepress\Security\Visibility::Choices($form['visibility'] ?? '', 'its category (or the site\'s setting)'),
            'commentsOn' => $this->settings->Get('comments') === 'on',
            'statuses' => [['value' => 'draft', 'text' => 'Draft'], ['value' => 'published', 'text' => 'Published']],
            'item' => $row === null ? '' : 'article:' . $row['id'],
            'saved' => self::TakeSaved($this->session, 'article', $row),
        ], $errors === [] ? 200 : 422);
    }

    /** The note a save left for the editor that opens next (its JSON for windows.js), once; '' when there's none. */
    public static function TakeSaved(\Xepress\Security\Session $session, string $kind, ?array $row): string
    {
        $saved = $session->Get('_xp_saved');
        if (!is_array($saved) || $row === null || $saved['kind'] !== $kind || (int)$saved['id'] !== (int)$row['id'])
            return '';
        $session->Remove('_xp_saved');
        return (string)json_encode($saved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // endregion

    // region Settings

    public function Settings(Request $request, array $errors = [], ?array $form = null): Response
    {
        $form ??= $this->settings->All();
        $form['registration'] = ($form['registration'] ?? 'open') === 'closed' ? 'closed' : 'open';
        return $this->Guard($request) ?? $this->view->Render('admin/settings', [
            'form' => $form,
            'visibilityChoices' => \Xepress\Security\Visibility::Choices(\Xepress\Security\Visibility::Clean($form['visibility'] ?? null) ?? 'public'),
            ...self::OptimiseChoices((string)$this->settings->Get('media.optimise')),
            'accountUrl' => $request->Url('/account'),
            'errors' => $errors,
            'action' => $request->Url('/admin/settings'),
            'contactPages' => array_merge([['value' => '', 'text' => 'None: no contact form', 'selected' => ($form['contact_page'] ?? '') === '']],
                array_map(fn(array $p) => ['value' => (string)$p['id'], 'text' => $p['title'], 'selected' => (string)$p['id'] === (string)($form['contact_page'] ?? '')], $this->pages?->Published() ?? [])),
            'messagesUrl' => $request->Url('/admin/messages'),
            'commentsUrl' => $request->Url('/admin/comments'),
            'moderationChoices' => array_map(fn(array $c) => $c + ['selected' => $c['value'] === ($form['comments_moderation'] ?? 'first')], [
                ['value' => 'none', 'text' => 'Nothing', 'help' => 'comments are shown at once.'],
                ['value' => 'first', 'text' => 'A person\'s first', 'help' => 'their first comment waits for approval; once one is shown, the rest are too.'],
                ['value' => 'all', 'text' => 'Every one', 'help' => 'each comment waits for approval.'],
            ]),
            'emailUrl' => $this->auth->Can('mail.templates') ? $request->Url('/admin/email') : null,
            'tabs' => EmailController::Tabs($request, $this->auth),
            'tabCurrent' => $request->Url('/admin/settings'),
        ], $errors === [] ? 200 : 422);
    }

    /** The "Images" box: optimise new uploads (setting media.optimise = Images::Options as JSON, '' = off). */
    private static function OptimiseChoices(string $saved): array
    {
        $values = json_decode($saved, true);
        $on = is_array($values);
        $values = \Xepress\Content\Images::Options(is_array($values) ? $values : ['format' => 'keep', 'quality' => 82, 'max' => 2560]);
        $formats = [['value' => 'keep', 'text' => 'Keep their format']];
        foreach (['jpeg' => 'JPEG', 'webp' => 'WebP (smallest)', 'png' => 'PNG'] as $format => $label)
            if (\Xepress\Content\Images::CanWrite($format))
                $formats[] = ['value' => $format, 'text' => "Turn them into $label"];
        $widths = [];
        foreach ([0 => 'Any width', 3840 => '3840 px (4K screens)', 2560 => '2560 px', 1920 => '1920 px (full HD)', 1600 => '1600 px', 1280 => '1280 px'] as $width => $label)
            $widths[] = ['value' => (string)$width, 'text' => $label, 'selected' => $values['max'] === $width];
        return [
            'optimiseOn' => $on,
            'optimiseFormats' => array_map(fn(array $f) => $f + ['selected' => $f['value'] === $values['format']], $formats),
            'optimiseQuality' => $values['quality'],
            'optimiseWidths' => $widths,
            'canOptimise' => \Xepress\Content\Images::CanRead('image/jpeg'),
        ];
    }

    public function SaveSettings(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;

        $form = [
            'title' => $request->Input('title'),
            'tagline' => $request->Input('tagline'),
            'per_page' => $request->Input('per_page'),
            'registration' => $request->Input('registration') === 'open' ? 'open' : 'closed',
            'contact_page' => ctype_digit($request->Input('contact_page')) ? $request->Input('contact_page') : '',
            'visibility' => \Xepress\Security\Visibility::Clean($request->Input('visibility')) ?? 'public',
            'comments' => $request->Input('comments') === 'on' ? 'on' : 'off',
            'comments_moderation' => in_array($request->Input('comments_moderation'), ['none', 'first', 'all'], true) ? $request->Input('comments_moderation') : 'first',
        ];
        $errors = [];
        if ($form['title'] === '')
            $errors[] = 'The site needs a title.';
        if (!ctype_digit($form['per_page']) || (int)$form['per_page'] < 1 || (int)$form['per_page'] > 100)
            $errors[] = 'Articles per page must be a number from 1 to 100.';

        if ($errors !== [])
            return $this->Settings($request, $errors, $form);

        $optimise = \Xepress\Content\Images::Options(['format' => $request->Input('optimise_format'), 'quality' => $request->Input('optimise_quality'), 'max' => $request->Input('optimise_max')]);
        $form['media.optimise'] = $request->Input('optimise_on') === '1' ? json_encode($optimise) : '';
        $this->settings->Save($form);
        $this->session->Flash('success', 'Settings saved.');
        return Response::Redirect($request->Url('/admin/settings'));
    }

    // endregion

    /**
     * Sends visitors who aren't signed in to the login page, and rejects POSTs without a valid CSRF token.
     */
    private function Guard(Request $request, bool $post = false): ?Response
    {
        if ($this->auth->User() === null)
            return Response::Redirect($request->Url('/admin/login'));
        if ($post && !$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        return null;
    }

    private function NotFound(Request $request): Response
    {
        $this->session->Flash('warning', 'That article doesn\'t exist anymore.');
        return Response::Redirect($request->Url('/admin'));
    }

    /** Adds `views` (the last 30 days, '' = not shown) to listed articles for people who may see analytics. */
    private function WithViews(array $articles): array
    {
        $views = $this->analytics !== null && $this->auth->Can('analytics')
            ? $this->analytics->ViewsByTarget('article', \Xepress\Analytics\Analytics::Since(30)) : null;
        foreach ($articles as &$a)
            $a['views'] = $views === null ? '' : number_format($views[(int)$a['id']] ?? 0) . ' ' . (($views[(int)$a['id']] ?? 0) === 1 ? 'view' : 'views') . ' in 30 days';
        return $articles;
    }
}
