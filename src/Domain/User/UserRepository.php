<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\Repository;
use App\Core\UtcTime;
use App\Domain\Shared\Page;
use DateTimeImmutable;
use PDO;
use SensitiveParameter;

final class UserRepository extends Repository
{
    private const string COLUMNS = 'id, username, display_name, status, password_expires_at, security_version, row_version, last_login_at';

    public function find(int $id): ?User
    {
        $row = $this->row('SELECT ' . self::COLUMNS . ' FROM users WHERE id = :id', ['id' => $id]);

        return $row === null ? null : self::user($row);
    }

    public function findCredentials(string $username): ?Credentials
    {
        return self::credentials($this->row(
            'SELECT ' . self::COLUMNS . ', password_hash FROM users WHERE username = :username',
            ['username' => $username],
        ));
    }

    public function lockCredentials(int $id): ?Credentials
    {
        return self::credentials($this->row(
            'SELECT ' . self::COLUMNS . ', password_hash FROM users WHERE id = :id FOR UPDATE',
            ['id' => $id],
        ));
    }

    /**
     * Növekvő id sorrendben zárol.
     *
     * @param list<int> $ids
     * @return array<int, User> azonosító → felhasználó
     */
    public function lock(array $ids): array
    {
        [$in, $parameters] = self::in('id', $ids);
        $users = [];
        foreach ($this->execute(
            'SELECT ' . self::COLUMNS . " FROM users WHERE id IN ({$in}) ORDER BY id FOR UPDATE",
            $parameters,
        )->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $users[$row['id']] = self::user($row);
        }

        return $users;
    }

    /** @return list<int> az aktív adminisztrátorok */
    public function activeAdminIds(): array
    {
        return $this->ids(
            "SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
             WHERE r.code = :role AND u.status = 'ACTIVE' ORDER BY u.id",
            ['role' => UserRules::ADMIN],
        );
    }

