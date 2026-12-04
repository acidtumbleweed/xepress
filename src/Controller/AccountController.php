<?php

namespace Xepress\Controller;

use Xepress\Content\MediaStore;
use Xepress\Http\Request;
use Xepress\Mail\Mailer;
use Xepress\Mail\Tokens;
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
 *
 * When the site can send email (Mailer), a new account gets a link to confirm its address, a new address only
 * replaces the old one once its link is clicked, and /forgot sends a link to choose a new password.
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
        private readonly ?Mailer $mailer = null,
        private readonly ?Tokens $tokens = null,
        /** The sub-sites' addresses: where ?next= may also send people after signing in or joining. */
        private readonly array $siteUrls = [],
    ) {}

    /** True when the site can send email (confirmation links, password resets). */
    private function Mail(): bool
    {
        return $this->mailer !== null && $this->tokens !== null && $this->mailer->Enabled();
    }

    public static function RegistrationOpen(SettingsRepository $settings): bool
    {
        return $settings->Get('registration') !== 'closed';
    }

    // region Signing in and out

    public function SignInForm(Request $request, string $error = '', string $email = '', int $status = 200): Response
    {
        $next = $this->Next($request);
        if ($this->auth->User() !== null)
            return Response::Redirect($this->Landing($request, $next));
        return $this->view->Render('account/signin', [
            'error' => $error, 'email' => $email, 'next' => $next,
            'action' => $request->Url('/signin'),
            'joinUrl' => self::RegistrationOpen($this->settings) ? $request->Url('/join') . ($next === '' ? '' : '?next=' . rawurlencode($next)) : null,
            'forgotUrl' => $this->Mail() ? $request->Url('/forgot') : null,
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
        return Response::Redirect($this->Landing($request, $this->Next($request)));
    }

    public function SignOut(Request $request): Response
    {
        if ($this->csrf->Valid($request))
            $this->auth->LogOut();
        // Back to the page they signed out on (themes' sign-out forms send it), unless it was in the admin.
        $next = $this->Next($request);
        return Response::Redirect($next !== '' && str_starts_with($next, '/') && !preg_match('#^/(admin|account)(/|$)#', $next) ? $request->Url($next) : $request->Url('/'));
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
            'errors' => $errors, 'form' => $form, 'next' => $this->Next($request),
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
        $sent = $this->Mail() && $this->SendVerify($request, $this->users->Find($id), $form['email']);
        $this->session->Flash('success', 'Welcome, ' . $form['name'] . '! Your account is ready.'
            . ($sent ? " We've sent a link to {$form['email']}: click it to confirm your address." : ''));
        $next = $this->Next($request);
        return Response::Redirect($next !== '' ? $this->To($request, $next) : $request->Url('/account'));
    }

    // endregion

    // region Your account

    public function Account(Request $request, array $errors = [], ?array $form = null, int $status = 200): Response
    {
        $user = $this->auth->User();
        if ($user === null)
            return Response::Redirect($request->Url('/signin') . '?next=' . rawurlencode('/account'));
        $form ??= ['name' => $user['name'], 'email' => $user['email'], 'bio' => (string)$user['bio'], 'website' => (string)$user['website'],
            'reply_emails' => (int)($user['reply_emails'] ?? 1) === 1];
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
            'mail' => $this->Mail(),
            'emailHelp' => 'To sign in; never shown. To change it, enter your current password below'
                . ($this->Mail() ? ': we\'ll send a link to the new address, and it changes when you click it.' : '.'),
            'unverified' => $this->Mail() && $user['email_verified_at'] === null,
            'verifyAction' => $request->Url('/account/verify'),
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
            'reply_emails' => $request->Input('reply_emails') === '1',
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
                    $avatar = $this->store->Store($file, ['variants' => false]);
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
        // The email choices are only on the form while the site sends email.
        if ($request->Input('email_choices') === '1')
            $fields['reply_emails'] = $form['reply_emails'] ? 1 : 0;
        $message = 'Saved.';
        if ($emailChanged && $this->Mail())
        {
            // The new address replaces the old one only once its owner clicks the link we send there.
            $message = $this->SendVerify($request, $user, $form['email'])
                ? "Saved. We've sent a link to {$form['email']}: your email changes when you click it."
                : 'Saved, but we couldn\'t send the link to confirm your new email. Your email hasn\'t changed; try again later.';
        }
        elseif ($emailChanged)
            $fields['email'] = $form['email'];
        $removeAvatar = $request->Input('remove_avatar') === '1';
        if ($avatar !== null || $removeAvatar)
        {
            if ($user['avatar_path'])
                $this->store->Remove($user['avatar_path']);
            $fields['avatar_path'] = $avatar['path'] ?? null;
        }
        $this->users->Update($user['id'], $fields);
        $this->session->Flash(str_starts_with($message, 'Saved, but') ? 'warning' : 'success', $message);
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
        $this->tokens?->Forget($user['id'], Tokens::RESET);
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

    // region Email: confirming an address, lost passwords

    /** Sends a link to confirm $address (their current one, or the one they're changing to). */
    private function SendVerify(Request $request, array $user, string $address): bool
    {
        $token = $this->tokens->Create($user['id'], Tokens::VERIFY, strtolower(trim($address)));
        return $this->mailer->Send('verify', [$address, $user['name']], [
            'name' => $user['name'], 'email' => strtolower(trim($address)),
            'link' => $this->mailer->Link('/verify/' . $token), 'hours' => (string)intdiv(Tokens::LIFETIME[Tokens::VERIFY], 3600),
        ]);
    }

    /** "Send the link again" on the account page. */
    public function ResendVerify(Request $request): Response
    {
        if ($guard = $this->Guard($request))
            return $guard;
        $user = $this->auth->User();
        if (!$this->Mail() || $user['email_verified_at'] !== null)
            return Response::Redirect($request->Url('/account'));
        $bucket = 'verify:' . $user['id'];
        if (!$this->limits->Allowed($bucket, 3, 3600))
        {
            $this->session->Flash('warning', 'We\'ve sent a few links already. Check your spam folder, or try again in an hour.');
            return Response::Redirect($request->Url('/account'));
        }
        $this->limits->Hit($bucket);
        $sent = $this->SendVerify($request, $user, $user['email']);
        $this->session->Flash($sent ? 'success' : 'danger', $sent ? "Sent. Check {$user['email']} for the link." : 'We couldn\'t send the email. Please try again later.');
        return Response::Redirect($request->Url('/account'));
    }

    /** The link from a "confirm your email" message: confirms the address (or switches to the new one). */
    public function Verify(Request $request, string $token): Response
    {
        $row = $this->tokens?->Take($token, Tokens::VERIFY);
        $user = $row === null ? null : $this->users->Find((int)$row['user_id']);
        if ($user === null)
            return $this->Notice($request, 'This link doesn\'t work', 'It may have expired or been used already. Sign in and ask for a new one on your account page.', 410);
        $address = (string)$row['data'];
        if ($address !== $user['email'])
        {
            if ($this->users->EmailTaken($address, $user['id']))
                return $this->Notice($request, 'That email is taken', 'Another account started using that address in the meantime, so your email hasn\'t changed.', 409);
            $this->users->Verified($user['id'], $address);
            $this->tokens->Forget($user['id'], Tokens::RESET);
            return $this->Notice($request, 'Email changed', "Your email is now $address. Use it to sign in.");
        }
        $this->users->Verified($user['id']);
        return $this->Notice($request, 'Email confirmed', "Thanks! $address is confirmed.");
    }

    public function ForgotForm(Request $request, string $message = '', string $email = '', int $status = 200): Response
    {
        return $this->view->Render('account/forgot', [
            'mail' => $this->Mail(), 'message' => $message, 'email' => $email,
            'action' => $request->Url('/forgot'), 'signinUrl' => $request->Url('/signin'),
        ], $status);
    }

    /**
     * Sends a link to choose a new password. The answer is the same whether or not the address has an account, so
     * the form can't be used to find out who has one.
     */
    public function Forgot(Request $request): Response
    {
        $email = strtolower(trim($request->Input('email')));
        if (!$this->csrf->Valid($request))
            return $this->ForgotForm($request, '', $email, 422);
        if (!$this->Mail())
            return $this->ForgotForm($request, '', $email, 503);
        $ip = 'forgot:' . $request->ip;
        $address = 'forgot:' . hash('sha256', $email);
        if (!$this->limits->Allowed($ip, 5, 900) || !$this->limits->Allowed($address, 3, 3600))
            return $this->ForgotForm($request, 'Too many requests. Wait a while, and check your spam folder for the links already sent.', $email, 429);
        $this->limits->Hit($ip);
        $this->limits->Hit($address);
        $user = filter_var($email, FILTER_VALIDATE_EMAIL) ? $this->users->FindByEmail($email) : null;
        if ($user !== null && $user['status'] === UserRepository::ACTIVE)
        {
            $token = $this->tokens->Create($user['id'], Tokens::RESET);
            $this->mailer->Send('reset', [$user['email'], $user['name']], [
                'name' => $user['name'], 'link' => $this->mailer->Link('/reset/' . $token), 'minutes' => (string)intdiv(Tokens::LIFETIME[Tokens::RESET], 60),
            ]);
        }
        return $this->ForgotForm($request, "If $email has an account here, we've sent it a link to choose a new password. It works for an hour.", $email);
    }

    public function ResetForm(Request $request, string $token, array $errors = [], int $status = 200): Response
    {
        if ($this->tokens?->Find($token, Tokens::RESET) === null)
            return $this->Notice($request, 'This link doesn\'t work', 'It may have expired or been used already. Ask for a new one.', 410, $request->Url('/forgot'), 'Ask for a new link');
        return $this->view->Render('account/reset', [
            'errors' => $errors, 'action' => $request->Url('/reset/' . $token), 'minimum' => self::PASSWORD_MIN,
        ], $status);
    }

    public function Reset(Request $request, string $token): Response
    {
        if (!$this->csrf->Valid($request))
            return $this->ResetForm($request, $token, ['Your session expired. Please try again.'], 422);
        $password = (string)($request->post['password'] ?? '');
        $errors = self::CheckPassword($password, (string)($request->post['password_confirm'] ?? ''));
        if ($errors !== [])
            return $this->ResetForm($request, $token, $errors, 422);
        $row = $this->tokens?->Take($token, Tokens::RESET);
        $user = $row === null ? null : $this->users->Find((int)$row['user_id']);
        if ($user === null)
            return $this->ResetForm($request, $token);
        $this->users->ChangePassword($user['id'], $password);
        $this->tokens->Forget($user['id'], Tokens::RESET);
        if ($user['email_verified_at'] === null)
            $this->users->Verified($user['id']);   // the link reached them: the address is theirs
        $this->auth->LogOut();
        $this->session->Flash('success', 'Your password is changed. Sign in with it now.');
        return Response::Redirect($request->Url('/signin'));
    }

    /** A short page with a message (and a way on). */
    private function Notice(Request $request, string $title, string $text, int $status = 200, ?string $url = null, string $label = ''): Response
    {
        $signedIn = $this->auth->User() !== null;
        return $this->view->Render('account/notice', [
            'title' => $title, 'text' => $text,
            'url' => $url ?? $request->Url($signedIn ? '/account' : '/signin'),
            'label' => $label ?: ($signedIn ? 'Go to your account' : 'Sign in'),
        ], $status);
    }

    // endregion

    // region Helpers

    public static function AvatarUrl(array $user, Request $request): ?string
    {
        $path = $user['avatar_path'] ?? null;
        if (!$path)
            return null;
        // On a sub-site, pictures are the main site's (a full address).
        return str_contains($path, '://') ? $path : $request->assetBase . '/uploads/' . $path;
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

    /**
     * Where to go after signing in: ?next (a path on this site, or a page of a sub-site, which checks for itself who
     * may see it), else the admin for staff, the site for members.
     */
    private function Landing(Request $request, string $next): string
    {
        if ($next !== '' && (!str_starts_with($next, '/') || !str_starts_with($next, '/admin') || $this->auth->Can('admin')))
            return $this->To($request, $next);
        return $this->auth->Can('admin') ? $request->Url('/admin') : $request->Url('/');
    }

    /** A ?next= value as an address: a path here, or a sub-site's page as it is. */
    private function To(Request $request, string $next): string
    {
        return str_starts_with($next, '/') ? $request->Url($next) : $next;
    }

    /**
     * ?next= or a posted "next": a path on this site ("/article/x"), or an address on one of this site's sub-sites
     * (https://blog.example.com/admin); never anywhere else.
     */
    private function Next(Request $request): string
    {
        $next = (string)($request->post['next'] ?? $request->Query('next'));
        if (preg_match('#^/(?![/\\\\])[^\s]*$#', $next))
            return !str_starts_with($next, '/signin') && !str_starts_with($next, '/join') ? $next : '';
        if (preg_match('#^https?://[^\s\\\\]+$#', $next))
            foreach ($this->siteUrls as $url)
                if ($url !== '' && ($next === $url || str_starts_with($next, rtrim($url, '/') . '/')))
                    return $next;
        return '';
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
