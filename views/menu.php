<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/*
 * A kezdőlapok és a fejléc menüpontjai. Csak már működő oldal kerülhet ide. Az elrejtés kényelmi szolgáltatás: a jogot a
 * kiszolgáló minden kérésnél ellenőrzi. A permissions bármelyik eleme elég, és a lista az útvonaléval egyezik.
 * A template csak akkor kell, ha a sablon neve nem a címből adódik; a fejléc ebből jelöli az aktuális menüpontot.
 */
return [
    'desktop' => [
        [
            'path' => '/users',
            'label' => 'Felhasználók',
            'description' => 'Fiókok felvétele, szerepkörök és tulajdonosok, ideiglenes jelszó, zárolás feloldása.',
            'permissions' => [Permission::UserManage],
        ],
        [
            'path' => '/inbound',
            'label' => 'Beérkezések',
            'description' => 'Szállítmányok, kollik és átvételek; eltérések lezárása.',
            'permissions' => [Permission::StockView, Permission::StockViewAll],
        ],
        [
            'path' => '/inbound/pending',
            'template' => 'desktop/inbound-pending',
            'label' => 'Betárolásra vár',
            'description' => 'Megérkezett, de még ki nem pakolt áru, az okmány szerint.',
            'permissions' => [Permission::StockView, Permission::StockViewAll],
        ],
        [
            'path' => '/inbound/files',
            'template' => 'desktop/inbound-files',
            'label' => 'Importfájlok',
            'description' => 'Beérkezett kollilisták állapota és hibái.',
            'permissions' => [Permission::StockView, Permission::StockViewAll],
        ],
        [
            'path' => '/items/new',
            'template' => 'desktop/item-new',
            'label' => 'Új cikk',
            'description' => 'Cikk felvétele egy tulajdonos cikktörzsébe.',
            'permissions' => [Permission::ItemManage, Permission::ItemManageAll],
        ],
    ],
    'mobile' => [
        [
            'path' => '/m/receiving',
            'label' => 'Átvétel',
            'description' => 'Szállítmányok és a lerakott kollik beolvasása.',
            'permissions' => [Permission::ReceiptConfirm],
        ],
        [
            'path' => '/m/unpack',
            'label' => 'Kipakolás',
            'description' => 'Alkatrészek betárolása az átvett kollikból.',
            'permissions' => [Permission::ReceiptConfirm],
        ],
        [
            'path' => '/m/transfers',
            'label' => 'Áthelyezések',
            'description' => 'Teljes készlet átvitele másik standard helyre.',
            'permissions' => [Permission::TransferConfirm, Permission::TransferStart, Permission::TransferManage],
        ],
        [
            'path' => '/m/putaway',
            'label' => 'Betárolás új cikk helyről',
            'description' => 'Maradék áru átvitele a kijelölt standard helyre.',
            'permissions' => [Permission::PutawayConfirm],
        ],
        [
            'path' => '/m/no-fit',
            'label' => '„Nem fér el” jelzések',
            'description' => 'Áru, amely nem fér el a standard helyén, és a kolliban vár.',
            'permissions' => [Permission::PutawayReport, Permission::PutawayResolve],
        ],
        [
            'path' => '/m/new-parts',
            'label' => 'Új cikkek',
            'description' => 'Méretek felvétele és standard hely kijelölése.',
            'permissions' => [Permission::AssignmentCreate],
        ],
        [
            'path' => '/m/blocks',
            'label' => 'Zárolás és feloldás',
            'description' => 'Sérült vagy visszatartott áru zárolása, zárolt áru feloldása.',
            'permissions' => [Permission::TransferConfirm, Permission::StockBlock],
        ],
    ],
];
