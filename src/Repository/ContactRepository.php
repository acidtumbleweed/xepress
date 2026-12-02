<?php

namespace Xepress\Repository;

use Xepress\Database\Clock;
use Xepress\Database\Database;

/** Messages sent with the contact form, and the answers staff sent back (Admin → Messages). */
final class ContactRepository
{
    public const STATUSES = ['new' => 'New', 'open' => 'Read', 'answered' => 'Answered', 'closed' => 'Closed', 'spam' => 'Spam'];

    public function __construct(private readonly Database $db) {}

    public function Add(string $name, string $email, string $subject, string $body, ?int $user, string $ip): int
    {
        $now = Clock::Now();
        return $this->db->Insert('INSERT INTO contact_messages (name, email, subject, body, user_id, ip, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$name, strtolower($email), $subject, $body, $user, $ip === '' ? null : $ip, 'new', $now, $now]);
    }

    public function Find(int $id): ?array
    {
        return $this->db->One('SELECT * FROM contact_messages WHERE id = ?', [$id]);
    }

    /** Newest first; one status, or every one but spam (''). */
    public function All(string $status = ''): array
    {
        return isset(self::STATUSES[$status])
            ? $this->db->All('SELECT * FROM contact_messages WHERE status = ? ORDER BY created_at DESC, id DESC', [$status])
            : $this->db->All("SELECT * FROM contact_messages WHERE status <> 'spam' ORDER BY created_at DESC, id DESC");
    }

    /** @return array<string, int> status => how many */
    public function Counts(): array
    {
        $counts = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($this->db->All('SELECT status, COUNT(*) AS n FROM contact_messages GROUP BY status') as $row)
            $counts[$row['status']] = (int)$row['n'];
        return $counts;
    }

    public function SetStatus(int $id, string $status): void
    {
        if (isset(self::STATUSES[$status]))
            $this->db->Run('UPDATE contact_messages SET status = ?, updated_at = ? WHERE id = ?', [$status, Clock::Now(), $id]);
    }

    public function Delete(int $id): void
    {
        $this->db->Run('DELETE FROM contact_replies WHERE message_id = ?', [$id]);
        $this->db->Run('DELETE FROM contact_messages WHERE id = ?', [$id]);
    }

    public function AddReply(int $message, ?int $user, string $body, bool $sent): int
    {
        return $this->db->Insert('INSERT INTO contact_replies (message_id, user_id, body, sent, created_at) VALUES (?, ?, ?, ?, ?)',
            [$message, $user, $body, $sent ? 1 : 0, Clock::Now()]);
    }

    /** A message's answers, oldest first, with who wrote them. */
    public function Replies(int $message): array
    {
        return $this->db->All('SELECT r.*, u.name AS author FROM contact_replies r LEFT JOIN users u ON u.id = r.user_id WHERE r.message_id = ? ORDER BY r.created_at, r.id', [$message]);
    }
}
