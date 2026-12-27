<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/*
 * A kezdőlapok és a fejléc menüpontjai. Csak már működő oldal kerülhet ide. Az elrejtés kényelmi szolgáltatás: a jogot a
 * kiszolgáló minden kérésnél ellenőrzi.
 */
return [
    'desktop' => [
        [
            'path' => '/users',
            'label' => 'Felhasználók',
            'description' => 'Fiókok felvétele, szerepkörök és tulajdonosok, ideiglenes jelszó, zárolás feloldása.',
            'permission' => Permission::UserManage,
        ],
    ],
    'mobile' => [],
];
