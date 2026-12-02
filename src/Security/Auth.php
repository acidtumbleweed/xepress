<?php

namespace Xepress\Security;

use Xepress\Repository\UserRepository;

final class Auth
{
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
        $this->user = $user;
        $this->loaded = true;
    }

    public function LogOut(): void
    {
        $this->session->Destroy();
        $this->user = null;
        $this->loaded = true;
    }
}
