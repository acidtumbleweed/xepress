<?php

namespace Xepress\Sites;

use Xepress\App;
use Xepress\Config;
use Xepress\Database\Database;
use Xepress\Repository\UserRepository;
use Xepress\Security\Roles;

/**
 * A sub-site's view of the accounts, which live on the main site: signing in, joining, passwords, email addresses
 * and bans are the main site's. The sub-site keeps a copy of each person who comes by (in its own users table, so its
 * articles, files and logs can point at them) with their role on this site, which is the sub-site's own: the main
 * site's owner owns every sub-site; everyone else is a member until this site gives them a role.
 */
final class SharedAccounts
{
    private ?Database $db = null;
    private ?UserRepository $main = null;

    public function __construct(
        private readonly Config $config,
        private readonly UserRepository $local,
    ) {}

    /** The main site's accounts. */
    public function Main(): UserRepository
    {
        if ($this->main === null)
        {
            $mainConfig = $this->config->Main();
            if (!$mainConfig->Installed())
                throw new \RuntimeException('The main site isn\'t installed, so this sub-site has no accounts to share.');
            $this->db = Database::Sqlite($mainConfig->DatabaseFile());
            App::Upgrade($this->db, $mainConfig);   // a sub-site may be visited first after an update
            $this->main = new UserRepository($this->db);
        }
        return $this->main;
    }

    /** The main site's address (https://example.com): where people sign in, join and manage their account. */
    public function MainUrl(): string
    {
        return $this->config->Main()->Url();
    }

    /**
     * This site's up-to-date copy of account $id (null when the account is gone): what the signed-in person is here.
     * The main site's owner is this site's owner; someone who stopped owning the main site becomes an admin here.
     */
    public function Sync(int $id): ?array
    {
        $account = $this->Main()->Find($id);
        if ($account === null)
            return null;
        return $this->Copy($account);
    }

    /** Gives the person with this email (an account on the main site) a role here. Null = no such account. */
    public function Give(string $email, string $role): ?array
    {
        $account = $this->Main()->FindByEmail($email);
        if ($account === null)
            return null;
        $this->Copy($account);
        return $this->local->Mirror($account, $role, true, $this->AvatarBase());
    }

    /** The main site takes new accounts (its setting `registration`): where people join. */
    public function JoinOpen(): bool
    {
        try
        {
            $this->Main();
        }
        catch (\Throwable)
        {
            return false;
        }
        return $this->db?->Value("SELECT value FROM settings WHERE name = 'registration'") !== 'closed';
    }

    /** Checks a password against the main site's account (for confirming it's really them). */
    public function Authenticate(string $email, string $password): ?array
    {
        return $this->Main()->Authenticate($email, $password);
    }

    private function Copy(array $account): array
    {
        $here = $this->local->Find((int)$account['id']);
        $role = $here['role'] ?? Roles::MEMBER;
        $force = false;
        if ($account['role'] === Roles::OWNER && $role !== Roles::OWNER)
            [$role, $force] = [Roles::OWNER, true];
        elseif ($account['role'] !== Roles::OWNER && $role === Roles::OWNER)
            [$role, $force] = [Roles::ADMIN, true];   // the main site changed hands: they keep running this one
        return $this->local->Mirror($account, $role, $force, $this->AvatarBase());
    }

    private function AvatarBase(): string
    {
        $this->Main();
        return $this->MainUrl() . $this->MainAssetBase() . '/uploads';
    }

    /** Where the main site's files are under its address ('' when it's at the top of its domain). */
    private function MainAssetBase(): string
    {
        $base = (string)($this->db?->Value("SELECT value FROM settings WHERE name = 'site_asset_base'") ?? '');
        return preg_match('#^(/[A-Za-z0-9._~-]+)*$#', $base) ? $base : '';
    }
}
