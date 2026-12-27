<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/*
 * A kezdőlapok és a fejléc menüpontjai. Csak már működő oldal kerülhet ide. Az elrejtés kényelmi szolgáltatás: a jogot a
 * kiszolgáló minden kérésnél ellenőrzi. A permissions bármelyik eleme elég, és a lista az útvonaléval egyezik.
 */
return [
    'desktop' => [
        [
            'path' => '/users',
            'label' => 'Felhasználók',
            'description' => 'Fiókok felvétele, szerepkörök és tulajdonosok, ideiglenes jelszó, zárolás feloldása.',
            'permissions' => [Permission::UserManage],
        ],
    ],
    'mobile' => [
        [
            'path' => '/m/receiving',
            'label' => 'Átvétel',
            'description' => 'Szállítmányok, kollik beolvasása, tételek készletre vétele.',
            'permissions' => [Permission::ReceiptConfirm],
        ],
    ],
];
