<?php
declare(strict_types=1);

$databasePath = __DIR__ . DIRECTORY_SEPARATOR . 'network-monitor.sqlite';
if (!is_file($databasePath)) {
    throw new RuntimeException('Execute primeiro: php database\demo\init.php');
}

$pdo = new PDO('sqlite:' . $databasePath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('PRAGMA journal_mode = WAL');

$devices = [
    ['Core-Router-Demo', '127.0.0.1', 'Router', 'Local demo', '1'],
    ['App-Server-Demo', '127.0.0.2', 'Servers', 'Local demo', '1'],
    ['Workstation-Demo', '127.0.0.3', 'Workstations', 'Local demo', '1'],
    ['Printer-Demo', '127.0.0.4', 'Printers', 'Local demo', '1'],
    ['Core-Switch-Demo', '127.0.0.5', 'Switches', 'Local demo', '1'],
    ['Access-Point-Demo', '127.0.0.6', 'Access Points', 'Local demo', '1'],
    ['Camera-Demo-01', '127.0.0.7', 'CFTV', 'Local demo', '1'],
    ['Camera-Demo-02', '127.0.0.8', 'CFTV', 'Local demo', '1'],
    ['Infrastructure-Demo', '127.0.0.9', 'Infrastructure', 'Local demo', '0'],
];

$pdo->beginTransaction();
$insert = $pdo->prepare(
    'INSERT OR IGNORE INTO devices
     (device_name, device_ip, category, location, enabled, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
);
foreach ($devices as $device) {
    $insert->execute($device);
}

$history = [
    ['127.0.0.1', 'online', 0.42],
    ['127.0.0.2', 'online', 0.51],
    ['127.0.0.3', 'offline', null],
    ['127.0.0.4', 'online', 1.12],
    ['127.0.0.5', 'online', 0.68],
    ['127.0.0.6', 'offline', null],
    ['127.0.0.7', 'online', 0.73],
    ['127.0.0.8', 'online', 0.91],
];
$historyInsert = $pdo->prepare(
    'INSERT INTO status_history (device_ip, status, response_time, checked_at)
     SELECT ?, ?, ?, datetime(CURRENT_TIMESTAMP, printf(\'-%d minutes\', ?))
     WHERE NOT EXISTS (
         SELECT 1 FROM status_history WHERE device_ip = ? AND checked_at >= datetime(CURRENT_TIMESTAMP, \'-5 minutes\')
     )'
);
foreach ($history as $index => $row) {
    $historyInsert->execute([$row[0], $row[1], $row[2], $index * 2, $row[0]]);
}
$pdo->commit();

$pdo->exec(
    'INSERT OR IGNORE INTO cameras
     (device_ip, name, location, sector, manufacturer, model, observations, source, source_identifier, active, source_present, created_at, updated_at)
     SELECT device_ip, device_name, location, \'Demo\', \'Demonstration\', \'Demo Model\', \'Fictitious camera record\', \'demo\', device_ip, 1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
     FROM devices WHERE category = \'CFTV\''
);

$pdo->exec(
    'INSERT OR IGNORE INTO device_state
     (device_ip, status, stable_status, consecutive_failures, consecutive_successes,
      consecutive_degraded, consecutive_healthy, packet_loss_percent, response_time, checked_at)
     SELECT device_ip, \'unknown\', \'unknown\', 0, 0, 0, 0, NULL, NULL, NULL
     FROM devices'
);

fwrite(STDOUT, "Dados fictícios carregados na base demonstrativa." . PHP_EOL);
