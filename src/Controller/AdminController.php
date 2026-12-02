<?php

namespace Xepress\Controller;

use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\ArticleRepository;
use Xepress\Repository\CategoryRepository;
use Xepress\Repository\MediaRepository;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\Session;
use Xepress\View\Present;
use Xepress\View\View;

/**
 * The owner's area: sign in, write and publish articles, site settings.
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
    ) {}

    // region Signing in

    public function LoginForm(Request $request, string $error = '', string $email = ''): Response
    {
        if ($this->auth->User() !== null)
            return Response::Redirect($request->Url('/admin'));
        return $this->view->Render('admin/login', ['error' => $error, 'email' => $email, 'action' => $request->Url('/admin/login')], $error === '' ? 200 : 422);
    }

    public function Login(Request $request): Response
    {
        $email = $request->Input('email');
        if (!$this->csrf->Valid($request))
            return $this->LoginForm($request, 'Your session expired. Please try again.', $email);

        if (!$this->auth->Attempt($email, (string)($request->post['password'] ?? '')))
        {
            usleep(random_int(200_000, 400_000));   // slow down password guessing
            return $this->LoginForm($request, 'That email and password don\'t match.', $email);
        }
        return Response::Redirect($request->Url('/admin'));
    }

    public function Logout(Request $request): Response
    {
        if ($this->csrf->Valid($request))
            $this->auth->LogOut();
        return Response::Redirect($request->Url('/'));
    }

    // endregion

    // region Articles

    /** The articles, optionally only one category's (?category=<id>, or "none"). */
    public function Dashboard(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $filter = $request->Query('category');
        $rows = $this->articles->All();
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
            'articles' => Present::Articles($rows, $request),
            'counts' => $this->articles->Counts(),
            'filters' => count($filters) > 1 ? $filters : [],
            'filtered' => $filter !== '',
            'tabs' => self::Tabs($request),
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
            'category_id' => $request->Query('category'),
        ]);
    }

    public function EditArticle(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $row = $this->articles->Find($id);
        if ($row === null)
            return $this->NotFound($request);

        return $this->Editor($request, $row, [
            'title' => $row['title'],
            'slug' => $row['slug'],
            'excerpt' => $row['excerpt'],
            'body' => $row['body_html'],
            'cover_id' => $row['cover_id'] === null ? '' : (string)$row['cover_id'],
            'status' => $row['status'],
            'published_at' => Clock::ToInput($row['published_at']),
            'category_id' => $row['category_id'] === null ? '' : (string)$row['category_id'],
        ]);
    }

    public function Save(Request $request, ?int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $row = $id === null ? null : $this->articles->Find($id);
        if ($id !== null && $row === null)
            return $this->NotFound($request);

        $form = [
            'title' => $request->Input('title'),
            'slug' => $request->Input('slug'),
            'excerpt' => $request->Input('excerpt'),
            'body' => str_replace("\r\n", "\n", (string)($request->post['body'] ?? '')),
            'status' => $request->Input('action') === 'publish' || ($request->Input('action') === 'save' && $request->Input('status') === ArticleRepository::PUBLISHED)
                ? ArticleRepository::PUBLISHED : ArticleRepository::DRAFT,
            'published_at' => $request->Input('published_at'),
            'cover_id' => $request->Input('cover_id'),
            'category_id' => $request->Input('category_id'),
        ];
        if ($request->Input('action') === 'unpublish')
            $form['status'] = ArticleRepository::DRAFT;

        $errors = [];
        if ($form['title'] === '')
            $errors[] = 'Give the article a title.';
        if (mb_strlen($form['title']) > 255)
            $errors[] = 'Keep the title under 255 characters.';
        $publishedAt = $form['published_at'] === '' ? null : Clock::FromInput($form['published_at']);
        if ($form['published_at'] !== '' && $publishedAt === null)
            $errors[] = 'The publish date isn\'t a valid date and time.';
        $cover = ctype_digit($form['cover_id']) ? $this->media->Find((int)$form['cover_id']) : null;
        if ($form['cover_id'] !== '' && ($cover === null || !str_starts_with($cover['mime'], 'image/')))
            $errors[] = 'The cover image no longer exists. Choose another one.';
        $category = ctype_digit($form['category_id']) ? $this->categories?->Find((int)$form['category_id']) : null;
        if ($form['category_id'] !== '' && $form['category_id'] !== '0' && $category === null)
            $errors[] = 'That category doesn\'t exist anymore. Choose another one.';
        if ($errors !== [])
            return $this->Editor($request, $row, $form, $errors);

        $id = $this->articles->Save($id, ['published_at' => $publishedAt, 'cover_id' => $cover === null ? null : (int)$cover['id'],
            'category_id' => $category === null ? null : $category['id']] + $form, (int)$this->auth->User()['id']);
        $saved = $this->articles->Find($id);

        $this->session->Flash('success', match (true)
        {
            $form['status'] === ArticleRepository::DRAFT => 'Draft saved.',
            $saved['published_at'] > Clock::Now() => 'Scheduled for ' . Clock::Human($saved['published_at']) . '.',
            default => 'Published.',
        });
        return Response::Redirect($request->Url("/admin/articles/$id/edit"));
    }

    public function Delete(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $row = $this->articles->Find($id);
        if ($row !== null && $this->articles->Delete($id))
            $this->session->Flash('success', "Deleted “{$row['title']}”.");
        return Response::Redirect($request->Url('/admin'));
    }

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
            'deleteAction' => $row === null ? null : $request->Url('/admin/articles/' . $row['id'] . '/delete'),
            'categories' => PagesController::CategoryChoices($this->categories, (int)($form['category_id'] ?? 0), 'None'),
            'categoriesUrl' => $request->Url('/admin/articles/categories'),
            'statuses' => [['value' => 'draft', 'text' => 'Draft'], ['value' => 'published', 'text' => 'Published']],
        ], $errors === [] ? 200 : 422);
    }

    // endregion

    // region Settings

    public function Settings(Request $request, array $errors = [], ?array $form = null): Response
    {
        return $this->Guard($request) ?? $this->view->Render('admin/settings', [
            'form' => $form ?? $this->settings->All(),
            'errors' => $errors,
            'action' => $request->Url('/admin/settings'),
        ], $errors === [] ? 200 : 422);
    }

    public function SaveSettings(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;

        $form = [
            'title' => $request->Input('title'),
            'tagline' => $request->Input('tagline'),
            'per_page' => $request->Input('per_page'),
        ];
        $errors = [];
        if ($form['title'] === '')
            $errors[] = 'The site needs a title.';
        if (!ctype_digit($form['per_page']) || (int)$form['per_page'] < 1 || (int)$form['per_page'] > 100)
            $errors[] = 'Articles per page must be a number from 1 to 100.';

        $password = (string)($request->post['new_password'] ?? '');
        if ($password !== '')
        {
            if (strlen($password) < 10)
                $errors[] = 'Choose a new password of at least 10 characters.';
            elseif ($password !== ($request->post['new_password_confirm'] ?? ''))
                $errors[] = 'The two new passwords don\'t match.';
            elseif ($this->users->Authenticate($this->auth->User()['email'], (string)($request->post['current_password'] ?? '')) === null)
                $errors[] = 'Your current password isn\'t right.';
        }

        if ($errors !== [])
            return $this->Settings($request, $errors, $form);

        $this->settings->Save($form);
        if ($password !== '')
            $this->users->ChangePassword((int)$this->auth->User()['id'], $password);

        $this->session->Flash('success', $password !== '' ? 'Settings and password saved.' : 'Settings saved.');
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
}
