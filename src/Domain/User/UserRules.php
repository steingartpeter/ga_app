<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\ValidationException;

/** A szerepkörök és tulajdonosok megengedett összeállítása (spec-03, 2.). Jogot nem szerepkörnév alapján ad senkinek. */
final readonly class UserRules
{
    public const string ADMIN = 'admin';
    private const string OWNER_USER = 'owner_user';
    /** Ezek a szerepkörök hozzárendelt tulajdonos nélkül semmit nem látnának. */
    private const array NEED_OWNER = [self::OWNER_USER, 'purchaser'];

    public function __construct(private UserRepository $users)
    {
    }

    /**
     * @param list<string> $roles
     * @param list<int> $ownerIds
     * @return array{list<int>, list<string>, list<int>} szerepkör-azonosítók, rendezett szerepkörkódok és tulajdonosok
     */
    public function resolve(array $roles, array $ownerIds): array
    {
        $roles = array_values(array_unique($roles));
        $ownerIds = array_values(array_unique($ownerIds));
        sort($roles, SORT_STRING);
        sort($ownerIds);

        if ($roles === []) {
            throw self::rolesNotAllowed('Legalább egy szerepkört meg kell adni.');
        }
        $roleIds = array_column($this->users->allRoles(), 'id', 'code');
        if (array_diff($roles, array_keys($roleIds)) !== []) {
            throw new ValidationException(ErrorCode::InvalidInput, 'Ismeretlen szerepkör.', ['field' => 'roles']);
        }
        if (in_array(self::OWNER_USER, $roles, true) && count($roles) > 1) {
            throw self::rolesNotAllowed('A tulajdonosi felhasználó szerepkör más szerepkörrel nem vonható össze.');
        }
        if ($ownerIds === [] && array_intersect($roles, self::NEED_OWNER) !== []) {
            throw new ValidationException(
                ErrorCode::UserNeedsOwner,
                'A tulajdonosi felhasználóhoz és a beszerzőhöz legalább egy tulajdonost hozzá kell rendelni.',
                ['field' => 'owner_ids'],
            );
        }
        if (array_diff($ownerIds, array_column($this->users->allOwners(), 'id')) !== []) {
            throw new ValidationException(ErrorCode::InvalidInput, 'Ismeretlen tulajdonos.', ['field' => 'owner_ids']);
        }

        return [array_map(static fn (string $code): int => $roleIds[$code], $roles), $roles, $ownerIds];
    }

    private static function rolesNotAllowed(string $message): ValidationException
    {
        return new ValidationException(ErrorCode::UserRolesNotAllowed, $message, ['field' => 'roles']);
    }
}
