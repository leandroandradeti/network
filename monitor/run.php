<?php
declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

try {
    $context = networkMonitorContext();
    $mode = $argv[1] ?? 'once';
    $context->logger->log('INFO', 'MonitorCli', 'cli_started', 'Processo de monitoramento iniciado.', ['mode' => $mode], null, 'started', 'cron');

    if ($mode === 'once') {
        $result = $context->monitor->runCycle();
        fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        $context->logger->log('INFO', 'MonitorCli', 'cli_completed', 'Execução única concluída.', ['mode' => $mode, 'started' => $result['started'] ?? false], null, 'completed', 'cron');
        exit(!($result['started'] ?? false) ? 2 : 0);
    }
    if ($mode === 'loop') {
        $context->monitor->runLoop();
        $context->logger->log('INFO', 'MonitorCli', 'cli_completed', 'Scheduler encerrado.', ['mode' => $mode], null, 'completed', 'cron');
        exit(0);
    }
    if ($mode === 'report') {
        $result = $context->monitor->runReport();
        fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        $context->logger->log('INFO', 'MonitorCli', 'cli_completed', 'Relatório solicitado por CLI concluído.', ['mode' => $mode], null, 'completed', 'cron');
        exit(0);
    }

    fwrite(STDERR, "Uso: php monitor/run.php [once|loop|report]\n");
    $context->logger->log('WARNING', 'MonitorCli', 'invalid_mode', 'Modo CLI inválido.', ['mode' => $mode], null, 'rejected', 'cron');
    exit(64);
} catch (Throwable $exception) {
    if (isset($context)) {
        $context->logger->exception('Falha na execução do monitor CLI.', $exception, ['mode' => $argv[1] ?? 'once'], 'MonitorCli', 'cli_failed', 'cron');
    } else {
        networkMonitorLogger()->exception('Falha na inicialização do monitor CLI.', $exception, ['mode' => $argv[1] ?? 'once'], 'MonitorCli', 'cli_start_failed', 'cron');
    }
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
