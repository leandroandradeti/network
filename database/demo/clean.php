<?php
declare(strict_types=1);

if (!in_array('--force', $argv, true)) {
    fwrite(STDERR, "Operação cancelada. Use --force para limpar a base demonstrativa." . PHP_EOL);
    exit(2);
}

$databasePath = __DIR__ . DIRECTORY_SEPARATOR . 'network-monitor.sqlite';
if (is_file($databasePath)) {
    foreach ([$databasePath . '-wal', $databasePath . '-shm'] as $sidecar) {
        if (is_file($sidecar)) {
            unlink($sidecar);
        }
    }
    unlink($databasePath);
}
fwrite(STDOUT, "Base demonstrativa limpa." . PHP_EOL);
