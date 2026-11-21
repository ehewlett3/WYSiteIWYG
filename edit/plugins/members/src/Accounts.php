<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use InvalidArgumentException;
use PDO;

/**
 * Members, groups, invites and reset links. Passwords use the same algorithm
 * choice as the editor accounts (Argon2id when PHP has it, else bcrypt).
 */
final class Accounts
{
    public const MIN_PASSWORD = 10;
    public const USERNAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{2,39}$/';
    public const GROUP_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,39}$/';
    public const STATUSES = ['active', 'pending', 'disabled'];

    /** Hashes of a throwaway password (same cost as real ones) for the unknown-user path. */
    private const DUMMY_ARGON2ID_HASH = '$argon2id$v=19$m=65536,t=4,p=1$MXY5cnJuaHdWVXU2TVR0bA$kCBYf4NtGTWxR5EtLUpftcoWhC/BsyEfF1dJJ7aDqig';
    private const DUMMY_BCRYPT_HASH = '$2y$12$2Y4//kjE4hfXSZmEvMKk/OrE4/5Mw3yUWD5M2JZ/oMPl3lUWsJju6';

    public function __construct(private Runtime $runtime)
    {
    }

    public function runtime(): Runtime
    {
        return $this->runtime;
    }

    private function db(): PDO
    {
        return $this->runtime->pdo();
    }

    // ------------------------------------------------------------ passwords

    public static function hashPassword(string $password): string
    {
        $hash = defined('PASSWORD_ARGON2ID')
            ? password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 1 << 16, 'time_cost' => 4, 'threads' => 1])
            : password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Unable to hash the password.');
        }

        return $hash;
    }

    public static function assertPassword(string $password): void
    {
        if (strlen($password) < self::MIN_PASSWORD) {
            throw new InvalidArgumentException('Passwords must be at least ' . self::MIN_PASSWORD . ' characters long.');
        }
    }

    /** The member for correct local credentials, else null (an unknown user costs as much as a wrong password). */
    public function verifyLocal(string $username, string $password): ?Member
    {
        $row = $this->row('username', $username);
        if ($row === null || $row['source'] !== 'local' || $row['password_hash'] === '') {
            password_verify($password, defined('PASSWORD_ARGON2ID') ? self::DUMMY_ARGON2ID_HASH : self::DUMMY_BCRYPT_HASH);

            return null;
        }
        if (!password_verify($password, (string) $row['password_hash'])) {
            return null;
        }
        if (password_needs_rehash((string) $row['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            // The algorithm choice changed since the hash was made; upgrade it.
            $this->db()->prepare('UPDATE members SET password_hash = ? WHERE id = ?')->execute([self::hashPassword($password), $row['id']]);
        }

        return $this->hydrate($row);
    }

    /** Does the password match this member's stored hash? */
    public function passwordMatches(int $id, string $password): bool
    {
        $row = $this->row('id', $id);

        return $row !== null && $row['password_hash'] !== '' && password_verify($password, (string) $row['password_hash']);
    }

    public function setPassword(int $id, string $password): void
    {
        self::assertPassword($password);
        $this->db()->prepare("UPDATE members SET password_hash = ? WHERE id = ? AND source = 'local'")->execute([self::hashPassword($password), $id]);
    }

    // ------------------------------------------------------------ members

    /**
     * @param array{email?:string, display_name?:string, status?:string, groups?:string[]} $options
     */
    public function create(string $username, string $password, array $options = []): Member
    {
        $username = trim($username);
        self::assertUsername($username);
        self::assertPassword($password);
        $email = trim((string) ($options['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('That email address does not look right.');
        }
        $status = (string) ($options['status'] ?? 'active');
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown member status.');
        }
        if (isset($this->runtime->editors()[strtolower($username)]) || $this->row('username', $username) !== null) {
            throw new InvalidArgumentException('That username is already taken.');
        }
        $groups = $this->resolveGroups((array) ($options['groups'] ?? []));

        $pdo = $this->db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO members (username, email, display_name, password_hash, status, source, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$username, $email, self::clean((string) ($options['display_name'] ?? ''), 80), self::hashPassword($password), $status, 'local', gmdate('Y-m-d H:i:s', $this->runtime->now())]);
            $id = (int) $pdo->lastInsertId();
            $this->writeGroups($id, $groups);
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }

        return $this->find($id) ?? throw new \RuntimeException('The member was not saved.');
    }

    public static function assertUsername(string $username): void
    {
        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            throw new InvalidArgumentException('Usernames are 3 to 40 letters, digits, dots, dashes or underscores.');
        }
    }

    /** First sign-in of an editor: make sure there is a member row for them (no password stored). */
    public function upsertEditor(string $username): Member
    {
        $row = $this->row('username', $username);
        if ($row !== null && $row['source'] !== 'editor') {
            throw new \RuntimeException('That username belongs to a member account.');
        }
        if ($row !== null && (string) $row['username'] !== $username) {
            // Usernames are case-insensitive here but not for editors: never hand one
            // editor the member row of another whose name differs only in case.
            throw new \RuntimeException('That username belongs to another editor account.');
        }
        if ($row === null) {
            $this->db()->prepare("INSERT INTO members (username, status, source, created_at) VALUES (?, 'active', 'editor', ?)")
                ->execute([$username, gmdate('Y-m-d H:i:s', $this->runtime->now())]);
            $row = $this->row('username', $username);
        }

        return $this->hydrate($row ?? throw new \RuntimeException('The editor member was not saved.'));
    }

    public function find(int $id): ?Member
    {
        $row = $this->row('id', $id);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findByUsername(string $username): ?Member
    {
        $row = $this->row('username', $username);

        return $row === null ? null : $this->hydrate($row);
    }

    public function touchLogin(int $id): void
    {
        $this->db()->prepare('UPDATE members SET last_login_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', $this->runtime->now()), $id]);
    }

    /** @param array{display_name?:string, email?:string, status?:string} $fields */
    public function update(int $id, array $fields): void
    {
        $sets = [];
        $values = [];
        if (isset($fields['display_name'])) {
            $sets[] = 'display_name = ?';
            $values[] = self::clean((string) $fields['display_name'], 80);
        }
        if (isset($fields['email'])) {
            $email = trim((string) $fields['email']);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('That email address does not look right.');
            }
            $sets[] = 'email = ?';
            $values[] = $email;
        }
        if (isset($fields['status'])) {
            if (!in_array($fields['status'], self::STATUSES, true)) {
                throw new InvalidArgumentException('Unknown member status.');
            }
            $sets[] = 'status = ?';
            $values[] = $fields['status'];
        }
        if ($sets !== []) {
            $values[] = $id;
            $this->db()->prepare('UPDATE members SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($values);
        }
        if (isset($fields['status']) && $fields['status'] !== 'active') {
            $this->db()->prepare('DELETE FROM sessions WHERE member_id = ?')->execute([$id]);
        }
    }

    public function delete(int $id): void
    {
        $this->db()->prepare('DELETE FROM members WHERE id = ?')->execute([$id]);
    }

    /** @return Member[] */
    public function search(string $query = '', string $status = ''): array
    {
        $sql = 'SELECT * FROM members WHERE 1 = 1';
        $args = [];
        if ($query !== '') {
            $sql .= ' AND (username LIKE ? ESCAPE \'\\\' OR email LIKE ? ESCAPE \'\\\' OR display_name LIKE ? ESCAPE \'\\\')';
            $like = '%' . addcslashes($query, '%_\\') . '%';
            array_push($args, $like, $like, $like);
        }
        if (in_array($status, self::STATUSES, true)) {
            $sql .= ' AND status = ?';
            $args[] = $status;
        }
        $stmt = $this->db()->prepare($sql . ' ORDER BY username COLLATE NOCASE LIMIT 500');
        $stmt->execute($args);

        return array_map(fn(array $row): Member => $this->hydrate($row), $stmt->fetchAll());
    }

    public function count(string $status = ''): int
    {
        if ($status === '') {
            return (int) $this->db()->query('SELECT COUNT(*) FROM members')->fetchColumn();
        }
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM members WHERE status = ?');
        $stmt->execute([$status]);

        return (int) $stmt->fetchColumn();
    }

    // ------------------------------------------------------------ groups

    /** @return array<int, array{name:string, label:string, members:int}> */
    public function groups(): array
    {
        return $this->db()->query('SELECT g.name, g.label, (SELECT COUNT(*) FROM member_groups mg WHERE mg.group_id = g.id) AS members FROM groups g ORDER BY g.name COLLATE NOCASE')->fetchAll();
    }

    /** @return string[] */
    public function groupNames(): array
    {
        return array_column($this->groups(), 'name');
    }

    public function saveGroup(string $name, string $label = ''): void
    {
        $name = strtolower(trim($name));
        if (preg_match(self::GROUP_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Group names are lowercase letters, digits, dashes or underscores (up to 40).');
        }
        $this->db()->prepare('INSERT INTO groups (name, label) VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET label = excluded.label')
            ->execute([$name, self::clean($label, 80)]);
    }

    public function deleteGroup(string $name): void
    {
        if (strtolower($name) === 'editors') {
            throw new InvalidArgumentException('The editors group is built in and cannot be deleted.');
        }
        $this->db()->prepare('DELETE FROM groups WHERE name = ?')->execute([strtolower($name)]);
    }

    /** @param string[] $names existing group names (local members only) */
    public function setGroups(int $memberId, array $names): void
    {
        $groups = $this->resolveGroups($names);
        $pdo = $this->db();
        $pdo->beginTransaction();
        try {
            $this->writeGroups($memberId, $groups);
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    /** @return int[] group ids */
    private function resolveGroups(array $names): array
    {
        $ids = [];
        $stmt = $this->db()->prepare('SELECT id FROM groups WHERE name = ?');
        foreach ($names as $name) {
            $stmt->execute([strtolower(trim((string) $name))]);
            $id = $stmt->fetchColumn();
            if ($id === false) {
                throw new InvalidArgumentException('There is no group "' . $name . '".');
            }
            $ids[(int) $id] = true;
        }

        return array_keys($ids);
    }

    private function writeGroups(int $memberId, array $groupIds): void
    {
        $this->db()->prepare('DELETE FROM member_groups WHERE member_id = ?')->execute([$memberId]);
        $stmt = $this->db()->prepare('INSERT INTO member_groups (member_id, group_id) VALUES (?, ?)');
        foreach ($groupIds as $groupId) {
            $stmt->execute([$memberId, $groupId]);
        }
    }

    // ------------------------------------------------------------ invites & resets

    /** @param string[] $groups @return string the one-time token (only its hash is stored) */
    public function createInvite(array $groups = [], int $days = 7, string $note = ''): string
    {
        $ids = $this->resolveGroups($groups);
        $token = bin2hex(random_bytes(32));
        $now = $this->runtime->now();
        $this->db()->prepare('INSERT INTO invites (token_hash, group_ids, note, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([self::hashToken($token), json_encode($ids), self::clean($note, 120), $now, $now + max(1, $days) * 86400]);

        return $token;
    }

    /** Is this invite token usable right now? @return array{group_ids:int[]}|null */
    public function peekInvite(string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }
        $stmt = $this->db()->prepare('SELECT * FROM invites WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([self::hashToken($token), $this->runtime->now()]);
        $row = $stmt->fetch();

        return $row === false ? null : ['group_ids' => array_map('intval', (array) json_decode((string) $row['group_ids'], true))];
    }

    /** Use an invite exactly once. @return string[]|null the pre-assigned group names, null when unusable */
    public function consumeInvite(string $token): ?array
    {
        $invite = $this->peekInvite($token);
        if ($invite === null) {
            return null;
        }
        $stmt = $this->db()->prepare('UPDATE invites SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([$this->runtime->now(), self::hashToken($token), $this->runtime->now()]);
        if ($stmt->rowCount() !== 1) {
            return null;
        }
        $names = [];
        $lookup = $this->db()->prepare('SELECT name FROM groups WHERE id = ?');
        foreach ($invite['group_ids'] as $id) {
            $lookup->execute([$id]);
            if (($name = $lookup->fetchColumn()) !== false) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /** Give back an invite that was consumed but whose sign-up then failed. */
    public function releaseInvite(string $token): void
    {
        $this->db()->prepare('UPDATE invites SET used_at = NULL WHERE token_hash = ?')->execute([self::hashToken($token)]);
    }

    /** @return array<int, array{id:int, note:string, created_at:int, expires_at:int, used_at:?int}> */
    public function invites(): array
    {
        return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'note' => (string) $r['note'], 'created_at' => (int) $r['created_at'], 'expires_at' => (int) $r['expires_at'], 'used_at' => $r['used_at'] === null ? null : (int) $r['used_at']],
            $this->db()->query('SELECT id, note, created_at, expires_at, used_at FROM invites ORDER BY id DESC LIMIT 50')->fetchAll());
    }

    public function revokeInvite(int $id): void
    {
        $this->db()->prepare('DELETE FROM invites WHERE id = ?')->execute([$id]);
    }

    public function createReset(int $memberId, int $hours = 24): string
    {
        $member = $this->find($memberId);
        if ($member === null || $member->source !== 'local') {
            throw new InvalidArgumentException('Only member accounts with their own password can be reset.');
        }
        $token = bin2hex(random_bytes(32));
        $now = $this->runtime->now();
        $this->db()->prepare('UPDATE resets SET used_at = ? WHERE member_id = ? AND used_at IS NULL')->execute([$now, $memberId]);
        $this->db()->prepare('INSERT INTO resets (token_hash, member_id, created_at, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([self::hashToken($token), $memberId, $now, $now + max(1, $hours) * 3600]);

        return $token;
    }

    public function peekReset(string $token): ?int
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }
        $stmt = $this->db()->prepare('SELECT member_id FROM resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([self::hashToken($token), $this->runtime->now()]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Use a reset link exactly once. @return int|null the member id */
    public function consumeReset(string $token): ?int
    {
        $memberId = $this->peekReset($token);
        if ($memberId === null) {
            return null;
        }
        $stmt = $this->db()->prepare('UPDATE resets SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([$this->runtime->now(), self::hashToken($token), $this->runtime->now()]);

        return $stmt->rowCount() === 1 ? $memberId : null;
    }

    // ------------------------------------------------------------ internals

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function clean(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text));

        return mb_substr($text, 0, $max);
    }

    /** @return array<string, mixed>|null */
    private function row(string $column, int|string $value): ?array
    {
        $stmt = $this->db()->prepare('SELECT * FROM members WHERE ' . ($column === 'id' ? 'id' : 'username') . ' = ?');
        $stmt->execute([$value]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** Build a Member; the groups of editor accounts come live from the editor store. */
    private function hydrate(array $row): Member
    {
        $isAdmin = false;
        $status = (string) $row['status'];
        if ($row['source'] === 'editor') {
            $editorIsAdmin = $this->runtime->editorIsAdmin((string) $row['username']);
            if ($editorIsAdmin === null) {
                $groups = [];
                $status = 'disabled'; // the editor account is gone
            } elseif ($editorIsAdmin) {
                $isAdmin = true;
                $groups = $this->groupNames();
            } else {
                $groups = ['editors'];
            }
        } else {
            $stmt = $this->db()->prepare('SELECT g.name FROM member_groups mg JOIN groups g ON g.id = mg.group_id WHERE mg.member_id = ? ORDER BY g.name');
            $stmt->execute([$row['id']]);
            $groups = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        return new Member((int) $row['id'], (string) $row['username'], (string) $row['email'], (string) $row['display_name'], $status, (string) $row['source'], $groups, $isAdmin, (string) $row['created_at'], $row['last_login_at'] === null ? null : (string) $row['last_login_at']);
    }
}
