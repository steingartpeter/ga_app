<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Core\TransactionManager;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;

/**
 * Az első admin létrehozása és az adminok helyreállítása a kiszolgálón, a bin/create-admin.php számára. Jogot nem
 * ellenőriz: aki a parancsot futtatja, az a config/local.php fájlt is olvashatja. Webről nem érhető el.
 */
final readonly class AdminBootstrap
{
    public function __construct(
        private TransactionManager $transactions,
        private UserRepository $users,
        private UserRules $rules,
        private AccountWriter $accounts,
        private PasswordHasher $hasher,
    ) {
    }

    /** Csak akkor, ha még nincs aktív admin; a továbbiakat a felületen kell felvenni. */
    public function createFirst(string $username, string $displayName): IssuedPassword
    {
        $username = Username::from($username);
        $displayName = Input::text($displayName, 'Megjelenített név', 190);
        $password = AccountWriter::newPassword();
        $hash = $this->hasher->hash($password);

        return $this->transactions->run(function () use ($username, $displayName, $password, $hash): IssuedPassword {
            if ($this->users->activeAdminIds() !== []) {
                throw new ConflictException(
                    ErrorCode::AdminExists,
                    'Már van aktív adminisztrátor. Új felhasználót ő vehet fel; elfelejtett jelszónál: --reset.',
                );
            }

            return $this->accounts->add(
                null,
                $username,
                $displayName,
                $this->rules->resolve([UserRules::ADMIN], []),
                $password,
                $hash,
            );
        });
    }

    /** Új ideiglenes jelszó egy aktív adminnak, ha a felületen senki nem tud segíteni neki. */
    public function resetPassword(string $username): IssuedPassword
    {
        $username = Username::from($username);
        $password = AccountWriter::newPassword();
        $hash = $this->hasher->hash($password);

        return $this->transactions->run(function () use ($username, $password, $hash): IssuedPassword {
            $id = $this->users->findCredentials($username)?->user->id;
            $user = $id === null ? null : ($this->users->lock([$id])[$id] ?? null);
            if ($user === null || !in_array($user->id, $this->users->activeAdminIds(), true)) {
                throw new NotFoundException(ErrorCode::UserNotFound, 'Nincs ilyen nevű aktív adminisztrátor.');
            }

            return $this->accounts->resetPassword(null, $user, $password, $hash);
        });
    }
}
