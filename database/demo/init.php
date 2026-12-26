<?php
declare(strict_types=1);

$databaseDirectory = __DIR__;
$databasePath = $databaseDirectory . DIRECTORY_SEPARATOR . 'network-monitor.sqlite';
if (!is_dir($databaseDirectory) && !mkdir($databaseDirectory, 0770, true)) {
    throw new RuntimeException('Não foi possível criar database/demo.');
}
if (!is_file($databasePath)) {
    $pdo = new PDO('sqlite:' . $databasePath);
    $pdo->exec(
        'CREATE TABLE devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_name TEXT NOT NULL,
            device_ip TEXT NOT NULL UNIQUE,
            category TEXT NOT NULL,
            location TEXT NULL,
            plant TEXT NULL,
            mac_address TEXT NULL,
            serial TEXT NULL,
            enabled INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE status_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_ip TEXT NOT NULL,
            status TEXT NOT NULL,
            response_time REAL NULL,
            checked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(device_ip) REFERENCES devices(device_ip)
        );
        CREATE INDEX idx_status_history_device_checked ON status_history(device_ip, checked_at DESC, id DESC);'
    );
    fwrite(STDOUT, "Base demonstrativa criada: {$databasePath}" . PHP_EOL);
} else {
    fwrite(STDOUT, "Base demonstrativa já existe: {$databasePath}" . PHP_EOL);
}
