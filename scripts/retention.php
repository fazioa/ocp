<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Solo esecuzione CLI\n");
}

$configPath = dirname(__DIR__) . '/config/config.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "Configurazione non trovata: $configPath\n");
    exit(1);
}
require $configPath;

$dbCfg = $config['db'];
$pdo = new PDO(
    "mysql:host={$dbCfg['host']};dbname={$dbCfg['name']};charset=utf8mb4",
    $dbCfg['user'],
    $dbCfg['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$hasSettings = (bool)$pdo->query("SHOW TABLES LIKE 'app_settings'")->fetchColumn();
$saved = [];
if ($hasSettings) {
    foreach ($pdo->query('SELECT chiave, valore FROM app_settings')->fetchAll() as $row) {
        $saved[(string)$row['chiave']] = $row['valore'];
    }
}
$cfg = $config['retention'] ?? [];
$getDays = static function (string $dbKey, string $cfgKey, int $default, int $min, int $max) use ($saved, $cfg): int {
    $raw = $saved[$dbKey] ?? ($cfg[$cfgKey] ?? $default);
    return max($min, min($max, (int)$raw));
};

$posDays = $getDays('retention_position_log_days', 'position_log_days', 0, 0, 3650);
$audDays = $getDays('retention_audit_logs_days', 'audit_logs_days', 0, 0, 3650);
$logDays = $getDays('retention_login_attempts_days', 'login_attempts_days', 1, 1, 365);
$tokDays = $getDays('retention_auth_tokens_expired_days', 'auth_tokens_expired_days', 1, 0, 365);

$deleted = ['position_log' => 0, 'audit_logs' => 0, 'login_attempts' => 0, 'auth_tokens_expired' => 0];
if ($posDays > 0) {
    $q = $pdo->prepare('DELETE FROM position_log WHERE data < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1, $posDays, PDO::PARAM_INT);
    $q->execute();
    $deleted['position_log'] = $q->rowCount();
}
if ($audDays > 0) {
    $q = $pdo->prepare('DELETE FROM audit_logs WHERE data < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1, $audDays, PDO::PARAM_INT);
    $q->execute();
    $deleted['audit_logs'] = $q->rowCount();
}
if ($logDays > 0) {
    $q = $pdo->prepare('DELETE FROM login_attempts WHERE tentato_il < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1, $logDays, PDO::PARAM_INT);
    $q->execute();
    $deleted['login_attempts'] = $q->rowCount();
}
if ($tokDays > 0) {
    $q = $pdo->prepare('DELETE FROM auth_tokens WHERE scade_il < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1, $tokDays, PDO::PARAM_INT);
    $q->execute();
    $deleted['auth_tokens_expired'] = $q->rowCount();
}

$ranAt = (string)$pdo->query('SELECT NOW()')->fetchColumn();
if ($hasSettings) {
    $up = $pdo->prepare('INSERT INTO app_settings(chiave, valore) VALUES(?, ?) ON DUPLICATE KEY UPDATE valore = VALUES(valore)');
    $up->execute(['retention_last_run_at', $ranAt]);
    $up->execute(['retention_last_summary', json_encode($deleted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
}

if (array_sum($deleted) > 0) {
    $q = $pdo->prepare('INSERT INTO audit_logs(user_id, azione, tipo_oggetto, oggetto_id, dettagli, ip_hash) VALUES(NULL, ?, ?, NULL, ?, NULL)');
    $q->execute([
        'retention_cron',
        'retention',
        json_encode([
            'deleted' => $deleted,
            'policy' => [
                'position_log_days' => $posDays,
                'audit_logs_days' => $audDays,
                'login_attempts_days' => $logDays,
                'auth_tokens_expired_days' => $tokDays,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
}

echo json_encode(['ran_at' => $ranAt, 'deleted' => $deleted], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
