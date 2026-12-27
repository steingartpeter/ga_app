<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\Clock;
use App\Core\UtcTime;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use PDOException;
use SensitiveParameter;

/**
 * Fiók felvétele és ideiglenes jelszó kiadása; a felület és a parancssori eszköz közös része. A hívó tranzakciójában fut,
 * a jelszót és a költséges lenyomatát a hívó még a tranzakció előtt kéri el.
 */
final readonly class AccountWriter
{
    private const int EXPIRY_HOURS = 72;
    /** Összetéveszthető karakterek (0, o, 1, l, i) nélkül. */
    private const string ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    public function __construct(
        private UserRepository $users,
        private LoginThrottle $throttle,
        private AuditLog $audit,
        private Clock $clock,
    ) {
    }

    /** Négy négyes csoport, összesen kb. 79 bit véletlen. */
    public static function newPassword(): string
    {
        $characters = '';
        for ($i = 0; $i < 16; $i++) {
            $characters .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return implode('-', str_split($characters, 4));
    }

    /**
     * @param Actor|null $actor NULL: parancssori eszköz
     * @param array{list<int>, list<string>, list<int>} $assignment a UserRules::resolve() eredménye
     */
    public function add(
        ?Actor $actor,
        string $username,
        string $displayName,
        array $assignment,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $passwordHash,
    ): IssuedPassword {
        [$roleIds, $roles, $ownerIds] = $assignment;
        $expiresAt = $this->clock->now()->modify('+' . self::EXPIRY_HOURS . ' hours');
        try {
            $id = $this->users->add($username, $displayName, $passwordHash, $expiresAt);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            throw new ConflictException(ErrorCode::UsernameExists, 'Ez a felhasználónév már foglalt.', previous: $e);
        }
        $this->users->replaceRoles($id, $roleIds);
        $this->users->replaceOwners($id, $ownerIds);
        // A név eddig ismeretlen volt, de a zárolása már létezhetett.
        $this->throttle->unlock($username);
        $this->audit->record($actor, null, 'user.create', 'user', $id, new: [
            'username' => $username,
            'display_name' => $displayName,
            'roles' => $roles,
            'owner_ids' => $ownerIds,
        ]);

        return new IssuedPassword($id, $password, $expiresAt);
    }

    /** A zárolt felhasználó új ideiglenes jelszava: a belépési zárolása és minden munkamenete megszűnik. */
    public function resetPassword(
        ?Actor $actor,
        User $user,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $passwordHash,
    ): IssuedPassword {
        $expiresAt = $this->clock->now()->modify('+' . self::EXPIRY_HOURS . ' hours');
        $this->users->setTemporaryPassword($user->id, $passwordHash, $expiresAt);
        $this->throttle->unlock($user->username);
        $this->audit->record($actor, null, 'user.issue_password', 'user', $user->id, new: [
            'expires_at' => UtcTime::toIso($expiresAt),
        ]);

        return new IssuedPassword($user->id, $password, $expiresAt);
    }
}
