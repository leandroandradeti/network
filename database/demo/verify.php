<?php
declare(strict_types=1);

$databasePath = __DIR__ . DIRECTORY_SEPARATOR . 'network-monitor.sqlite';
if (!is_file($databasePath)) {
    throw new RuntimeException('Base demonstrativa não encontrada. Execute init.php e migrate.php.');
}

$pdo = new PDO('sqlite:' . $databasePath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
if ($integrity !== 'ok') {
    throw new RuntimeException('Falha de integridade SQLite: ' . $integrity);
}

$required = ['devices', 'status_history', 'device_state', 'cameras', 'camera_sync_history'];
foreach ($required as $table) {
    $count = (int) $pdo->query(
        "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($table)
    )->fetchColumn();
    if ($count !== 1) {
        throw new RuntimeException('Tabela ausente: ' . $table);
    }
}

$realAddress = $pdo->query(
    "SELECT COUNT(*) FROM devices
     WHERE device_ip NOT LIKE '127.%'
       AND device_ip NOT LIKE '192.0.2.%'
       AND device_ip NOT LIKE '198.51.100.%'
       AND device_ip NOT LIKE '203.0.113.%'"
)->fetchColumn();
if ((int) $realAddress !== 0) {
    throw new RuntimeException('Encontrado endereço fora dos exemplos reservados ou loopback.');
}

fwrite(STDOUT, "OK: integridade SQLite válida e todos os dispositivos são loopback/documentação." . PHP_EOL);
