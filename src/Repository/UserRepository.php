<?php

namespace Xepress\Repository;

use Xepress\Content\Slug;
use Xepress\Database\Clock;
use Xepress\Database\Database;
use Xepress\Security\Roles;

/**
 * People with an account: the owner, the staff (admins, editors, authors, contributors) and members, who can only
 * comment and edit their own profile. A users row never leaves this class with its password hash.
 */
final class UserRepository
{
    private const COLUMNS = 'id, name, email, role, status, slug, bio, website, avatar_path, created_at, last_login_at, updated_at,
        ban_reason, banned_until, banned_at, banned_by, email_verified_at, reply_emails';

    public const ACTIVE = 'active';
    public const BANNED = 'banned';

    /** How long a ban can last: key => [label, seconds|null (for good)]. */
    public const BAN_LENGTHS = [
        'day' => ['A day', 86400],
        'week' => ['A week', 7 * 86400],
        'month' => ['30 days', 30 * 86400],
        'year' => ['A year', 365 * 86400],
        'forever' => ['For good', null],
    ];

    public function __construct(private readonly Database $db) {}

    /** A new account (a member unless given a role). Returns its id. */
    public function Create(string $name, string $email, string $password, string $role = Roles::MEMBER): int
    {
        $now = Clock::Now();
        return $this->db->Insert('INSERT INTO users (name, email, password_hash, role, status, slug, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$name, strtolower(trim($email)), password_hash($password, PASSWORD_DEFAULT), Roles::Valid($role) ? $role : Roles::MEMBER, 'active', $this->FreeSlug($name), $now, $now]);
    }

    public function Find(int $id): ?array
    {
        $row = $this->db->One('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?', [$id]);
        return $row === null ? null : $this->Prepare($row);
    }

    public function FindByEmail(string $email): ?array
    {
        $row = $this->db->One('SELECT ' . self::COLUMNS . ' FROM users WHERE email = ?', [strtolower(trim($email))]);
        return $row === null ? null : $this->Prepare($row);
    }

    public function FindBySlug(string $slug): ?array
    {
        $row = $this->db->One('SELECT ' . self::COLUMNS . ' FROM users WHERE slug = ?', [$slug]);
        return $row === null ? null : $this->Prepare($row);
    }

    /** The account for these credentials (banned ones too: the caller says why it can't sign in), or null. */
    public function Authenticate(string $email, string $password): ?array
    {
        $row = $this->db->One('SELECT ' . self::COLUMNS . ', password_hash FROM users WHERE email = ?', [strtolower(trim($email))]);
        // The same work whether or not the email exists, so timing doesn't tell.
        $hash = $row['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!password_verify($password, $hash) || $row === null)
            return null;

        if (password_needs_rehash($hash, PASSWORD_DEFAULT))
            $this->db->Run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['id']]);

        unset($row['password_hash']);
        return $this->Prepare($row);
    }

