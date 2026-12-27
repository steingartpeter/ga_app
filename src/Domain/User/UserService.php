<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\RetryTransaction;
use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;

/**
 * Felhasználók kezelése, user.manage joggal (spec-03, 3.5).
 *
 * Minden művelet növekvő id sorrendben zárolja a saját, a módosított és az összes aktív admin sorát. Két admin egymást
 * érintő művelete ezért egymás után fut, és a második már az első eredményét látja: aktív admin mindig marad.
 */
final readonly class UserService
{
    public function __construct(
        private TransactionManager $transactions,
        private UserRepository $users,
        private UserRules $rules,
        private AccountWriter $accounts,
        private LoginThrottle $throttle,
        private PasswordHasher $hasher,
        private AuditLog $audit,
    ) {
    }

    /**
     * @param list<string> $roles
     * @param list<int> $ownerIds
     */
    public function createUser(
        Actor $actor,
        string $username,
        string $displayName,
        array $roles,
        array $ownerIds,
    ): IssuedPassword {
        $actor->requireAny(Permission::UserManage);
        $username = Username::from($username);
        $displayName = Input::text($displayName, 'Megjelenített név', 190);
        $password = AccountWriter::newPassword();
        $hash = $this->hasher->hash($password);

        return $this->transactions->run(
            function () use ($actor, $username, $displayName, $roles, $ownerIds, $password, $hash): IssuedPassword {
                $this->lock($actor);

                return $this->accounts->add(
                    $actor,
                    $username,
                    $displayName,
                    $this->rules->resolve($roles, $ownerIds),
                    $password,
                    $hash,
                );
            },
        );
    }

    /**
     * Név, szerepkörök, tulajdonosok. A jogok változása megszünteti a felhasználó munkameneteit.
     *
     * @param int $rowVersion a szerkesztett adatlap változatszáma
     * @param list<string> $roles
     * @param list<int> $ownerIds
     */
    public function updateUser(
        Actor $actor,
        int $userId,
        int $rowVersion,
        string $displayName,
        array $roles,
        array $ownerIds,
    ): void {
        $actor->requireAny(Permission::UserManage);
        $displayName = Input::text($displayName, 'Megjelenített név', 190);

        $this->transactions->run(function () use ($actor, $userId, $rowVersion, $displayName, $roles, $ownerIds): void {
            $user = $this->lock($actor, $userId, $rowVersion);
            [$roleIds, $roles, $ownerIds] = $this->rules->resolve($roles, $ownerIds);
            $old = [
                'display_name' => $user->displayName,
                'roles' => $this->users->roles($userId),
                'owner_ids' => $this->users->ownerIds($userId),
            ];
            $new = ['display_name' => $displayName, 'roles' => $roles, 'owner_ids' => $ownerIds];
            if ($old === $new) {
                return;
            }
            if ($old['roles'] !== $roles) {
                if ($userId === $actor->userId) {
                    throw self::ownAccount('A saját szerepköreit nem módosíthatja.');
                }
                if (!in_array(UserRules::ADMIN, $roles, true)) {
                    $this->assertNotLastAdmin($userId);
                }
                $this->users->replaceRoles($userId, $roleIds);
            }
            if ($old['owner_ids'] !== $ownerIds) {
                $this->users->replaceOwners($userId, $ownerIds);
            }
            $rightsChanged = $old['roles'] !== $roles || $old['owner_ids'] !== $ownerIds;
            $this->users->update($userId, $displayName, $user->status, $rightsChanged);
            $this->audit->record($actor, null, 'user.update', 'user', $userId, old: $old, new: $new);
        });
    }

    public function deactivateUser(Actor $actor, int $userId, int $rowVersion): void
    {
        $this->changeStatus($actor, $userId, $rowVersion, UserStatus::Inactive);
    }

    /** A korábbi jelszó és a hozzárendelések maradnak; a régi munkamenetek nem élednek újra. */
    public function reactivateUser(Actor $actor, int $userId, int $rowVersion): void
    {
        $this->changeStatus($actor, $userId, $rowVersion, UserStatus::Active);
    }

    public function issueTemporaryPassword(Actor $actor, int $userId, int $rowVersion): IssuedPassword
    {
        $actor->requireAny(Permission::UserManage);
        self::assertNotSelf($actor, $userId, 'A saját jelszavát a jelszócsere oldalon módosíthatja.');
        $password = AccountWriter::newPassword();
        $hash = $this->hasher->hash($password);

        return $this->transactions->run(
            function () use ($actor, $userId, $rowVersion, $password, $hash): IssuedPassword {
                $user = $this->lock($actor, $userId, $rowVersion);
                if ($user->status !== UserStatus::Active) {
                    throw self::wrongStatus('Inaktív felhasználónak nem adható jelszó. Előbb állítsa vissza a fiókot.');
                }

                return $this->accounts->resetPassword($actor, $user, $password, $hash);
            },
        );
    }

    /** A belépési zárolás feloldása; ismételhető, és a munkameneteket nem érinti. */
    public function unlockUser(Actor $actor, int $userId): void
    {
        $actor->requireAny(Permission::UserManage);
        // Különben egy őrizetlenül hagyott admin munkamenetből a jelenlegi jelszó korlátlanul próbálgatható lenne.
        self::assertNotSelf($actor, $userId, 'A saját zárolását nem oldhatja fel; 15 perc után magától megszűnik.');

        $this->transactions->run(function () use ($actor, $userId): void {
            $user = $this->lock($actor, $userId);
            $this->throttle->unlock($user->username);
            $this->audit->record($actor, null, 'user.unlock', 'user', $userId);
        });
    }

    private function changeStatus(Actor $actor, int $userId, int $rowVersion, UserStatus $status): void
    {
        $actor->requireAny(Permission::UserManage);
        self::assertNotSelf($actor, $userId, 'A saját fiókját nem inaktiválhatja.');

        $this->transactions->run(function () use ($actor, $userId, $rowVersion, $status): void {
            $user = $this->lock($actor, $userId, $rowVersion);
            if ($user->status === $status) {
                throw self::wrongStatus(
                    $status === UserStatus::Active ? 'A felhasználó már aktív.' : 'A felhasználó már inaktív.',
                );
            }
            if ($status === UserStatus::Inactive) {
                $this->assertNotLastAdmin($userId);
            }
            $this->users->update($userId, $user->displayName, $status, true);
            $this->audit->record(
                $actor,
                null,
                'user.change_status',
                'user',
                $userId,
                old: ['status' => $user->status->value],
                new: ['status' => $status->value],
            );
        });
    }

    /**
     * Zárolás és a zárolás utáni ellenőrzések. Felhasználó megadása nélkül a saját sort adja vissza.
     *
     * @param int|null $rowVersion NULL: a művelet nem függ az adatlap tartalmától
     */
    private function lock(Actor $actor, ?int $userId = null, ?int $rowVersion = null): User
    {
        $locked = $this->users->lock(array_values(array_unique(
            [$actor->userId, $userId ?? $actor->userId, ...$this->users->activeAdminIds()],
        )));
        if (array_diff($this->users->activeAdminIds(), array_keys($locked)) !== []) {
            throw new RetryTransaction('A zárolásra várva új admin került a rendszerbe.');
        }

        // A kérés eleje óta a kérő jogait is elvehették.
        $self = $locked[$actor->userId] ?? null;
        if ($self?->status !== UserStatus::Active
            || ($actor->securityVersion !== null && $actor->securityVersion !== $self->securityVersion)
        ) {
            throw AuthenticationException::sessionRequired();
        }
        $user = $locked[$userId ?? $actor->userId] ?? throw self::notFound();
        if ($rowVersion !== null && $rowVersion !== $user->rowVersion) {
            throw new ConflictException(
                ErrorCode::ConcurrentChange,
                'A felhasználó adatait közben más is módosította. Töltse újra az adatlapot, és ismételje meg a módosítást.',
            );
        }

        return $user;
    }

    /** Az aktív adminok sorai már zároltak. */
    private function assertNotLastAdmin(int $userId): void
    {
        if ($this->users->activeAdminIds() === [$userId]) {
            throw new ConflictException(
                ErrorCode::LastAdmin,
                'Ő az utolsó aktív adminisztrátor: nem inaktiválható, és a szerepköre nem vehető el.',
            );
        }
    }

    private static function assertNotSelf(Actor $actor, int $userId, string $message): void
    {
        if ($actor->userId === $userId) {
            throw self::ownAccount($message);
        }
    }

    private static function ownAccount(string $message): ConflictException
    {
        return new ConflictException(ErrorCode::OwnAccount, $message);
    }

    private static function wrongStatus(string $message): ConflictException
    {
        return new ConflictException(ErrorCode::UserStatusNotAllowed, $message);
    }

    private static function notFound(): NotFoundException
    {
        return new NotFoundException(ErrorCode::UserNotFound, 'A felhasználó nem található.');
    }
}
