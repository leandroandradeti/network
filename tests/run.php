<?php
declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use NetworkMonitor\Database;
use NetworkMonitor\DeviceRepository;
use NetworkMonitor\DeviceCsvImporter;
use NetworkMonitor\DailyLogger;
use NetworkMonitor\EmailService;
use NetworkMonitor\NetworkProbe;
use NetworkMonitor\Api;
use NetworkMonitor\AppContext;
use NetworkMonitor\Logger;
use NetworkMonitor\ErrorHandler;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'network-monitor-test-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700, true)) {
    throw new RuntimeException('Não foi possível criar o diretório de testes.');
}

try {
    $structuredLogPath = $directory . DIRECTORY_SEPARATOR . 'structured-logs';
    $structuredLogger = new Logger($structuredLogPath, [
        'level' => 'DEBUG',
        'max_file_bytes' => 10485760,
        'retention_days' => 30,
        'max_archive_bytes' => 1048576,
    ]);
    $structuredLogger->setRequestContext('request-test-1234', 'correlation-test-1234');
    foreach (['DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL', 'ALERT'] as $level) {
        $structuredLogger->log($level, 'LoggerTest', 'level_test', 'Structured log test.', [
            'smtp_password' => 'secret-smtp-test',
            'Authorization' => 'Bearer secret-bearer-test',
            'details' => 'password=secret-inline-test contact=user@example.test',
        ], 12.5, 'success', 'app');
    }
    $structuredLogger->log('INFO', 'Database', 'test_category', 'Database channel test.', [], null, 'success', 'database');
    try {
        throw new RuntimeException('Controlled failure token=secret-exception-test email=user@example.test');
    } catch (RuntimeException $exception) {
        $structuredLogger->exception('Controlled exception log.', $exception, ['api_token' => 'secret-context-test'], 'LoggerTest', 'controlled_exception');
    }
    ErrorHandler::register($structuredLogger);
    trigger_error('Controlled PHP warning password=secret-warning-test', E_USER_WARNING);
    $structuredFiles = array_merge(
        glob($structuredLogPath . DIRECTORY_SEPARATOR . '*.log') ?: [],
        glob($structuredLogPath . DIRECTORY_SEPARATOR . 'archive' . DIRECTORY_SEPARATOR . '*.log') ?: []
    );
    $structuredContents = implode('', array_map(static fn (string $path): string => (string) file_get_contents($path), $structuredFiles));
    foreach (['secret-smtp-test', 'secret-bearer-test', 'secret-inline-test', 'secret-exception-test', 'secret-context-test', 'secret-warning-test', 'user@example.test'] as $secret) {
        check(!str_contains($structuredContents, $secret), 'Informação sensível não foi mascarada: ' . $secret);
    }
    check(is_file($structuredLogPath . DIRECTORY_SEPARATOR . 'database.log'), 'O canal database.log não foi criado.');
    check(is_file($structuredLogPath . DIRECTORY_SEPARATOR . 'warning.log'), 'O canal warning.log não foi criado.');
    check(is_file($structuredLogPath . DIRECTORY_SEPARATOR . 'error.log'), 'O canal error.log não foi criado.');
    $appLines = file($structuredLogPath . DIRECTORY_SEPARATOR . 'app.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $appRecords = array_map(static fn (string $line): mixed => json_decode($line, true), $appLines ?: []);
    check(count($appRecords) === 10, 'Nem todos os níveis/erros foram gravados como JSON Lines.');
    check(($appRecords[0]['request_id'] ?? null) === 'request-test-1234', 'O request_id não foi associado ao evento.');
    check(($appRecords[0]['correlation_id'] ?? null) === 'correlation-test-1234', 'O correlation_id não foi associado ao evento.');
    check(isset($appRecords[0]['timestamp'], $appRecords[0]['module'], $appRecords[0]['action'], $appRecords[0]['file'], $appRecords[0]['line']), 'Campos de diagnóstico ausentes no evento estruturado.');
    $exceptionRecord = array_values(array_filter($appRecords, static fn (array $record): bool => ($record['action'] ?? '') === 'controlled_exception'))[0] ?? null;
    check(is_array($exceptionRecord) && isset($exceptionRecord['stack_trace'], $exceptionRecord['file'], $exceptionRecord['line']), 'A exceção controlada não contém dados de origem/stack trace.');
    check(count(array_filter($appRecords, static fn (array $record): bool => ($record['action'] ?? '') === 'runtime_error')) === 1, 'O handler PHP não capturou o aviso controlado.');

    $runPhpChild = static function (string $code) use ($directory): array {
        $scriptPath = $directory . DIRECTORY_SEPARATOR . 'php-child-' . bin2hex(random_bytes(6)) . '.php';
        if (file_put_contents($scriptPath, "<?php\n" . $code) === false) {
            throw new RuntimeException('Não foi possível criar o script de teste isolado.');
        }
        $process = proc_open(
            [PHP_BINARY, $scriptPath],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__)
        );
        if (!is_resource($process)) {
            unlink($scriptPath);
            throw new RuntimeException('Não foi possível iniciar o teste isolado dos handlers PHP.');
        }
        try {
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return ['exit_code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
        } finally {
            unlink($scriptPath);
        }
    };
    $bootstrapLiteral = var_export(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php', true);
    $uncaughtLogLiteral = var_export($directory . DIRECTORY_SEPARATOR . 'uncaught-logs', true);
    $uncaughtResult = $runPhpChild(
        'require ' . $bootstrapLiteral . '; '
        . '$logger = new \\NetworkMonitor\\Logger(' . $uncaughtLogLiteral . '); '
        . '\\NetworkMonitor\\ErrorHandler::register($logger); '
        . 'throw new \\RuntimeException("uncaught token=secret-uncaught-test");'
    );
    check($uncaughtResult['exit_code'] !== 0, 'O handler de exceção não tratada retornou sucesso.');
    $uncaughtErrorPath = $directory . DIRECTORY_SEPARATOR . 'uncaught-logs' . DIRECTORY_SEPARATOR . 'error.log';
    check(is_file($uncaughtErrorPath), 'O handler de exceção não criou error.log. STDERR do subprocesso: ' . $uncaughtResult['stderr']);
    $uncaughtLogs = (string) file_get_contents($uncaughtErrorPath);
    check(str_contains($uncaughtLogs, 'uncaught_exception') && !str_contains($uncaughtLogs, 'secret-uncaught-test'), 'A exceção não tratada não foi registrada com mascaramento.');

    $fatalLogLiteral = var_export($directory . DIRECTORY_SEPARATOR . 'fatal-logs', true);
    $fatalResult = $runPhpChild(
        'require ' . $bootstrapLiteral . '; '
        . '$logger = new \\NetworkMonitor\\Logger(' . $fatalLogLiteral . '); '
        . '\\NetworkMonitor\\ErrorHandler::register($logger); '
        . 'ini_set(\'memory_limit\', \'16M\'); str_repeat(\'x\', 32 * 1024 * 1024);'
    );
    check($fatalResult['exit_code'] !== 0, 'O processo com erro fatal não indicou falha.');
    $fatalLogs = (string) file_get_contents($directory . DIRECTORY_SEPARATOR . 'fatal-logs' . DIRECTORY_SEPARATOR . 'error.log');
    check(str_contains($fatalLogs, 'fatal_error'), 'O handler de shutdown não registrou o erro fatal.');

    $rotationPath = $directory . DIRECTORY_SEPARATOR . 'rotation-logs';
    $rotationLogger = new Logger($rotationPath, [
        'level' => 'INFO',
        'max_file_bytes' => 1024,
        'retention_days' => 1,
        'max_archive_bytes' => 1048576,
    ]);
    $rotationLogger->info('First record.', ['padding' => str_repeat('x', 800)]);
    $archiveDirectory = $rotationPath . DIRECTORY_SEPARATOR . 'archive';
    $expiredArchive = $archiveDirectory . DIRECTORY_SEPARATOR . 'expired-test.log';
    file_put_contents($expiredArchive, 'expired');
    touch($expiredArchive, time() - 3 * 86400);
    $rotationLogger->info('Second record.', ['padding' => str_repeat('x', 800)]);
    check((glob($archiveDirectory . DIRECTORY_SEPARATOR . 'app-*.log') ?: []) !== [], 'A rotação por tamanho não criou um arquivo arquivado.');
    check(!is_file($expiredArchive), 'A política de retenção não removeu o arquivo expirado durante a rotação.');

    $databasePath = $directory . DIRECTORY_SEPARATOR . 'fixture.sqlite';
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            enabled INTEGER DEFAULT 1
        )'
    );
    $pdo->exec(
        'CREATE TABLE status_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_ip TEXT NOT NULL,
            status TEXT NOT NULL,
            response_time REAL NULL,
            checked_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(device_ip) REFERENCES devices(device_ip)
        )'
    );
    $pdo->exec('CREATE INDEX idx_status_device_ip ON status_history(device_ip)');
    $pdo->exec('INSERT INTO devices (device_name, device_ip, category, enabled) VALUES (\'Router\', \'127.0.0.2\', \'Network\', 1), (\'Disabled\', \'127.0.0.3\', \'Network\', 0)');
    $pdo->exec('INSERT INTO status_history (device_ip, status, response_time, checked_at) VALUES (\'127.0.0.2\', \'online\', 1.25, CURRENT_TIMESTAMP)');
    $pdo = null;

    $database = new Database($databasePath);
    $database->migrate();
    $repository = new DeviceRepository($database);
    check((int) $database->connection()->query('PRAGMA user_version')->fetchColumn() === 3, 'A migração de incidentes não avançou o schema para a versão 3.');
    $versionOnePath = $directory . DIRECTORY_SEPARATOR . 'version-one.sqlite';
    $versionOnePdo = new PDO('sqlite:' . $versionOnePath);
    $versionOnePdo->exec('CREATE TABLE devices (device_ip TEXT PRIMARY KEY, device_name TEXT NOT NULL, category TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1)');
    $versionOnePdo->exec('CREATE TABLE status_history (id INTEGER PRIMARY KEY, device_ip TEXT NOT NULL, status TEXT NOT NULL, response_time REAL NULL, checked_at TEXT NOT NULL)');
    $versionOnePdo->exec('CREATE TABLE device_state (device_ip TEXT PRIMARY KEY, status TEXT NOT NULL, response_time REAL NULL, checked_at TEXT NULL)');
    $versionOnePdo->exec('PRAGMA user_version = 1');
    $versionOnePdo = null;
    $versionOneDatabase = new Database($versionOnePath);
    $versionOneDatabase->migrate();
    check((int) $versionOneDatabase->connection()->query('PRAGMA user_version')->fetchColumn() === 3, 'A atualização de schema versão 1 não aplicou as migrações aditivas.');
    check((int) $versionOneDatabase->connection()->query('SELECT COUNT(*) FROM sqlite_master WHERE type = \'table\' AND name = \'cameras\'')->fetchColumn() === 1, 'A migração versão 1 não criou a tabela cameras.');
    $csvPath = $directory . DIRECTORY_SEPARATOR . 'devices.csv';
    file_put_contents($csvPath, "\xEF\xBB\xBFdevice_name;device_ip;category;location;enabled\n;127.0.0.4;CFTV;;1\nCamera;127.0.0.4;CFTV;Entrada;1\nIPv6;2001:db8::1;Network;;1\nIPv6 duplicado;2001:0db8:0:0:0:0:0:1;Network;;1\nInvalido;nao-e-ip;Network;;1\n");
    $parsedCsv = DeviceCsvImporter::parse($csvPath);
    check(count($parsedCsv['devices']) === 2, 'O parser CSV não normalizou ou validou os IPs corretamente.');
    check($parsedCsv['devices'][0]['device_ip'] === '127.0.0.4', 'O parser CSV alterou o endereço IPv4.');
    check($parsedCsv['devices'][1]['device_ip'] === '2001:db8::1', 'O parser CSV não normalizou o endereço IPv6.');
    check(count($parsedCsv['duplicates']) === 1 && count($parsedCsv['errors']) === 2, 'O parser CSV não identificou repetições e linhas inválidas corretamente.');
    $router = $repository->findByIp('127.0.0.2');
    check($router !== null && $router['current_status'] === 'online', 'A migração não preservou o status histórico mais recente.');
    check(count($repository->getDevices(true)) === 1, 'A lista deve excluir dispositivos desabilitados.');
    check($repository->getStats()['total_devices'] === 1, 'A estatística de total está incorreta.');
    $database->connection()->prepare(
        'INSERT INTO cameras (device_ip, name, location, sector, source, source_identifier, active, source_present, created_at, updated_at)
         VALUES (:ip, :name, :location, :sector, \'test\', \'fixture:2\', 1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
    )->execute(['ip' => '127.0.0.2', 'name' => 'Camera test', 'location' => 'Entrada', 'sector' => 'P1']);
    $cameraCatalog = new \NetworkMonitor\CameraSyncService(
        $database,
        new \NetworkMonitor\CameraXlsmReader(),
        $structuredLogger,
        '',
        $directory . DIRECTORY_SEPARATOR . 'camera-sync.lock'
    );
    $cameraStats = $cameraCatalog->stats();
    check($cameraStats['total'] === 1 && $cameraStats['online'] === 1, 'Os indicadores CFTV não reutilizam o estado de ping existente.');
    check($repository->getStats()['total_devices'] === 1, 'Os indicadores separados duplicaram o total geral de dispositivos.');

    $sameState = $repository->saveResults([[
        'device_ip' => '127.0.0.2',
        'status' => 'online',
        'response_time' => 1.5,
        'checked_at' => date('Y-m-d H:i:s'),
    ]]);
    check($sameState['transitions'] === 0, 'O mesmo status não deve criar um evento de histórico.');
    check((int) $database->connection()->query('SELECT COUNT(*) FROM status_history')->fetchColumn() === 1, 'Foi gravado um ping individual como evento.');

    $failureResult = [
        'device_ip' => '127.0.0.2',
        'status' => 'offline',
        'response_time' => null,
        'packet_loss_percent' => 100,
        'checked_at' => date('Y-m-d H:i:s'),
    ];
    $suspectedFailure = $repository->saveResults([$failureResult]);
    check($suspectedFailure['transitions'] === 1, 'A primeira falha não foi marcada como suspeita.');
    check($repository->findByIp('127.0.0.2')['current_status'] === 'suspect', 'Uma única falha foi tratada como offline em vez de suspeita.');
    $repository->saveResults([$failureResult]);
    check($repository->findByIp('127.0.0.2')['current_status'] === 'suspect', 'A falha ainda não confirmada mudou o status estável.');
    $transition = $repository->saveResults([$failureResult]);
    check($transition['transitions'] === 1, 'A falha consecutiva confirmada não foi registrada.');
    check($repository->findByIp('127.0.0.2')['current_status'] === 'offline', 'O cache do status atual não foi atualizado.');
    check($cameraCatalog->list(['status' => 'offline'])[0]['last_failure'] !== null, 'A tela CFTV não recuperou a última falha do histórico compartilhado.');
    check((int) $database->connection()->query('SELECT COUNT(*) FROM incidents WHERE status = \'active\' AND type = \'offline\'')->fetchColumn() === 1, 'A indisponibilidade confirmada não abriu exatamente um incidente.');
    check((int) $database->connection()->query('SELECT COUNT(*) FROM notification_queue WHERE event_type = \'offline\'')->fetchColumn() === 1, 'A queda confirmada não gerou uma única notificação pendente.');

    $recoveryResult = [
        'device_ip' => '127.0.0.2',
        'status' => 'online',
        'response_time' => 1.5,
        'packet_loss_percent' => 0,
        'checked_at' => date('Y-m-d H:i:s'),
    ];
    $repository->saveResults([$recoveryResult]);
    check($repository->findByIp('127.0.0.2')['current_status'] === 'recovering', 'A primeira resposta após offline não entrou em recuperação.');
    $repository->saveResults([$recoveryResult]);
    check($repository->findByIp('127.0.0.2')['current_status'] === 'online', 'A segunda resposta consecutiva não confirmou a recuperação.');
    check((int) $database->connection()->query('SELECT COUNT(*) FROM incidents WHERE status = \'resolved\' AND type = \'offline\'')->fetchColumn() === 1, 'A recuperação não encerrou o incidente ativo.');
    check((int) $database->connection()->query('SELECT COUNT(*) FROM notification_queue WHERE event_type = \'recovered\'')->fetchColumn() === 1, 'A recuperação não gerou exatamente uma notificação.');

    $locks = $directory . DIRECTORY_SEPARATOR . 'locks';
    $probe = new NetworkProbe([
        'max_concurrent' => 2,
        'batch_size' => 10,
        'timeout_seconds' => 1,
        'ping_binary' => PHP_OS_FAMILY === 'Windows' ? 'ping.exe' : 'ping',
        'allowed_networks' => ['127.0.0.0/8'],
    ], $locks, new DailyLogger($directory . DIRECTORY_SEPARATOR . 'logs'));
    check($probe->isAllowed('127.0.0.2'), 'A rede autorizada foi rejeitada.');
    check(!$probe->isAllowed('203.0.113.8'), 'Um IP fora das redes autorizadas não foi bloqueado.');
    $responseTimeParser = new ReflectionMethod(NetworkProbe::class, 'responseTime');
    $responseTimeParser->setAccessible(true);
    check($responseTimeParser->invoke($probe, 'Resposta de 192.0.2.31: bytes=32 tempo<1ms TTL=255') === 0.5, 'O parser não interpretou uma resposta inferior a 1 ms em português.');
    check($responseTimeParser->invoke($probe, 'Reply from 192.0.2.48: bytes=32 time=1,5ms TTL=254') === 1.5, 'O parser não interpretou a latência inglesa com separador decimal local.');
    $pingResults = $probe->probeBatch([['device_ip' => '127.0.0.1'], ['device_ip' => '127.0.0.1']]);
    check(count(array_filter($pingResults, static fn (array $result): bool => isset($result['skipped']))) === 1, 'O bloqueio por IP não evitou ping duplicado.');
    $successfulPings = array_values(array_filter($pingResults, static fn (array $result): bool => ($result['status'] ?? '') === 'online'));
    check(count($successfulPings) === 1, 'O ping de loopback não foi concluído com sucesso.');
    check($successfulPings[0]['packet_loss_percent'] === 0.0, 'O probe não registrou corretamente a ausência de perda de pacotes.');

    $email = new EmailService([
        'smtp_server' => '',
        'smtp_port' => 587,
        'smtp_protocol' => 'TLS',
        'smtp_username' => '',
        'smtp_password' => '',
        'email_from' => '',
        'email_from_name' => 'Network Monitor',
        'email_to' => '',
        'schedule_hour' => 8,
        'schedule_minute' => 0,
        'enabled' => false,
    ], $directory . DIRECTORY_SEPARATOR . 'config', new DailyLogger($directory . DIRECTORY_SEPARATOR . 'logs'));
    $emailConfig = $email->saveConfig(['smtp_password' => 'private-test-value', 'enabled' => false]);
    check($emailConfig['smtp_password'] === '', 'A senha SMTP foi exposta pela API de configuração.');
    check($emailConfig['password_configured'] === true, 'A API não informou se existe uma senha configurada.');

    $context = new AppContext([
        'paths' => [
            'database' => $databasePath,
            'storage' => $directory . DIRECTORY_SEPARATOR . 'app-storage',
            'logs' => $directory . DIRECTORY_SEPARATOR . 'app-storage' . DIRECTORY_SEPARATOR . 'logs',
            'cache' => $directory . DIRECTORY_SEPARATOR . 'app-storage' . DIRECTORY_SEPARATOR . 'cache',
            'config' => $directory . DIRECTORY_SEPARATOR . 'app-storage' . DIRECTORY_SEPARATOR . 'config',
            'frontend' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets',
        ],
        'cameras' => [
            'workbook' => '',
            'python_binary' => 'python.exe',
            'reader_script' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'read_xlsm.py',
            'header_overrides' => [],
        ],
        'monitor' => [
            'interval_seconds' => 1800,
            'timeout_seconds' => 1,
            'max_concurrent' => 2,
            'batch_size' => 10,
            'dashboard_refresh_ms' => 30000,
            'history_retention_days' => 365,
            'timezone' => 'America/Sao_Paulo',
            'schedule_start' => '08:00',
            'schedule_end' => '16:30',
            'allowed_networks' => ['127.0.0.0/8'],
            'ping_binary' => PHP_OS_FAMILY === 'Windows' ? 'ping.exe' : 'ping',
        ],
        'email' => [
            'smtp_server' => '',
            'smtp_port' => 587,
            'smtp_protocol' => 'TLS',
            'smtp_username' => '',
            'smtp_password' => '',
            'email_from' => '',
            'email_from_name' => 'Network Monitor',
            'email_to' => '',
            'schedule_hour' => 8,
            'schedule_minute' => 0,
            'enabled' => false,
        ],
        'http' => ['username' => 'monitor-test', 'password' => 'secret-http-test'],
    ]);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/api/dashboard';
    $_SERVER['HTTP_X_REQUEST_ID'] = 'request-api-test-0001';
    $_SERVER['HTTP_X_CORRELATION_ID'] = 'correlation-api-test-0001';
    ob_start();
    (new Api($context))->handle();
    $unauthorized = json_decode((string) ob_get_clean(), true);
    check(http_response_code() === 401, 'A falha de autenticação não retornou HTTP 401.');
    check(isset($unauthorized['error']), 'A resposta de autenticação recusada está incorreta.');

    http_response_code(200);
    $_SERVER['PHP_AUTH_USER'] = 'monitor-test';
    $_SERVER['PHP_AUTH_PW'] = 'secret-http-test';
    $_SERVER['HTTP_X_REQUEST_ID'] = 'request-api-test-0002';
    ob_start();
    (new Api($context))->handle();
    $dashboard = json_decode((string) ob_get_clean(), true);
    check(($dashboard['stats']['total_devices'] ?? null) === 1, 'A rota combinada do dashboard retornou dados incorretos.');
    check(($dashboard['camera_stats']['total'] ?? null) === 1, 'O dashboard não trouxe os indicadores CFTV separados.');
    check(isset($dashboard['categories']['Network']) && count($dashboard['devices']) === 1, 'A rota do dashboard omitiu categorias ou dispositivos.');

    $_SERVER['REQUEST_URI'] = '/api/cameras';
    $_SERVER['HTTP_X_REQUEST_ID'] = 'request-api-cameras-0001';
    http_response_code(200);
    ob_start();
    (new Api($context))->handle();
    $cameraResponse = json_decode((string) ob_get_clean(), true);
    check(($cameraResponse['stats']['total'] ?? null) === 1 && count($cameraResponse['cameras'] ?? []) === 1, 'A API CFTV não retornou o inventário e status atuais.');
    check(($cameraResponse['cameras'][0]['last_failure'] ?? null) !== null, 'A API CFTV omitiu a última falha de ping.');

    $_SERVER['SCRIPT_NAME'] = '/network/index.php';
    $_SERVER['REQUEST_URI'] = '/network/api/dashboard';
    $_SERVER['HTTP_X_REQUEST_ID'] = 'request-api-subpath-0001';
    http_response_code(200);
    ob_start();
    (new Api($context))->handle();
    $subpathDashboard = json_decode((string) ob_get_clean(), true);
    check(($subpathDashboard['stats']['total_devices'] ?? null) === 1, 'A API não removeu o prefixo do subdiretório /network/.');

    $_SERVER['REQUEST_URI'] = '/network/api/devices/export.csv';
    $_SERVER['HTTP_X_REQUEST_ID'] = 'request-export-test-0001';
    http_response_code(200);
    ob_start();
    (new Api($context))->handle();
    $exportedCsv = (string) ob_get_clean();
    check(str_starts_with($exportedCsv, "\xEF\xBB\xBF"), 'A exportação CSV não inclui BOM UTF-8 para compatibilidade com Excel: ' . bin2hex(substr($exportedCsv, 0, 80)));
    check(str_contains($exportedCsv, 'device_name;device_ip;category') && str_contains($exportedCsv, 'Router;127.0.0.2;Network') && str_contains($exportedCsv, 'Disabled;127.0.0.3;Network'), 'A exportação CSV não contém todos os dispositivos, inclusive os ocultos.');

    $scheduleCases = [
        ['2026-12-03 07:59:00', '2026-12-03 08:00:00'],
        ['2026-12-03 08:00:00', '2026-12-03 08:00:00'],
        ['2026-12-03 08:01:00', '2026-12-03 08:30:00'],
        ['2026-12-03 16:00:00', '2026-12-03 16:00:00'],
        ['2026-12-03 16:30:00', '2026-12-03 16:30:00'],
        ['2026-12-03 16:31:00', '2026-12-04 08:00:00'],
    ];
    foreach ($scheduleCases as [$currentTime, $expectedTime]) {
        $status = $context->monitor->schedulerStatus(new DateTimeImmutable($currentTime, new DateTimeZone('America/Sao_Paulo')));
        $nextPing = new DateTimeImmutable($status['jobs'][0]['next_run_time']);
        check(
            $nextPing->format('Y-m-d H:i:s') === $expectedTime
                && $nextPing->format('P') === '-03:00',
            'A próxima execução do ping está incorreta para ' . $currentTime . '.'
        );
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/network/api/email/send-report';
    $_SERVER['HTTP_X_REQUEST_ID'] = 'request-email-disabled-0001';
    http_response_code(200);
    ob_start();
    (new Api($context))->handle();
    $reportResponse = json_decode((string) ob_get_clean(), true);
    check(http_response_code() === 409, 'O envio de relatório desabilitado não retornou HTTP 409.');
    check(str_contains((string) ($reportResponse['error'] ?? ''), 'desabilitado'), 'A resposta não explicou que o envio de relatório está desabilitado.');

    $authenticationLogs = (string) file_get_contents($context->config['paths']['logs'] . DIRECTORY_SEPARATOR . 'authentication.log');
    $apiLogs = (string) file_get_contents($context->config['paths']['logs'] . DIRECTORY_SEPARATOR . 'api.log');
    check(str_contains($authenticationLogs, 'authentication_failed'), 'A tentativa de autenticação recusada não foi registrada.');
    check(!str_contains($authenticationLogs, 'secret-http-test'), 'A senha HTTP foi registrada.');
    check(str_contains($apiLogs, 'request-api-test-0002') && str_contains($apiLogs, 'correlation-api-test-0001'), 'A requisição HTTP perdeu os identificadores de rastreamento.');
    check(is_file($context->config['paths']['logs'] . DIRECTORY_SEPARATOR . 'database.log'), 'As operações SQLite não foram registradas no canal database.');

    fwrite(STDOUT, "OK: migração preservada, cache, eventos, filtros, ping local, locks, API e segredo SMTP.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . PHP_EOL);
    throw $exception;
} finally {
    unset($database, $repository, $pdo, $context, $email, $probe);
    unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME'], $_SERVER['HTTP_X_REQUEST_ID'], $_SERVER['HTTP_X_CORRELATION_ID'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}
