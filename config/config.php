<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$phpRoot = $projectRoot;

$envInt = static function (string $key, int $default, int $minimum, int $maximum): int {
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_INT);
    if ($parsed === false || $parsed < $minimum || $parsed > $maximum) {
        throw new RuntimeException(sprintf('%s deve ser um inteiro entre %d e %d.', $key, $minimum, $maximum));
    }

    return $parsed;
};

$timeoutValue = getenv('NM_PING_TIMEOUT');
$timeout = $timeoutValue === false || $timeoutValue === '' ? 4.0 : filter_var($timeoutValue, FILTER_VALIDATE_FLOAT);
if ($timeout === false || $timeout < 0.1 || $timeout > 30) {
    throw new RuntimeException('NM_PING_TIMEOUT deve ser um número entre 0.1 e 30 segundos.');
}

$allowedNetworks = array_values(array_filter(array_map(
    'trim',
    explode(',', getenv('NM_ALLOWED_NETWORKS') ?: '127.0.0.0/8')
)));
foreach ($allowedNetworks as $network) {
    [$address, $prefix] = array_pad(explode('/', $network, 2), 2, null);
    $maximumPrefix = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : 128;
    if (filter_var($address, FILTER_VALIDATE_IP) === false
        || ($prefix !== null && (filter_var($prefix, FILTER_VALIDATE_INT) === false || (int) $prefix < 0 || (int) $prefix > $maximumPrefix))) {
        throw new RuntimeException('NM_ALLOWED_NETWORKS contém uma rede ou máscara inválida.');
    }
}

$importDatabaseConfigPath = $phpRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'import-database.php';
$importDatabaseConfig = is_file($importDatabaseConfigPath) ? require $importDatabaseConfigPath : null;

return [
    'paths' => [
        'project_root' => $projectRoot,
        'php_root' => $phpRoot,
        'database' => getenv('NM_DATABASE_PATH') ?: $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'demo' . DIRECTORY_SEPARATOR . 'network-monitor.sqlite',
        'storage' => $phpRoot . DIRECTORY_SEPARATOR . 'storage',
        'logs' => $projectRoot . DIRECTORY_SEPARATOR . 'logs',
        'cache' => $phpRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache',
        'config' => $phpRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'config',
        'frontend' => $projectRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets',
    ],
    'import_database' => is_array($importDatabaseConfig) ? $importDatabaseConfig : null,
    'cameras' => [
        'workbook' => getenv('NM_CAMERA_WORKBOOK') ?: '',
        'header_overrides' => array_filter([
            'name' => getenv('NM_CAMERA_NAME_HEADER') ?: '',
            'ip' => getenv('NM_CAMERA_IP_HEADER') ?: '',
        ]),
    ],
    'monitor' => [
        'interval_seconds' => $envInt('NM_PING_INTERVAL', 1800, 5, 86400),
        'timezone' => getenv('NM_TIMEZONE') ?: 'America/Sao_Paulo',
        'schedule_start' => '08:00',
        'schedule_end' => '16:30',
        'timeout_seconds' => (float) $timeout,
        'max_concurrent' => $envInt('NM_MAX_CONCURRENT_PINGS', 12, 1, 64),
        'batch_size' => $envInt('NM_PING_BATCH_SIZE', 12, 1, 500),
        'dashboard_refresh_ms' => $envInt('NM_DASHBOARD_REFRESH_MS', 30000, 5000, 300000),
        'history_retention_days' => $envInt('NM_HISTORY_RETENTION_DAYS', 365, 1, 3650),
        'allowed_networks' => $allowedNetworks,
        'ping_binary' => getenv('NM_PING_BINARY') ?: (PHP_OS_FAMILY === 'Windows' ? 'ping.exe' : 'ping'),
    ],
    'logging' => [
        'level' => strtoupper(getenv('NM_LOG_LEVEL') ?: 'INFO'),
        'max_file_bytes' => $envInt('NM_LOG_MAX_FILE_BYTES', 10485760, 1024, 1073741824),
        'retention_days' => $envInt('NM_LOG_RETENTION_DAYS', 30, 1, 3650),
        'max_archive_bytes' => $envInt('NM_LOG_MAX_ARCHIVE_BYTES', 52428800, 1048576, 5368709120),
        'slow_request_ms' => $envInt('NM_SLOW_REQUEST_MS', 1000, 1, 300000),
        'slow_query_ms' => $envInt('NM_SLOW_QUERY_MS', 250, 1, 300000),
    ],
    'http' => [
        'host' => getenv('NM_HTTP_HOST') ?: '127.0.0.1',
        'port' => $envInt('NM_HTTP_PORT', 5000, 1, 65535),
        'username' => getenv('NM_HTTP_USERNAME') ?: '',
        'password' => getenv('NM_HTTP_PASSWORD') ?: '',
    ],
    'email' => [
        'smtp_server' => getenv('NM_SMTP_SERVER') ?: '',
        'smtp_port' => $envInt('NM_SMTP_PORT', 587, 1, 65535),
        'smtp_protocol' => strtoupper(getenv('NM_SMTP_PROTOCOL') ?: 'TLS'),
        'smtp_username' => getenv('NM_SMTP_USERNAME') ?: '',
        'smtp_password' => getenv('NM_SMTP_PASSWORD') ?: '',
        'email_from' => getenv('NM_EMAIL_FROM') ?: '',
        'email_from_name' => getenv('NM_EMAIL_FROM_NAME') ?: 'Network Monitor',
        'email_to' => getenv('NM_EMAIL_TO') ?: '',
        'schedule_hour' => $envInt('NM_EMAIL_SCHEDULE_HOUR', 8, 0, 23),
        'schedule_minute' => $envInt('NM_EMAIL_SCHEDULE_MINUTE', 0, 0, 59),
        'enabled' => filter_var(getenv('NM_EMAIL_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
    ],
];
