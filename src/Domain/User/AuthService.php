<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\Clock;
use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\BusyException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;
use SensitiveParameter;

/**
 * Belépés, a kérések felhasználójának azonosítása, saját jelszócsere, kilépés.
 *
 * A jelszó ellenőrzése lassú, ezért soha nem fut tranzakcióban: a próbálkozás előtte könyvelődik el, a siker utána, egy
 * új tranzakcióban, ahol a fiók állapota és jelszava újra ellenőrzött.
 */
final readonly class AuthService
{
    public function __construct(
        private TransactionManager $transactions,
        private UserRepository $users,
        private LoginThrottle $throttle,
        private PasswordHasher $hasher,
        private PasswordPolicy $policy,
        private AuditLog $audit,
        private Clock $clock,
    ) {
    }

    public function login(string $username, #[SensitiveParameter] string $password, string $address): CurrentUser
    {
        $username = Username::normalize($username);
        $attempt = $this->throttle->reserve($username, $address);
        $seen = Username::isValid($username) ? $this->users->findCredentials($username) : null;

        // Minden ágon pontosan egy ellenőrzés fut, inaktív és ismeretlen felhasználónál is.
        $user = null;
        if ($this->hasher->verify($password, $seen?->passwordHash) && $seen !== null) {
            $stronger = $this->hasher->needsRehash($seen->passwordHash) ? $this->hasher->hash($password) : null;
            $user = $this->transactions->run(function () use ($seen, $stronger, $attempt, $address): ?User {
                $locked = $this->users->lockCredentials($seen->user->id);
                if ($locked === null
                    || !$locked->user->mayLogIn($this->clock->now())
                    || self::passwordChanged($seen, $locked)
                ) {
                    return null;
                }
                if ($stronger !== null && hash_equals($seen->passwordHash, $locked->passwordHash)) {
                    $this->users->strengthenHash($locked->user->id, $stronger);
                }
                $this->throttle->succeeded($attempt);
                $this->users->recordLogin($locked->user->id, $this->clock->now());
                $this->audit->record(self::identity($locked->user), null, 'auth.login', 'user', $locked->user->id, new: [
                    'address' => $address,
                ]);

                return $locked->user;
            });
        }
        if ($user === null) {
            $this->recordFailure('auth.login_failed', $seen?->user, $attempt, $address);
            throw AuthenticationException::loginFailed();
        }
        try {
            $this->throttle->removeOld();
        } catch (BusyException) {
            // A takarítás a következő belépésnél megismétlődik.
        }

        return $this->withRights($user);
    }

    /** A munkamenet felhasználója friss jogokkal. NULL: megszűnt, inaktív, vagy a munkamenet óta érvénytelenítették. */
    public function currentUser(int $userId, int $securityVersion): ?CurrentUser
    {
        $user = $this->users->find($userId);

        return $user === null || $user->securityVersion !== $securityVersion || !$user->mayLogIn($this->clock->now())
            ? null
            : $this->withRights($user);
    }

    /** @return int az új biztonsági változatszám; a felhasználó minden korábbi munkamenete érvénytelen */
    public function changePassword(
        CurrentUser $current,
        #[SensitiveParameter] string $currentPassword,
        #[SensitiveParameter] string $newPassword,
        string $address,
    ): int {
        $user = $current->user;
        $this->policy->assertAllowed($newPassword, $user->username, $currentPassword);
        $attempt = $this->throttle->reserve($user->username, $address);
        $seen = $this->users->findCredentials($user->username);
        if (!$this->hasher->verify($currentPassword, $seen?->passwordHash)) {
            $this->recordFailure('auth.password_change_failed', $user, $attempt, $address);
            throw new ValidationException(
                ErrorCode::PasswordIncorrect,
                'A jelenlegi jelszó hibás.',
                ['field' => 'current_password'],
            );
        }
        $hash = $this->hasher->hash($newPassword);

        return $this->transactions->run(function () use ($user, $attempt, $hash, $address): int {
            $locked = $this->users->lockCredentials($user->id);
            // Közben az admin új jelszót adhatott, vagy inaktiválhatta a fiókot: az ő módosítása marad érvényben. Minden
            // ilyen változás lépteti a változatszámot; a lenyomat egy párhuzamos belépés erősítése miatt is eltérhet.
            if ($locked === null
                || $locked->user->securityVersion !== $user->securityVersion
                || !$locked->user->mayLogIn($this->clock->now())
            ) {
                throw AuthenticationException::sessionRequired();
            }
            $this->throttle->succeeded($attempt);
            $this->users->setOwnPassword($user->id, $hash);
            $this->audit->record(self::identity($user), null, 'auth.password_change', 'user', $user->id, new: [
                'address' => $address,
            ]);

            return $user->securityVersion + 1;
        });
    }

    public function logout(CurrentUser $current): void
    {
        $this->transactions->run(function () use ($current): void {
            $this->audit->record($current->actor, null, 'auth.logout', 'user', $current->user->id);
        });
    }

    private function withRights(User $user): CurrentUser
    {
        return new CurrentUser($user, new Actor(
            $user->id,
            $this->users->permissions($user->id),
            $this->users->ownerIds($user->id),
            $user->securityVersion,
        ));
    }

    /**
     * Ismeretlen névnél a beírt szöveg nem kerül naplóba, mert jelszó is lehet. A zárolás miatt elutasított további
     * próbálkozás nem naplózott: a napló így kívülről nem árasztható el.
     */
    private function recordFailure(string $action, ?User $user, Reservation $attempt, string $address): void
    {
        $this->transactions->run(function () use ($action, $user, $attempt, $address): void {
            $this->audit->record(null, null, $action, 'user', $user?->id, new: ['address' => $address]);
            if ($attempt->locks) {
                $this->audit->record(null, null, 'auth.lock', 'user', $user?->id, new: ['address' => $address]);
            }
            if ($attempt->fillsAddress) {
                $this->audit->record(null, null, 'auth.address_lock', 'user', null, new: ['address' => $address]);
            }
        });
    }

    /**
     * Az ellenőrzés óta másik jelszót kapott a fiók. Az eltérő lenyomat önmagában nem ezt jelenti: azonos változatszámnál
     * egy párhuzamos belépés ugyanennek a jelszónak a lenyomatát erősítette meg.
     */
    private static function passwordChanged(Credentials $seen, Credentials $locked): bool
    {
        return !hash_equals($seen->passwordHash, $locked->passwordHash)
            && $seen->user->securityVersion !== $locked->user->securityVersion;
    }

    /** Jog nélküli felhasználó a naplóhoz. */
    private static function identity(User $user): Actor
    {
        return new Actor($user->id, []);
    }
}
