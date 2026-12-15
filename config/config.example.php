<?php
// Copiare in una cartella NON pubblica come config.php.
$config = [
    'app' => [
        'base_url' => 'https://ocp.CAMBIA-DOMINIO.it',
        'token_days' => 14,
        'allow_operator_pin_create' => false,
        'poll_seconds' => 8,
        'timezone' => 'Europe/Rome',
        'max_photo_bytes' => 8 * 1024 * 1024,
        // Stringa casuale lunga, usata per pseudonimizzare IP nei log.
        'audit_hash_key' => 'CAMBIA_CON_SEGRETO_CASUALE_LUNGO',
        'login_max_attempts' => 8,
        'login_window_minutes' => 15,
    ],
    'db' => [
        'host' => 'CAMBIA_HOST_MYSQL',
        'name' => 'CAMBIA_DATABASE',
        'user' => 'CAMBIA_UTENTE',
        'pass' => 'CAMBIA_PASSWORD',
    ],
    // Percorso assoluto fuori dalla document root.
    'photo_storage' => '/CAMBIA/PERCORSO/PRIVATO/foto-osservazione',
];
