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
    // Csak akkor kell, ha a webkiszolgáló előtt fordított proxy áll: a proxy IP-címe.
    // 'security' => ['trusted_proxies' => ['192.0.2.10']],
    'interface' => [
        // Csak LOCAL típusú csatornához kell.
        'local_root' => '',
        // A kulcs a csatorna secret_key mezője. SFTP-nél jelszó vagy titkos kulcs, FTPS-nél jelszó.
        'secrets' => [
            'minta_sftp_jelszoval' => ['password' => 'IDE_A_CSATORNA_JELSZAVA'],
            'minta_sftp_kulccsal' => ['private_key_file' => '/titkos/mappa/kulcs', 'passphrase' => ''],
            // A ca_file csak akkor kell, ha a partner tanúsítványát nem ismert szolgáltató adta ki.
            'minta_ftps' => ['password' => 'IDE_A_CSATORNA_JELSZAVA', 'ca_file' => '/titkos/mappa/partner-ca.pem'],
        ],
    ],
];
