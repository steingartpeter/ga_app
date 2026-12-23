<?php

declare(strict_types=1);

/*
 * Másold config/local.php néven, és töltsd ki. A local.php nem kerülhet verziókezelésbe.
 * A felhasználókat a database/setup/01_users.sql hozza létre.
 * Ha a socket ki van töltve, a host és a port nem számít.
 */
return [
    'database' => [
        'app' => [
            'user' => 'ga_app_app',
            'password' => 'IDE_AZ_ALKALMAZAS_JELSZAVA',
        ],
        'migration' => [
            'user' => 'ga_app_migrator',
            'password' => 'IDE_A_MIGRACIOS_JELSZO',
        ],
    ],
];
