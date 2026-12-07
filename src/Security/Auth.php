<?php

namespace Xepress\Security;

use Xepress\Repository\UserRepository;
use Xepress\Sites\SharedAccounts;

final class Auth
{
    /** How long a password confirmation lasts for changes to code (themes): 15 minutes. Signing in counts as one. */
    public const CONFIRM_SECONDS = 900;

    private ?array $user = null;
    private bool $loaded = false;

    /**
     * Desktop mode (Desktop\Desktop): true = being signed in counts as confirmed (the computer's own sign-in is the
     * gate); a function = confirmations check the app lock's passphrase instead of a password. Null on a web site.
     */
    public \Closure|bool|null $desktop = null;

    /** @param ?SharedAccounts $shared On a sub-site: the accounts are the main site's, roles this site's. */
    public function __construct(
        private readonly Session $session,
        private readonly UserRepository $users,
        private readonly ?SharedAccounts $shared = null,
    ) {}

    /** The signed-in person (a users row, with role and status), or null. A banned account is signed out. */
    public function User(): ?array
    {
        if (!$this->loaded)
        {
            $id = $this->session->Get('_user');
            $this->user = !is_int($id) ? null : ($this->shared !== null ? $this->shared->Sync($id) : $this->users->Find($id));
            $this->loaded = true;
            if ($this->user !== null && $this->user['status'] !== 'active')
                $this->LogOut();
        }
        return $this->user;
    }

    /** True when the signed-in person may do $what (Roles::CAN). */
    public function Can(string $what): bool
    {
        return Roles::Can($this->User(), $what);
    }

    /** Signs in with these credentials: null when it worked, else why not (for the person). */
    public function Attempt(string $email, string $password): ?string
    {
        $user = $this->Check($email, $password);
        if ($user === null)
            return 'That email and password don\'t match.';
        if ($user['status'] !== 'active')
            return self::BanMessage($user);
        $this->LogIn($this->shared !== null ? $this->shared->Sync((int)$user['id']) : $user);
        ($this->shared !== null ? $this->shared->Main() : $this->users)->SignedIn((int)$user['id']);
        return null;
    }

    /** What a banned person is told when they try to sign in. */
    public static function BanMessage(array $user): string
    {
        $until = $user['banned_until'] ?? null;
        return 'This account is banned' . ($until === null ? '.' : ' until ' . \Xepress\Database\Clock::Human($until) . '.')
            . (($user['ban_reason'] ?? '') !== '' && $user['ban_reason'] !== null ? ' Reason: ' . $user['ban_reason'] : '')
            . ' If you think it\'s a mistake, contact the site.';
    }

    public function LogIn(array $user): void
    {
        $this->session->Regenerate();
        $this->session->Set('_user', (int)$user['id']);
        $this->session->Set('_confirmed_until', time() + self::CONFIRM_SECONDS);
        $this->user = $user;
        $this->loaded = true;
    }

    /** True when the signed-in person typed their password in the last CONFIRM_SECONDS. */
    public function Confirmed(): bool
    {
        if ($this->desktop === true)
            return $this->User() !== null;
        return $this->User() !== null && (int)$this->session->Get('_confirmed_until', 0) > time();
    }

    /** Checks the signed-in owner's password again; right = confirmed for CONFIRM_SECONDS. */
    public function Confirm(string $password): bool
    {
        $user = $this->User();
        if ($user === null || $password === '')
            return false;
        if ($this->desktop instanceof \Closure ? !($this->desktop)($password) : ($this->desktop === true || $this->Check($user['email'], $password) === null))
            return false;
        $this->session->Set('_confirmed_until', time() + self::CONFIRM_SECONDS);
        return true;
    }

    /** The account with these credentials, checked where the accounts live (the main site, from a sub-site). */
    private function Check(string $email, string $password): ?array
    {
        return $this->shared !== null ? $this->shared->Authenticate($email, $password) : $this->users->Authenticate($email, $password);
    }

    public function LogOut(): void
    {
        $this->session->Destroy();
        $this->user = null;
        $this->loaded = true;
    }
}
