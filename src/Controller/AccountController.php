<?php

namespace Xepress\Controller;

use Xepress\Content\MediaStore;
use Xepress\Http\Request;
use Xepress\Http\Response;
use Xepress\Repository\AdminLog;
use Xepress\Repository\SettingsRepository;
use Xepress\Repository\UserRepository;
use Xepress\Security\Auth;
use Xepress\Security\Csrf;
use Xepress\Security\RateLimit;
use Xepress\Security\Roles;
use Xepress\Security\Session;
use Xepress\Theme\Fields;
use Xepress\View\View;

/**
 * Everyone's account: signing in (/signin, also /admin/login), joining (/join, while setting `registration` is
 * open), and /account: their name, a short bio, a website, a picture, their email and password, and leaving.
 * New accounts are members (no role); an admin gives people roles in Admin → People.
 */
final class AccountController
{
    public const BIO_MAX = 500;
    public const PASSWORD_MIN = 10;
    /** Signing in: at most this many tries per address in SIGNIN_WINDOW seconds. */
    private const SIGNIN_TRIES = 10;
    private const SIGNIN_WINDOW = 900;
    /** Joining: at most this many accounts per address an hour. */
    private const JOINS_PER_HOUR = 5;
    private const AVATAR_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly UserRepository $users,
        private readonly SettingsRepository $settings,
        private readonly Auth $auth,
        private readonly Csrf $csrf,
        private readonly Session $session,
        private readonly View $view,
        private readonly RateLimit $limits,
        private readonly MediaStore $store,
        private readonly AdminLog $log,
        private readonly ?\Xepress\Plugin\Registry $registry = null,
    ) {}

    public static function RegistrationOpen(SettingsRepository $settings): bool
    {
        return $settings->Get('registration') !== 'closed';
    }

    // region Signing in and out

    public function SignInForm(Request $request, string $error = '', string $email = '', int $status = 200): Response
    {
        $next = self::Next($request);
        if ($this->auth->User() !== null)
            return Response::Redirect($this->Landing($request, $next));
        return $this->view->Render('account/signin', [
            'error' => $error, 'email' => $email, 'next' => $next,
            'action' => $request->Url('/signin'),
            'joinUrl' => self::RegistrationOpen($this->settings) ? $request->Url('/join') . ($next === '' ? '' : '?next=' . rawurlencode($next)) : null,
        ], $status);
    }

    public function SignIn(Request $request): Response
    {
        $email = $request->Input('email');
        if (!$this->csrf->Valid($request))
            return $this->SignInForm($request, 'Your session expired. Please try again.', $email, 422);
        $bucket = 'signin:' . $request->ip;
        if (!$this->limits->Allowed($bucket, self::SIGNIN_TRIES, self::SIGNIN_WINDOW))
            return $this->SignInForm($request, 'Too many tries. Wait a few minutes and try again.', $email, 429);

        $error = $this->auth->Attempt($email, (string)($request->post['password'] ?? ''));
        if ($error !== null)
        {
            $this->limits->Hit($bucket);
            usleep(random_int(200_000, 400_000));   // slow down password guessing
            return $this->SignInForm($request, $error, $email, 422);
        }
        $this->limits->Clear($bucket);
        return Response::Redirect($this->Landing($request, self::Next($request)));
    }

    public function SignOut(Request $request): Response
    {
        if ($this->csrf->Valid($request))
            $this->auth->LogOut();
        return Response::Redirect($request->Url('/'));
    }

    // endregion

    // region Joining

    public function JoinForm(Request $request, array $errors = [], array $form = ['name' => '', 'email' => ''], int $status = 200): Response
    {
        if ($this->auth->User() !== null)
            return Response::Redirect($request->Url('/account'));
        if (!self::RegistrationOpen($this->settings))
            return $this->view->Render('account/closed', [], 403);
        return $this->view->Render('account/join', [
            'errors' => $errors, 'form' => $form, 'next' => self::Next($request),
            'action' => $request->Url('/join'), 'signinUrl' => $request->Url('/signin'), 'minimum' => self::PASSWORD_MIN,
        ], $status);
    }

    public function Join(Request $request): Response
    {
        if ($this->auth->User() !== null)
            return Response::Redirect($request->Url('/account'));
        if (!self::RegistrationOpen($this->settings))
            return $this->view->Render('account/closed', [], 403);
        $form = ['name' => self::CleanName($request->Input('name')), 'email' => trim($request->Input('email'))];
        if (!$this->csrf->Valid($request))
            return $this->JoinForm($request, ['Your session expired. Please try again.'], $form, 422);
        // A field people never see: forms that fill it in are bots.
        if ($request->Input('homepage') !== '')
            return Response::Redirect($request->Url('/'));
        $bucket = 'join:' . $request->ip;
        if (!$this->limits->Allowed($bucket, self::JOINS_PER_HOUR, 3600))
            return $this->JoinForm($request, ['Too many new accounts from here. Try again in an hour.'], $form, 429);

        $password = (string)($request->post['password'] ?? '');
        $errors = $this->CheckName($form['name']);
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 190)
            $errors[] = 'Enter a valid email address.';
        elseif ($this->users->EmailTaken($form['email']))
            $errors[] = 'There\'s already an account with that email. Sign in instead.';
        $errors = [...$errors, ...self::CheckPassword($password, (string)($request->post['password_confirm'] ?? ''))];
        if ($errors !== [])
            return $this->JoinForm($request, $errors, $form, 422);

        $this->limits->Hit($bucket);
        $id = $this->users->Create($form['name'], $form['email'], $password);
        $this->registry?->Fire('user.joined', $id);
        $this->auth->LogIn($this->users->Find($id));
        $this->users->SignedIn($id);
        $this->session->Flash('success', 'Welcome, ' . $form['name'] . '! Your account is ready.');
        $next = self::Next($request);
        return Response::Redirect($next !== '' ? $request->Url($next) : $request->Url('/account'));
    }

    // endregion

    // region Your account

    public function Account(Request $request, array $errors = [], ?array $form = null, int $status = 200): Response
    {
        $user = $this->auth->User();
        if ($user === null)
            return Response::Redirect($request->Url('/signin') . '?next=' . rawurlencode('/account'));
        $form ??= ['name' => $user['name'], 'email' => $user['email'], 'bio' => (string)$user['bio'], 'website' => (string)$user['website']];
        return $this->view->Render('account/account', [
            'me' => $user,
            'form' => $form,
            'errors' => $errors,
            'role' => Roles::LABELS[$user['role']] ?? 'Member',
            'roleSummary' => Roles::SUMMARIES[$user['role']] ?? '',
            'avatar' => self::AvatarUrl($user, $request),
            'initials' => self::Initials($user['name']),
            'authorPage' => Roles::Can($user, 'author.page') ? $request->Url('/author/' . rawurlencode($user['slug'])) : null,
            'adminUrl' => Roles::Can($user, 'admin') ? $request->Url('/admin') : null,
            'isOwner' => $user['role'] === Roles::OWNER,
            'action' => $request->Url('/account'),
            'passwordAction' => $request->Url('/account/password'),
            'deleteAction' => $request->Url('/account/delete'),
            'signOutAction' => $request->Url('/signout'),
            'bioMax' => self::BIO_MAX,
            'minimum' => self::PASSWORD_MIN,
        ], $status);
    }

    /** Name, email, bio, website and picture. Changing the email needs the current password. */
    public function SaveAccount(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $user = $this->auth->User();
        $form = [
            'name' => self::CleanName($request->Input('name')),
            'email' => trim($request->Input('email')),
            'bio' => mb_substr(trim(str_replace("\r\n", "\n", (string)($request->post['bio'] ?? ''))), 0, self::BIO_MAX + 1),
            'website' => trim($request->Input('website')),
        ];
        $errors = $this->CheckName($form['name']);
        if (mb_strlen($form['bio']) > self::BIO_MAX)
            $errors[] = 'Keep the bio under ' . self::BIO_MAX . ' characters.';
        $website = $form['website'];
        if ($website !== '' && !preg_match('#^https?://#i', $website))
            $website = 'https://' . $website;
        if ($website !== '' && (!Fields::SafeUrl($website) || !preg_match('#^https?://#i', $website) || mb_strlen($website) > 255))
            $errors[] = 'The website should be an address starting with https://.';
        $emailChanged = strtolower($form['email']) !== $user['email'];
        if ($emailChanged)
        {
            if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 190)
                $errors[] = 'Enter a valid email address.';
            elseif ($this->users->EmailTaken($form['email'], $user['id']))
                $errors[] = 'Another account already uses that email.';
            elseif ($this->users->Authenticate($user['email'], (string)($request->post['current_password'] ?? '')) === null)
                $errors[] = 'To change your email, enter your current password too.';
        }

        $avatar = null;
        $file = $request->files[0] ?? null;
        if ($file !== null)
        {
            if (($file['size'] ?? 0) > self::AVATAR_BYTES)
                $errors[] = 'Choose a picture under ' . MediaStore::Bytes(self::AVATAR_BYTES) . '.';
            else
            {
                try
                {
                    $avatar = $this->store->Store($file);
                    if (!str_starts_with($avatar['mime'], 'image/'))
                    {
                        $this->store->Remove($avatar['path']);
                        $avatar = null;
                        $errors[] = 'Your picture should be an image (JPEG, PNG, GIF or WebP).';
                    }
                }
                catch (\RuntimeException $e)
                {
                    $errors[] = $e->getMessage();
                }
            }
        }
        if ($errors !== [])
        {
            if ($avatar !== null)
                $this->store->Remove($avatar['path']);
            return $this->Account($request, $errors, $form, 422);
        }

        $fields = ['name' => $form['name'], 'bio' => $form['bio'] === '' ? null : $form['bio'], 'website' => $website === '' ? null : $website];
        if ($emailChanged)
            $fields['email'] = $form['email'];
        $removeAvatar = $request->Input('remove_avatar') === '1';
        if ($avatar !== null || $removeAvatar)
        {
            if ($user['avatar_path'])
                $this->store->Remove($user['avatar_path']);
            $fields['avatar_path'] = $avatar['path'] ?? null;
        }
        $this->users->Update($user['id'], $fields);
        $this->session->Flash('success', 'Saved.');
        return Response::Redirect($request->Url('/account'));
    }

    public function ChangePassword(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $user = $this->auth->User();
        $password = (string)($request->post['new_password'] ?? '');
        $errors = self::CheckPassword($password, (string)($request->post['new_password_confirm'] ?? ''));
        if ($this->users->Authenticate($user['email'], (string)($request->post['current_password'] ?? '')) === null)
            $errors[] = 'Your current password isn\'t right.';
        if ($errors !== [])
            return $this->Account($request, $errors, null, 422);
        $this->users->ChangePassword($user['id'], $password);
        $this->session->Flash('success', 'Password changed.');
        return Response::Redirect($request->Url('/account'));
    }

    /** Leaving: deletes the account and its comments. Articles stay, with no author. The owner can't leave. */
    public function Delete(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $user = $this->auth->User();
        if ($user['role'] === Roles::OWNER)
            return $this->Account($request, ['The owner can\'t delete their account. Hand the site over to someone else first (Admin → People).'], null, 422);
        if ($this->users->Authenticate($user['email'], (string)($request->post['password'] ?? '')) === null)
            return $this->Account($request, ['To delete your account, enter your password.'], null, 422);
        if ($user['avatar_path'])
            $this->store->Remove($user['avatar_path']);
        if ($user['role'] !== Roles::MEMBER)
            $this->log->Add('user.delete', $user['email'], "{$user['name']} ({$user['role']}) deleted their own account.", $user['id'], $request->ip);
        $this->users->Delete($user['id'], null);
        $this->registry?->Fire('user.deleted', (int)$user['id'], null);
        $this->auth->LogOut();
        $this->session->Flash('success', 'Your account has been deleted.');
        return Response::Redirect($request->Url('/'));
    }

    // endregion

    // region Helpers

    public static function AvatarUrl(array $user, Request $request): ?string
    {
        return ($user['avatar_path'] ?? null) ? $request->assetBase . '/uploads/' . $user['avatar_path'] : null;
    }

    public static function Initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $first = mb_strtoupper(mb_substr($words[0], 0, 1));
        return count($words) > 1 ? $first . mb_strtoupper(mb_substr(end($words), 0, 1)) : $first;
    }

    public static function CleanName(string $name): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $name));
    }

    /** @return string[] */
    public static function CheckPassword(string $password, string $confirm): array
    {
        if (mb_strlen($password) < self::PASSWORD_MIN)
            return ['Choose a password of at least ' . self::PASSWORD_MIN . ' characters.'];
        if ($password !== $confirm)
            return ['The two passwords don\'t match.'];
        return [];
    }

    /** @return string[] */
    private function CheckName(string $name): array
    {
        if ($name === '')
            return ['Tell us your name (it\'s shown with your comments).'];
        if (mb_strlen($name) > 100)
            return ['Keep your name under 100 characters.'];
        return [];
    }

    /** Where to go after signing in: ?next (a path on this site), else the admin for staff, the site for members. */
    private function Landing(Request $request, string $next): string
    {
        if ($next !== '' && (!str_starts_with($next, '/admin') || $this->auth->Can('admin')))
            return $request->Url($next);
        return $this->auth->Can('admin') ? $request->Url('/admin') : $request->Url('/');
    }

    /** ?next= or a posted "next": a path on this site only ("/article/x"), never another site. */
    private static function Next(Request $request): string
    {
        $next = (string)($request->post['next'] ?? $request->Query('next'));
        return preg_match('#^/(?![/\\\\])[^\s]*$#', $next) && !str_starts_with($next, '/signin') && !str_starts_with($next, '/join') ? $next : '';
    }

    private function Guard(Request $request): ?Response
    {
        if ($this->auth->User() === null)
            return Response::Redirect($request->Url('/signin'));
        if (!$this->csrf->Valid($request))
            return Response::Text('Your session expired. Go back, reload the page and try again.', 419);
        return null;
    }

    // endregion
}