    /** @return list<Permission> a szerepkörök jogai együtt; a kódban ismeretlen jog nem érvényes */
    public function permissions(int $userId): array
    {
        $codes = $this->execute(
            'SELECT DISTINCT p.code FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id WHERE ur.user_id = :user_id',
            ['user_id' => $userId],
        )->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_filter(array_map(Permission::tryFrom(...), $codes)));
    }

    /** @return list<string> szerepkörkódok */
    public function roles(int $userId): array
    {
        return $this->execute(
            'SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :user_id ORDER BY r.code',
            ['user_id' => $userId],
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<int> */
    public function ownerIds(int $userId): array
    {
        return $this->ids(
            'SELECT owner_id FROM user_owners WHERE user_id = :user_id ORDER BY owner_id',
            ['user_id' => $userId],
        );
    }

    /** @return list<array{id: int, code: string, name: string}> */
    public function allRoles(): array
    {
        return $this->execute('SELECT id, code, name FROM roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array{id: int, code: string, name: string, status: string}> */
    public function allOwners(): array
    {
        return $this->execute('SELECT id, code, name, status FROM owners ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---------------------------------------------------------------- Lista

    /** @return list<User> felhasználónév szerint */
    public function page(?UserStatus $status, ?string $search, Page $page): array
    {
        [$where, $parameters] = self::filter($status, $search);

        return array_map(self::user(...), $this->execute(
            'SELECT ' . self::COLUMNS . " FROM users WHERE {$where}
             ORDER BY username LIMIT {$page->size} OFFSET {$page->offset()}",
            $parameters,
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    public function count(?UserStatus $status, ?string $search): int
    {
        [$where, $parameters] = self::filter($status, $search);

        return (int) $this->row("SELECT COUNT(*) AS user_count FROM users WHERE {$where}", $parameters)['user_count'];
    }

    /** @param list<int> $userIds @return array<int, list<string>> felhasználó → szerepkörkódok */
    public function rolesOf(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        [$in, $parameters] = self::in('id', $userIds);
        $roles = [];
        foreach ($this->execute(
            "SELECT ur.user_id, r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id IN ({$in}) ORDER BY r.code",
            $parameters,
        )->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $roles[$row['user_id']][] = $row['code'];
        }

        return $roles;
    }

    // ---------------------------------------------------------------- Módosítás

    public function add(
        string $username,
        string $displayName,
        #[SensitiveParameter] string $passwordHash,
        DateTimeImmutable $passwordExpiresAt,
    ): int {
        return $this->insert(
            'INSERT INTO users (username, display_name, password_hash, password_is_temporary, password_expires_at)
             VALUES (:username, :display_name, :password_hash, 1, :expires_at)',
            [
                'username' => $username,
                'display_name' => $displayName,
                'password_hash' => $passwordHash,
                'expires_at' => UtcTime::toDatabase($passwordExpiresAt),
            ],
        );
    }

    /** Az admin módosítása. A munkamenetek csak akkor szűnnek meg, ha a jogok is változtak. */
    public function update(int $id, string $displayName, UserStatus $status, bool $endSessions): void
    {
        $this->execute(
            'UPDATE users SET display_name = :display_name, status = :status, row_version = row_version + 1,
                 security_version = security_version + :step WHERE id = :id',
            ['display_name' => $displayName, 'status' => $status->value, 'step' => $endSessions ? 1 : 0, 'id' => $id],
        );
    }

    public function setTemporaryPassword(
        int $id,
        #[SensitiveParameter] string $passwordHash,
        DateTimeImmutable $expiresAt,
    ): void {
        $this->execute(
            'UPDATE users SET password_hash = :password_hash, password_is_temporary = 1, password_expires_at = :expires_at,
                 row_version = row_version + 1, security_version = security_version + 1 WHERE id = :id',
            ['password_hash' => $passwordHash, 'expires_at' => UtcTime::toDatabase($expiresAt), 'id' => $id],
        );
    }

    public function setOwnPassword(int $id, #[SensitiveParameter] string $passwordHash): void
    {
        $this->execute(
            'UPDATE users SET password_hash = :password_hash, password_is_temporary = 0, password_expires_at = NULL,
                 security_version = security_version + 1 WHERE id = :id',
            ['password_hash' => $passwordHash, 'id' => $id],
        );
    }

    /** Ugyanannak a jelszónak erősebb lenyomata: a munkamenetek és a lejárat változatlanok. */
    public function strengthenHash(int $id, #[SensitiveParameter] string $passwordHash): void
    {
        $this->execute(
            'UPDATE users SET password_hash = :password_hash WHERE id = :id',
            ['password_hash' => $passwordHash, 'id' => $id],
        );
    }

    public function recordLogin(int $id, DateTimeImmutable $time): void
    {
        $this->execute(
            'UPDATE users SET last_login_at = :last_login_at WHERE id = :id',
            ['last_login_at' => UtcTime::toDatabase($time), 'id' => $id],
        );
    }

    /** @param list<int> $roleIds */
    public function replaceRoles(int $userId, array $roleIds): void
    {
        $this->execute('DELETE FROM user_roles WHERE user_id = :user_id', ['user_id' => $userId]);
        foreach ($roleIds as $roleId) {
            $this->execute(
                'INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)',
                ['user_id' => $userId, 'role_id' => $roleId],
            );
        }
    }

    /** @param list<int> $ownerIds */
    public function replaceOwners(int $userId, array $ownerIds): void
    {
        $this->execute('DELETE FROM user_owners WHERE user_id = :user_id', ['user_id' => $userId]);
        foreach ($ownerIds as $ownerId) {
            $this->execute(
                'INSERT INTO user_owners (user_id, owner_id) VALUES (:user_id, :owner_id)',
                ['user_id' => $userId, 'owner_id' => $ownerId],
            );
        }
    }

    // ---------------------------------------------------------------- Belső

    /** @return array{string, array<string, string>} */
    private static function filter(?UserStatus $status, ?string $search): array
    {
        $where = ['1 = 1'];
        $parameters = [];
        if ($status !== null) {
            $where[] = 'status = :status';
            $parameters['status'] = $status->value;
        }
        if ($search !== null) {
            $where[] = '(username LIKE :username OR display_name LIKE :display_name)';
            $pattern = '%' . addcslashes($search, '\\%_') . '%';
            $parameters += ['username' => $pattern, 'display_name' => $pattern];
        }

        return [implode(' AND ', $where), $parameters];
    }

    /** @param non-empty-list<int> $values @return array{string, array<string, int>} */
    private static function in(string $prefix, array $values): array
    {
        $parameters = [];
        foreach (array_values($values) as $index => $value) {
            $parameters["{$prefix}{$index}"] = $value;
        }

        return [':' . implode(', :', array_keys($parameters)), $parameters];
    }

    /** @param array<string, mixed>|null $row */
    private static function credentials(#[SensitiveParameter] ?array $row): ?Credentials
    {
        return $row === null ? null : new Credentials(self::user($row), $row['password_hash']);
    }

    /** @param array<string, mixed> $row */
    private static function user(#[SensitiveParameter] array $row): User
    {
        return new User(
            $row['id'],
            $row['username'],
            $row['display_name'],
            UserStatus::from($row['status']),
            UtcTime::fromDatabase($row['password_expires_at']),
            $row['security_version'],
            $row['row_version'],
            UtcTime::fromDatabase($row['last_login_at']),
        );
    }
}
