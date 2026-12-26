<?php
declare(strict_types=1);

use NetworkMonitor\AppContext;
use NetworkMonitor\Api;

$envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
if (is_file($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
        $key = trim($key);
        $value = trim($value);
        if ($key === '' || getenv($key) !== false) {
            continue;
        }
        if (strlen($value) >= 2
            && (($value[0] === '"' && $value[-1] === '"')
                || ($value[0] === "'" && $value[-1] === "'"))) {
            $value = substr($value, 1, -1);
        }
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'NetworkMonitor\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

function networkMonitorContext(): AppContext
{
    static $context = null;
    if ($context === null) {
        $context = new AppContext(require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php');
    }
    return $context;
}

function networkMonitorApi(): Api
{
    return new Api(networkMonitorContext());
}

function networkMonitorLogger(): \NetworkMonitor\Logger
{
    static $logger = null;
    if ($logger === null) {
        $projectRoot = dirname(__DIR__);
        $level = strtoupper(getenv('NM_LOG_LEVEL') ?: 'INFO');
        $logger = new \NetworkMonitor\Logger($projectRoot . DIRECTORY_SEPARATOR . 'logs', [
            'level' => $level,
            'max_file_bytes' => getenv('NM_LOG_MAX_FILE_BYTES') ?: 10485760,
            'retention_days' => getenv('NM_LOG_RETENTION_DAYS') ?: 30,
            'max_archive_bytes' => getenv('NM_LOG_MAX_ARCHIVE_BYTES') ?: 52428800,
        ]);
    }

    return $logger;
}

\NetworkMonitor\ErrorHandler::register(networkMonitorLogger());
