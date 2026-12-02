<?php

namespace Xepress\Controller;

use Xepress\Content\MediaStore;
use Xepress\Database\Clock;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\ArticleRepository;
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
        private readonly MediaStore $store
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

    public function Dashboard(Request $request): Response
    {
        return $this->Guard($request) ?? $this->view->Render('admin/dashboard', [
            'articles' => Present::Articles($this->articles->All(), $request),
            'counts' => $this->articles->Counts(),
        ]);
    }

    public function NewArticle(Request $request): Response
    {
        return $this->Guard($request) ?? $this->Editor($request, null, [
            'title' => '', 'slug' => '', 'excerpt' => '', 'body' => '', 'status' => ArticleRepository::DRAFT, 'published_at' => '', 'cover_id' => '',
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
        if ($errors !== [])
            return $this->Editor($request, $row, $form, $errors);

        $id = $this->articles->Save($id, ['published_at' => $publishedAt, 'cover_id' => $cover === null ? null : (int)$cover['id']] + $form, (int)$this->auth->User()['id']);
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
            'statuses' => [['value' => 'draft', 'text' => 'Draft'], ['value' => 'published', 'text' => 'Published']],
        ], $errors === [] ? 200 : 422);
    }

    // endregion

    // region Media

    public function Media(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;

        $items = array_map(fn(array $row) => Present::Media($row, $request), $this->media->All($request->Query('type') === 'images'));
        if ($request->WantsJson())
            return Response::Json(['files' => $items]);

        $totals = $this->media->Totals();
        return $this->view->Render('admin/media', [
            'items' => $items,
            'totals' => ['count' => $totals['count'], 'size' => MediaStore::Bytes($totals['bytes'])],
            'maxSize' => MediaStore::Bytes($this->store->MaxBytes()),
            'action' => $request->Url('/admin/media'),
        ]);
    }

    /**
     * Uploads one or more files. The media page posts a normal form; the editor posts with ?format=json and gets
     * the stored files back (with any errors) to insert them.
     */
    public function Upload(Request $request): Response
    {
        if ($guard = $this->Guard($request, true))
            return $request->WantsJson() ? Response::Json(['ok' => false, 'error' => 'Please sign in again.', 'files' => []], 403) : $guard;

        $stored = [];
        $errors = [];
        foreach ($request->files as $file)
        {
            try
            {
                $saved = $this->store->Store($file);
                $id = $this->media->Add($saved['path'], $saved['name'], $saved['mime'], $saved['size'], $saved['width'], $saved['height']);
                $stored[] = Present::Media($this->media->Find($id), $request);
            }
            catch (\RuntimeException $e)
            {
                $errors[] = $e->getMessage();
            }
        }
        if ($request->files === [])
            $errors[] = 'Choose at least one file to upload. (If you did, it may be larger than the server allows: ' . MediaStore::Bytes($this->store->MaxBytes()) . '.)';

        if ($request->WantsJson())
            return Response::Json(['ok' => $errors === [], 'error' => implode(' ', $errors), 'files' => $stored], $stored === [] && $errors !== [] ? 422 : 200);

        if ($stored !== [])
            $this->session->Flash($errors === [] ? 'success' : 'warning', count($stored) === 1 ? 'Uploaded “' . $stored[0]['name'] . '”.' . ($errors ? ' ' . implode(' ', $errors) : '') : 'Uploaded ' . count($stored) . ' files.' . ($errors ? ' ' . implode(' ', $errors) : ''));
        else
            $this->session->Flash('danger', implode(' ', $errors));
        return Response::Redirect($request->Url('/admin/media'));
    }

    public function UpdateMedia(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        if ($this->media->Find($id) !== null)
        {
            $this->media->SetAlt($id, mb_substr($request->Input('alt'), 0, 255));
            $this->session->Flash('success', 'Description saved.');
        }
        return Response::Redirect($request->Url('/admin/media'));
    }

    public function DeleteMedia(Request $request, int $id): Response
    {
        if ($guard = $this->Guard($request, true))
            return $guard;
        $row = $this->media->Find($id);
        if ($row !== null)
        {
            $this->media->Delete($id);
            $this->store->Remove($row['path']);
            $this->session->Flash('success', "Deleted “{$row['original_name']}”.");
        }
        return Response::Redirect($request->Url('/admin/media'));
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
