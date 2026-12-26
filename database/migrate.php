<?php
declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

try {
    $context = networkMonitorContext();
    fwrite(STDOUT, "Migração concluída sem remover dados históricos.\n");
    fwrite(STDOUT, 'Banco: ' . $context->config['paths']['database'] . PHP_EOL);
} catch (Throwable $exception) {
    networkMonitorLogger()->exception('Falha ao executar a migração via CLI.', $exception, [], 'Database', 'migration_cli_failed', 'database');
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
