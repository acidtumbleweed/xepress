<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

final class UserRepository
{
    public function __construct(private readonly Database $db) {}

    public function Create(string $name, string $email, string $password): int
    {
        return $this->db->Insert('INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)',
            [$name, strtolower($email), password_hash($password, PASSWORD_DEFAULT), Clock::Now()]);
    }

    public function Find(int $id): ?array
    {
        return $this->db->One('SELECT id, name, email FROM users WHERE id = ?', [$id]);
    }

    /** The user for these credentials, or null. Takes the same time whether or not the email exists. */
    public function Authenticate(string $email, string $password): ?array
    {
        $row = $this->db->One('SELECT id, name, email, password_hash FROM users WHERE email = ?', [strtolower(trim($email))]);
        $hash = $row['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!password_verify($password, $hash) || $row === null)
            return null;

        if (password_needs_rehash($hash, PASSWORD_DEFAULT))
            $this->db->Run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['id']]);

        unset($row['password_hash']);
        return $row;
    }

    public function ChangePassword(int $id, string $password): void
    {
        $this->db->Run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
    }

    public function Count(): int
    {
        return (int)$this->db->Value('SELECT COUNT(*) FROM users');
    }
}
