<?php

namespace Xepress\Mail;

use Xepress\Database\Clock;
use Xepress\Database\Database;

/**
 * One-time links sent by email (user_tokens): the person gets the token, the database keeps only its SHA-256.
 * A new link for the same purpose replaces the old one; using a link deletes it.
 */
final class Tokens
{
    public const VERIFY = 'verify';
    public const RESET = 'reset';

    /** How long each kind of link works, in seconds. */
    public const LIFETIME = [self::VERIFY => 48 * 3600, self::RESET => 3600];

    public function __construct(private readonly Database $db) {}

    /** Makes a link's token for $user (data: e.g. the address a verify link confirms). */
    public function Create(int $user, string $purpose, ?string $data = null): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = Clock::Now();
        $this->db->Transaction(function (Database $db) use ($user, $purpose, $data, $token, $now) {
            $db->Run('DELETE FROM user_tokens WHERE (user_id = ? AND purpose = ?) OR expires_at < ?', [$user, $purpose, $now]);
            $db->Insert('INSERT INTO user_tokens (user_id, purpose, token_hash, data, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$user, $purpose, hash('sha256', $token), $data, gmdate('Y-m-d H:i:s', time() + self::LIFETIME[$purpose]), $now]);
        });
        return $token;
    }

    /** The token's row if it's valid for $purpose (without using it up), or null. */
    public function Find(string $token, string $purpose): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token))
            return null;
        return $this->db->One('SELECT * FROM user_tokens WHERE token_hash = ? AND purpose = ? AND expires_at > ?', [hash('sha256', $token), $purpose, Clock::Now()]);
    }

    /** Uses a token up: its row, or null when it's unknown, used or expired. */
    public function Take(string $token, string $purpose): ?array
    {
        $row = $this->Find($token, $purpose);
        if ($row !== null && $this->db->Run('DELETE FROM user_tokens WHERE id = ?', [$row['id']]) === 0)
            return null;   // someone else used it a moment ago
        return $row;
    }

    /** Forgets every link of $user's for $purpose (null = all). */
    public function Forget(int $user, ?string $purpose = null): void
    {
        $this->db->Run('DELETE FROM user_tokens WHERE user_id = ?' . ($purpose === null ? '' : ' AND purpose = ?'), $purpose === null ? [$user] : [$user, $purpose]);
    }
}
