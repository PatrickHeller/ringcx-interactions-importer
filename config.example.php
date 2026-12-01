<?php
// Kopie nach config.php und ausfüllen. config.php wird NICHT versioniert.
return [
    // Die RingCX-Zugangsdaten werden aus der bestehenden Wallboard-Config gelesen (Secrets nicht doppelt speichern).
    'wallboard_config' => '/var/www/wp/wp-content/ringcx-wallboard-config.php',
    // Haupt-Account-ID (steht im Pfad der API) und Sub-Account-ID aus dem RingCX-Admin.
    'rc_account_id'  => '<HAUPTKONTO-ID>', // Hauptkonto
    'sub_account_id' => '<SUB-ACCOUNT-ID>', // Sub-Account
    'time_zone'      => 'Europe/Berlin',
    'window_minutes' => 30,   // Länge des abgefragten Fensters
    'lag_minutes'    => 35,   // Fenster liegt so weit in der Vergangenheit (Medien-Verarbeitung)
    'token_file'     => '/var/lib/ringcx-interactions/token.json',
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=ringcx_interactions;charset=utf8mb4',
        'user' => 'ringcx_import',
        'pass' => '',
    ],
];
