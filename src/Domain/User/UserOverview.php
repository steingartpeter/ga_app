<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\UtcTime;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\Page;
use DateTimeImmutable;

/** A felhasználókezelés lekérdezései, user.manage joggal. Jelszóadatot és lenyomatot nem ad vissza. */
final readonly class UserOverview
{
    public function __construct(private UserRepository $users, private LoginThrottle $throttle)
    {
    }

    /** @return array{users: list<array<string, mixed>>, page: int, size: int, total: int} */
    public function users(Actor $actor, ?UserStatus $status = null, ?string $search = null, Page $page = new Page()): array
    {
        $actor->requireAny(Permission::UserManage);
        $users = $this->users->page($status, $search, $page);
        $roles = $this->users->rolesOf(array_column($users, 'id'));
        $locks = $this->throttle->lockedUntil(array_column($users, 'username'));

        return [
            'users' => array_map(static fn (User $user): array => self::summary(
                $user,
                $roles[$user->id] ?? [],
                $locks[$user->username] ?? null,
            ), $users),
            'page' => $page->number,
            'size' => $page->size,
            'total' => $this->users->count($status, $search),
        ];
    }

    /** @return array<string, mixed> */
    public function user(Actor $actor, int $userId): array
    {
        $actor->requireAny(Permission::UserManage);
        $user = $this->users->find($userId)
            ?? throw new NotFoundException(ErrorCode::UserNotFound, 'A felhasználó nem található.');

        return self::summary(
            $user,
            $this->users->roles($userId),
            $this->throttle->lockedUntil([$user->username])[$user->username] ?? null,
        ) + ['owner_ids' => $this->users->ownerIds($userId), 'version' => $user->rowVersion];
    }

    /** A választható szerepkörök és tulajdonosok. @return array{roles: list<array<string, mixed>>, owners: list<array<string, mixed>>} */
    public function options(Actor $actor): array
    {
        $actor->requireAny(Permission::UserManage);

        return [
            'roles' => array_map(
                static fn (array $role): array => ['code' => $role['code'], 'name' => $role['name']],
                $this->users->allRoles(),
            ),
            'owners' => $this->users->allOwners(),
        ];
    }

    /** @param list<string> $roles @return array<string, mixed> */
    private static function summary(User $user, array $roles, ?DateTimeImmutable $lockedUntil): array
    {
        return [
            'id' => $user->id,
            'username' => $user->username,
            'display_name' => $user->displayName,
            'status' => $user->status->value,
            'roles' => $roles,
            'temporary_password_expires_at' => UtcTime::toIso($user->passwordExpiresAt),
            'locked_until' => UtcTime::toIso($lockedUntil),
            'last_login_at' => UtcTime::toIso($user->lastLoginAt),
        ];
    }
}