    public function ChangePassword(int $id, string $password): void
    {
        $this->db->Run('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), Clock::Now(), $id]);
    }

    /** Marks the address as theirs (they clicked the link we sent), optionally changing it to $email first. */
    public function Verified(int $id, ?string $email = null): void
    {
        if ($email !== null)
            $this->db->Run('UPDATE users SET email = ?, email_verified_at = ?, updated_at = ? WHERE id = ?', [strtolower(trim($email)), Clock::Now(), Clock::Now(), $id]);
        else
            $this->db->Run('UPDATE users SET email_verified_at = ? WHERE id = ?', [Clock::Now(), $id]);
    }

    public function SignedIn(int $id): void
    {
        $this->db->Run('UPDATE users SET last_login_at = ? WHERE id = ?', [Clock::Now(), $id]);
    }

    /**
     * Changes some of: name, email, role, bio, website, avatar_path (bans: Ban/Unban). (Nothing here checks who may: the
     * controllers do, with Roles.)
     */
    public function Update(int $id, array $fields): void
    {
        $allowed = ['name', 'email', 'role', 'bio', 'website', 'avatar_path', 'email_verified_at', 'reply_emails'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        if (isset($fields['email']))
        {
            $fields['email'] = strtolower(trim($fields['email']));
            if ($this->db->Value('SELECT email FROM users WHERE id = ?', [$id]) !== $fields['email'])
                $fields['email_verified_at'] = null;   // a new address isn't confirmed yet
        }
        if ($fields === [])
            return;
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
        $this->db->Run("UPDATE users SET $sets, updated_at = ? WHERE id = ?", [...array_values($fields), Clock::Now(), $id]);
    }

    /**
     * Bans an account: they're signed out at once, can't sign in (they're told $reason and until when) and their
     * email stays taken, so they can't simply join again. $until null = for good.
     */
    public function Ban(int $id, string $reason, ?string $until, int $by): void
    {
        $this->db->Run('UPDATE users SET status = ?, ban_reason = ?, banned_until = ?, banned_at = ?, banned_by = ?, updated_at = ? WHERE id = ?',
            [self::BANNED, $reason === '' ? null : $reason, $until, Clock::Now(), $by, Clock::Now(), $id]);
    }

    public function Unban(int $id): void
    {
        $this->db->Run('UPDATE users SET status = ?, ban_reason = NULL, banned_until = NULL, banned_at = NULL, banned_by = NULL, updated_at = ? WHERE id = ?',
            [self::ACTIVE, Clock::Now(), $id]);
    }

    /** Public profiles (what plugins and themes may show: never the email): id => profile. */
    public function Profiles(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn(int $id) => $id > 0)));
        if ($ids === [])
            return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk)
            foreach ($this->db->All('SELECT ' . self::COLUMNS . ' FROM users WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $row)
            {
                $row = $this->Prepare($row);
                $out[$row['id']] = $row;
            }
        return $out;
    }

    /** Deletes an account: their articles go to $heir (or nobody), their comments go with them. */
    public function Delete(int $id, ?int $heir): void
    {
        $this->db->Transaction(function (Database $db) use ($id, $heir) {
            $db->Run('UPDATE articles SET author_id = ? WHERE author_id = ?', [$heir, $id]);
            $db->Run('DELETE FROM comments WHERE user_id = ?', [$id]);
            $db->Run('DELETE FROM users WHERE id = ?', [$id]);
        });
    }

    /** Hands the site over: $to becomes the owner and $from an admin. */
    public function TransferOwnership(int $from, int $to): void
    {
        $this->db->Transaction(function (Database $db) use ($from, $to) {
            $now = Clock::Now();
            $db->Run('UPDATE users SET role = ?, status = ?, ban_reason = NULL, banned_until = NULL, updated_at = ? WHERE id = ?', [Roles::OWNER, self::ACTIVE, $now, $to]);
            $db->Run('UPDATE users SET role = ?, updated_at = ? WHERE id = ?', [Roles::ADMIN, $now, $from]);
        });
    }

    /**
     * Everyone, highest role first, then by name; optionally only one role ('staff' = everyone with one, 'banned' =
     * the banned) and/or
     * matching every word of $search in the name or email. Each row carries its number of articles.
     *
     * @return array<int, array>
     */
    public function All(string $role = '', string $search = ''): array
    {
        $where = [];
        $params = [];
        if ($role === 'staff')
            $where[] = "u.role <> 'member'";
        elseif ($role === 'banned')
            $where[] = "u.status = 'banned'";
        elseif (Roles::Valid($role))
        {
            $where[] = 'u.role = ?';
            $params[] = $role;
        }
        foreach (preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $word)
        {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)) . '%';
            $where[] = "(LOWER(u.name) LIKE ? ESCAPE '!' OR LOWER(u.email) LIKE ? ESCAPE '!')";
            array_push($params, $like, $like);
        }
        $rows = $this->db->All('SELECT u.id, u.name, u.email, u.role, u.status, u.slug, u.bio, u.website, u.avatar_path, u.created_at, u.last_login_at, u.updated_at,
            u.ban_reason, u.banned_until, u.banned_at, u.banned_by, u.email_verified_at,
            (SELECT COUNT(*) FROM articles a WHERE a.author_id = u.id) AS articles
            FROM users u' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY u.name COLLATE NOCASE, u.id', $params);
        usort($rows, fn(array $a, array $b) => Roles::Rank($b['role']) <=> Roles::Rank($a['role']));
        return array_map(fn(array $r) => $this->Prepare($r), $rows);
    }

    /** @return array<string, int> role => how many */
    public function CountByRole(): array
    {
        $counts = array_fill_keys(Roles::Slugs(), 0);
        foreach ($this->db->All('SELECT role, COUNT(*) AS n FROM users GROUP BY role') as $row)
            $counts[$row['role']] = (int)$row['n'];
        $counts['banned'] = (int)$this->db->Value("SELECT COUNT(*) FROM users WHERE status = 'banned'");
        return $counts;
    }

    public function Count(): int
    {
        return (int)$this->db->Value('SELECT COUNT(*) FROM users');
    }

    public function EmailTaken(string $email, ?int $except = null): bool
    {
        return $this->db->Value('SELECT id FROM users WHERE email = ?' . ($except === null ? '' : ' AND id <> ?'),
            $except === null ? [strtolower(trim($email))] : [strtolower(trim($email)), $except]) !== null;
    }

    /**
     * Sub-sites: this site's copy of an account that lives on the main site ($account: the main site's row, without
     * the password, which never leaves the main site). Everything about the person follows the main site; only the
     * role is this site's own: $role when the copy is new, or always when $force. $avatarBase: where the main site's
     * uploads are (https://example.com/uploads), so their picture still shows here. Returns this site's row.
     */
    public function Mirror(array $account, string $role, bool $force, string $avatarBase): array
    {
        $id = (int)$account['id'];
        $now = Clock::Now();
        $fields = [
            'name' => $account['name'], 'email' => $account['email'], 'status' => $account['status'], 'slug' => $account['slug'],
            'bio' => $account['bio'], 'website' => $account['website'],
            'avatar_path' => ($account['avatar_path'] ?? '') === '' || $account['avatar_path'] === null ? null
                : (str_contains($account['avatar_path'], '://') ? $account['avatar_path'] : $avatarBase . '/' . $account['avatar_path']),
            'ban_reason' => $account['ban_reason'], 'banned_until' => $account['banned_until'], 'banned_at' => $account['banned_at'],
            'email_verified_at' => $account['email_verified_at'], 'reply_emails' => (int)($account['reply_emails'] ?? 1),
        ];
        $local = $this->db->One('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?', [$id]);
        // An old copy of someone else may still hold this email or address (they changed theirs on the main site).
        foreach (['email', 'slug'] as $unique)
            $this->db->Run("UPDATE users SET $unique = ? WHERE $unique = ? AND id <> ?", ["~$id-" . bin2hex(random_bytes(3)) . ($unique === 'email' ? '@moved.invalid' : ''), $fields[$unique], $id]);
        if ($local === null)
        {
            $this->db->Run('INSERT INTO users (id, name, email, password_hash, role, status, slug, bio, website, avatar_path, ban_reason, banned_until, banned_at,
                email_verified_at, reply_emails, created_at, updated_at, last_login_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $fields['name'], $fields['email'], '!', Roles::Valid($role) ? $role : Roles::MEMBER, $fields['status'], $fields['slug'], $fields['bio'],
                    $fields['website'], $fields['avatar_path'], $fields['ban_reason'], $fields['banned_until'], $fields['banned_at'],
                    $fields['email_verified_at'], $fields['reply_emails'], $account['created_at'], $now, $now]);
        }
        else
        {
            if ($force && Roles::Valid($role))
                $fields['role'] = $role;
            $changed = array_filter($fields, fn($v, $k) => (string)$v !== (string)($local[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
            // "Last seen" here: written at most every few minutes.
            if ($changed !== [] || $local['last_login_at'] === null || $local['last_login_at'] < gmdate('Y-m-d H:i:s', time() - 300))
            {
                $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($changed)));
                $this->db->Run('UPDATE users SET ' . ($sets === '' ? '' : "$sets, ") . 'last_login_at = ?' . ($changed === [] ? '' : ', updated_at = ?') . ' WHERE id = ?',
                    [...array_values($changed), $now, ...($changed === [] ? [] : [$now]), $id]);
            }
        }
        return $this->Find($id);
    }

    /** Fills in a slug for accounts made before slugs existed, and lifts a ban whose time is up. */
    private function Prepare(array $row): array
    {
        if (($row['status'] ?? '') === self::BANNED && $row['banned_until'] !== null && $row['banned_until'] <= Clock::Now())
        {
            $this->Unban((int)$row['id']);
            $row = ['status' => self::ACTIVE, 'ban_reason' => null, 'banned_until' => null, 'banned_at' => null, 'banned_by' => null] + $row;
        }
        if (($row['slug'] ?? null) === null || $row['slug'] === '')
        {
            $row['slug'] = $this->FreeSlug($row['name']);
            $this->db->Run('UPDATE users SET slug = ? WHERE id = ?', [$row['slug'], $row['id']]);
        }
        $row['id'] = (int)$row['id'];
        return $row;
    }

    private function FreeSlug(string $name): string
    {
        $base = Slug::From($name);
        if ($base === 'article')
            $base = 'person';
        return Slug::Unique($base, fn(string $s) => $this->db->Value('SELECT id FROM users WHERE slug = ?', [$s]) !== null);
    }
}
