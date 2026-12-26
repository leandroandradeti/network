<?php
declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

try {
    $result = networkMonitorContext()->cameras->sync(false);
    if (($result['skipped'] ?? false) === true) {
        fwrite(STDOUT, "Planilha sem alterações; sincronização ignorada.\n");
        exit(0);
    }
    fwrite(STDOUT, sprintf(
        "Câmeras importadas: %d; atualizadas: %d; ignoradas: %d; erros: %d.\n",
        $result['imported'],
        $result['updated'],
        $result['ignored'],
        $result['error_count']
    ));
    exit($result['error_count'] > 0 ? 2 : 0);
} catch (Throwable $exception) {
    networkMonitorLogger()->exception('Falha ao sincronizar câmeras via CLI.', $exception, [], 'CameraSyncService', 'camera_sync_cli_failed', 'database');
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
