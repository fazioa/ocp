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
    'photo_storage' => '/CAMBIA/PERCORSO/PRIVATO/foto-ocp',
    // Impostazioni opzionali di retention automatica (i giorni configurati da interfaccia in app_settings hanno precedenza).
    'retention' => [
        // Impostare > 0 solo dopo aver definito e documentato il periodo approvato (0 = disattivato).
        'position_log_days' => 0,
        'audit_logs_days' => 0,
        'login_attempts_days' => 1,
        'auth_tokens_expired_days' => 1,
        'auto_cleanup_interval_minutes' => 60,
        // Token segreto opzionale (>= 32 caratteri) per invocare POST /api/cron/retention da un cron esterno.
        'cron_token' => '',
    ],
];
