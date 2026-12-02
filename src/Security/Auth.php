<?php

namespace Xepress\Security;

use Xepress\Repository\UserRepository;

final class Auth
{
    /** How long a password confirmation lasts for changes to code (themes): 15 minutes. Signing in counts as one. */
    public const CONFIRM_SECONDS = 900;

    private ?array $user = null;
    private bool $loaded = false;

    public function __construct(
        private readonly Session $session,
        private readonly UserRepository $users
    ) {}

    /** The signed-in user, or null. */
    public function User(): ?array
    {
        if (!$this->loaded)
        {
            $id = $this->session->Get('_user');
            $this->user = is_int($id) ? $this->users->Find($id) : null;
            $this->loaded = true;
        }
        return $this->user;
    }

    public function Attempt(string $email, string $password): bool
    {
        $user = $this->users->Authenticate($email, $password);
        if ($user === null)
            return false;
        $this->LogIn($user);
        return true;
    }

    public function LogIn(array $user): void
    {
        $this->session->Regenerate();
        $this->session->Set('_user', (int)$user['id']);
        $this->session->Set('_confirmed_until', time() + self::CONFIRM_SECONDS);
        $this->user = $user;
        $this->loaded = true;
    }

    /** True when the signed-in owner typed their password in the last CONFIRM_SECONDS. */
    public function Confirmed(): bool
    {
        return $this->User() !== null && (int)$this->session->Get('_confirmed_until', 0) > time();
    }

    /** Checks the signed-in owner's password again; right = confirmed for CONFIRM_SECONDS. */
    public function Confirm(string $password): bool
    {
        $user = $this->User();
        if ($user === null || $password === '' || $this->users->Authenticate($user['email'], $password) === null)
            return false;
        $this->session->Set('_confirmed_until', time() + self::CONFIRM_SECONDS);
        return true;
    }

    public function LogOut(): void
    {
        $this->session->Destroy();
        $this->user = null;
        $this->loaded = true;
    }
}
