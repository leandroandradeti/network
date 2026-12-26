<?php
declare(strict_types=1);

namespace NetworkMonitor;

use PDOException;
use Throwable;

final class Api
{
    public function __construct(private readonly AppContext $context)
    {
    }

    public function handle(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Cache-Control: no-store');

        $requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
        if (!is_string($requestId) || preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $requestId) !== 1) {
            $requestId = bin2hex(random_bytes(16));
        }
        $correlationId = $_SERVER['HTTP_X_CORRELATION_ID'] ?? null;
        if (!is_string($correlationId) || preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $correlationId) !== 1) {
            $correlationId = null;
        }
        $this->context->logger->setRequestContext($requestId, $correlationId);
        header('X-Request-Id: ' . $requestId);
        $startedAt = hrtime(true);
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (str_ends_with($scriptName, '/public/index.php')) {
            $basePath = substr($scriptName, 0, -strlen('/public/index.php'));
        } elseif (str_ends_with($scriptName, '/index.php')) {
            $basePath = substr($scriptName, 0, -strlen('/index.php'));
        } else {
            $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        }
        if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath)) ?: '/';
        }

        try {
            if (!$this->authorized()) {
                header('WWW-Authenticate: Basic realm="Network Monitor"');
                $this->context->logger->log('WARNING', 'Authentication', 'authentication_failed', 'Credenciais HTTP inválidas ou ausentes.', [
                    'method' => $method,
                    'route' => $path,
                ], null, 'denied', 'authentication');
                $this->json(['error' => 'Autenticação necessária.'], 401);
                return;
            }
            if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
                && isset($_SERVER['HTTP_ORIGIN'])
                && !$this->isSameOriginRequest()) {
                $this->context->logger->log('WARNING', 'Api', 'cross_origin_write_blocked', 'Operação de escrita bloqueada por origem externa.', [
                    'method' => $method,
                    'route' => $path,
                ], null, 'blocked', 'security');
                $this->json(['error' => 'Operação de escrita rejeitada por origem externa.'], 403);
                return;
            }

            if ($path === '/' && $method === 'GET') {
                $this->serveStatic('index.html');
                return;
            }
            if ($path !== '/api' && !str_starts_with($path, '/api/')) {
                $staticPath = ltrim($path, '/');
                if (str_starts_with($staticPath, 'assets/')) {
                    $staticPath = substr($staticPath, strlen('assets/'));
                }
                $this->serveStatic($staticPath);
                return;
            }
            if ($path === '/api/health' && $method === 'GET') {
                $count = $this->context->database->measure(
                    'health_check',
                    static fn (\PDO $pdo): int => (int) $pdo->query('SELECT COUNT(*) FROM devices')->fetchColumn()
                );
                $this->json([
                    'status' => 'healthy',
                    'devices_count' => $count,
                    'scheduler_running' => $this->context->monitor->schedulerStatus()['running'],
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if ($path === '/api/stats' && $method === 'GET') {
                $this->json($this->context->devices->getStats());
                return;
            }
            if ($path === '/api/dashboard' && $method === 'GET') {
                $this->json([
                    'stats' => $this->context->devices->getStats(),
                    'camera_stats' => $this->context->cameras->stats(),
                    'categories' => $this->context->devices->getCategories(),
                    'devices' => $this->context->devices->getDevices(true),
                    'refresh_interval_ms' => $this->context->config['monitor']['dashboard_refresh_ms'],
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if ($path === '/api/cameras' && $method === 'GET') {
                $filters = [];
                foreach (['name', 'ip', 'sector', 'location', 'manufacturer', 'status'] as $key) {
                    $filters[$key] = isset($_GET[$key]) ? (string) $_GET[$key] : '';
                }
                $this->json([
                    'stats' => $this->context->cameras->stats(),
                    'filters' => $this->context->cameras->filters(),
                    'cameras' => $this->context->cameras->list($filters),
                    'history' => $this->context->cameras->history(),
                    'can_sync' => true,
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if ($path === '/api/cameras/sync' && $method === 'POST') {
                if (!$this->isSameOriginRequest()) {
                    $this->json(['error' => 'A sincronização só pode ser iniciada pela própria origem do Network Monitor.'], 403);
                    return;
                }
                try {
                    $result = $this->context->cameras->sync();
                } catch (\RuntimeException $exception) {
                    $this->context->logger->log(
                        'WARNING',
                        'CameraSyncService',
                        'camera_sync_unavailable',
                        $exception->getMessage(),
                        [],
                        null,
                        'unavailable',
                        'file_system'
                    );
                    $this->json(['error' => $exception->getMessage()], 503);
                    return;
                }
                $this->json(['success' => true, ...$result, 'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM)]);
                return;
            }
            if ($path === '/api/categories' && $method === 'GET') {
                $this->json([
                    'categories' => $this->context->devices->getCategories(),
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if ($path === '/api/devices' && $method === 'GET') {
                $devices = $this->context->devices->getDevices(
                    true,
                    null,
                    isset($_GET['search']) ? (string) $_GET['search'] : (isset($_GET['q']) ? (string) $_GET['q'] : null),
                    isset($_GET['status']) ? (string) $_GET['status'] : null
                );
                $this->json(['total' => count($devices), 'devices' => $devices, 'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM)]);
                return;
            }
            if ($path === '/api/devices/export.csv' && $method === 'GET') {
                $this->exportDevicesCsv();
                return;
            }
            if ($path === '/api/devices/import-csv' && $method === 'POST') {
                if ($this->context->deviceCsvImporter === null) {
                    $this->json(['error' => $this->context->deviceCsvImportUnavailableReason ?? 'Importação CSV indisponível.'], 503);
                    return;
                }
                $upload = $_FILES['devices_csv'] ?? null;
                if (!is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    $this->json(['error' => 'Selecione um arquivo CSV válido para importar.'], 400);
                    return;
                }
                if (!is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
                    $this->json(['error' => 'O arquivo recebido não é um upload válido.'], 400);
                    return;
                }
                $result = $this->context->deviceCsvImporter->import((string) $upload['tmp_name']);
                $this->json([
                    'success' => true,
                    'message' => sprintf(
                        '%d dispositivo(s) incluído(s), %d IP(s) repetido(s) ignorado(s), %d linha(s) inválida(s).',
                        $result['inserted'],
                        $result['duplicates'],
                        $result['invalid']
                    ),
                    ...$result,
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if ($path === '/api/devices/disabled' && $method === 'GET') {
                $devices = $this->context->devices->getDevices(false);
                $this->json(['total' => count($devices), 'devices' => $devices, 'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM)]);
                return;
            }
            if ($path === '/api/devices/batch-toggle' && $method === 'POST') {
                $body = $this->requestJson();
                $ips = $body['device_ips'] ?? null;
                $enabled = $body['enabled'] ?? null;
                if (!is_array($ips) || $ips === [] || count($ips) > 500 || !in_array($enabled, [0, 1, false, true], true)) {
                    $this->json(['error' => 'Informe até 500 IPs e enabled igual a 0 ou 1.'], 400);
                    return;
                }
                foreach ($ips as $ip) {
                    if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                        $this->json(['error' => 'A lista contém um endereço IP inválido.'], 400);
                        return;
                    }
                }
                $updated = $this->context->devices->setEnabled(array_values(array_unique($ips)), (bool) $enabled);
                $this->json([
                    'updated' => $updated,
                    'enabled' => (int) (bool) $enabled,
                    'message' => sprintf('%d dispositivo(s) atualizado(s).', $updated),
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if (preg_match('#^/api/category/(.+)$#', $path, $matches) === 1 && $method === 'GET') {
                $category = rawurldecode($matches[1]);
                $devices = $this->context->devices->getDevices(true, $category);
                $online = count(array_filter($devices, static fn (array $device): bool => $device['current_status'] === 'online'));
                $this->json([
                    'category' => $category,
                    'total' => count($devices),
                    'online' => $online,
                    'offline' => count($devices) - $online,
                    'error' => 0,
                    'devices' => $devices,
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if (preg_match('#^/api/device/([^/]+)/toggle-enabled$#', $path, $matches) === 1 && $method === 'POST') {
                $ip = rawurldecode($matches[1]);
                $device = $this->context->devices->findByIp($ip);
                if ($device === null) {
                    $this->json(['error' => 'Dispositivo não encontrado.'], 404);
                    return;
                }
                $enabled = (int) $device['enabled'] !== 1;
                $this->context->devices->setEnabled([$ip], $enabled);
                $this->json([
                    'device_ip' => $ip,
                    'enabled' => (int) $enabled,
                    'message' => $enabled ? 'Dispositivo habilitado.' : 'Dispositivo desabilitado.',
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if (preg_match('#^/api/device/([^/]+)/history$#', $path, $matches) === 1 && $method === 'GET') {
                $ip = rawurldecode($matches[1]);
                $device = $this->context->devices->findByIp($ip);
                if ($device === null) {
                    $this->json(['error' => 'Dispositivo não encontrado.'], 404);
                    return;
                }
                $hours = filter_var($_GET['hours'] ?? 24, FILTER_VALIDATE_INT);
                if ($hours === false || $hours < 1 || $hours > 8760) {
                    $this->json(['error' => 'O parâmetro hours deve estar entre 1 e 8760.'], 400);
                    return;
                }
                $this->json([
                    'device_name' => $device['device_name'],
                    'device_ip' => $ip,
                    'history' => $this->context->devices->getHistory($ip, $hours),
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if (preg_match('#^/api/device/([^/]+)/ping$#', $path, $matches) === 1 && $method === 'POST') {
                $this->json([
                    'device_ip' => rawurldecode($matches[1]),
                    'result' => $this->context->monitor->pingOne(rawurldecode($matches[1])),
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if (preg_match('#^/api/device/([^/]+)/ip$#', $path, $matches) === 1 && $method === 'PUT') {
                if (!$this->isSameOriginRequest()) {
                    $this->json(['error' => 'O IP só pode ser alterado pela própria origem do Network Monitor.'], 403);
                    return;
                }
                $input = $this->requestJson();
                $newIp = $input['device_ip'] ?? null;
                if (!is_string($newIp) || filter_var($newIp, FILTER_VALIDATE_IP) === false) {
                    throw new \InvalidArgumentException('Informe um endereço IPv4 ou IPv6 válido.');
                }

                $currentIp = rawurldecode($matches[1]);
                $device = $this->context->monitor->updateDeviceIp($currentIp, $newIp);
                $this->json([
                    'success' => true,
                    'old_device_ip' => $currentIp,
                    'device' => $device,
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if (preg_match('#^/api/device/([^/]+)$#', $path, $matches) === 1 && $method === 'GET') {
                $device = $this->context->devices->findByIp(rawurldecode($matches[1]));
                if ($device === null) {
                    $this->json(['error' => 'Dispositivo não encontrado.'], 404);
                    return;
                }
                $this->json(['device' => $device, 'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM)]);
                return;
            }
            if ($path === '/api/scheduler/status' && $method === 'GET') {
                $this->json($this->context->monitor->schedulerStatus());
                return;
            }
            if ($path === '/api/scheduler/start' && $method === 'POST') {
                $this->context->monitor->setSchedulerEnabled(true);
                $this->json(['message' => 'Monitoramento habilitado.', 'status' => $this->context->monitor->schedulerStatus()]);
                return;
            }
            if ($path === '/api/scheduler/stop' && $method === 'POST') {
                $this->context->monitor->setSchedulerEnabled(false);
                $this->json(['message' => 'Monitoramento pausado; o ciclo em andamento será concluído.', 'status' => $this->context->monitor->schedulerStatus()]);
                return;
            }
            if ($path === '/api/email/config' && $method === 'GET') {
                $this->json(['success' => true, 'config' => $this->context->email->getConfig(), 'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM)]);
                return;
            }
            if ($path === '/api/email/config' && in_array($method, ['POST', 'PUT'], true)) {
                $config = $this->context->email->saveConfig($this->requestJson());
                $this->json(['success' => true, 'message' => 'Configuração salva.', 'config' => $config, 'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM)]);
                return;
            }
            if ($path === '/api/email/config/reset' && $method === 'POST') {
                $this->json([
                    'success' => true,
                    'message' => 'Configuração local de email removida.',
                    'config' => $this->context->email->resetConfig(),
                    'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ]);
                return;
            }
            if ($path === '/api/email/test' && $method === 'POST') {
                try {
                    $this->json($this->context->email->testConnection());
                } catch (Throwable $exception) {
                    $this->context->logger->exception('Falha no teste de conexão SMTP.', $exception, [], 'EmailService', 'smtp_test_failed', 'email');
                    $this->json(['success' => false, 'message' => $exception->getMessage()], 503);
                }
                return;
            }
            if ($path === '/api/email/send-report' && $method === 'POST') {
                if (!$this->context->email->getConfig()['enabled']) {
                    $this->json([
                        'error' => 'O envio de relatórios está desabilitado. Configure e ative o email antes de enviar.',
                    ], 409);
                    return;
                }
                $this->json($this->context->monitor->runReport());
                return;
            }

            if ($path === '/api' || str_starts_with($path, '/api/')) {
                $this->json(['error' => 'Endpoint não encontrado.'], 404);
                return;
            }

            $this->json(['error' => 'Método não permitido.'], 405);
        } catch (\InvalidArgumentException $exception) {
            $this->context->logger->notice('Requisição rejeitada por falha de validação.', [
                'method' => $method,
                'route' => $path,
                'validation_error' => $exception->getMessage(),
            ]);
            $this->json(['error' => $exception->getMessage()], 400);
        } catch (\OutOfBoundsException $exception) {
            $this->json(['error' => $exception->getMessage()], 404);
        } catch (PDOException $exception) {
            $this->context->logger->exception('Erro de banco de dados na API.', $exception, ['route' => $path], 'Api', 'database_request_failed', 'api');
            $this->json(['error' => 'Falha ao consultar o banco de dados.'], 500);
        } catch (Throwable $exception) {
            $this->context->logger->exception('Erro ao processar requisição da API.', $exception, [
                'method' => $method,
                'route' => $path,
            ], 'Api', 'request_failed', 'api');
            $this->json(['error' => 'Erro interno do servidor.'], 500);
        } finally {
            $duration = (hrtime(true) - $startedAt) / 1_000_000;
            $statusCode = http_response_code() ?: 200;
            $level = $statusCode >= 500 ? 'ERROR' : ($statusCode >= 400 ? 'WARNING' : 'INFO');
            $this->context->logger->log($level, 'Api', 'http_request', 'Requisição HTTP concluída.', [
                'method' => $method,
                'route' => $path,
                'http_status' => $statusCode,
            ], $duration, $statusCode >= 400 ? 'failed' : 'success', 'api');
            if ($duration >= (int) ($this->context->config['logging']['slow_request_ms'] ?? 1000)) {
                $this->context->logger->log('WARNING', 'Api', 'slow_http_request', 'Requisição HTTP excedeu o limite de desempenho.', [
                    'method' => $method,
                    'route' => $path,
                    'http_status' => $statusCode,
                ], $duration, 'completed', 'performance');
            }
        }
    }

    private function requestJson(): array
    {
        $contents = file_get_contents('php://input');
        $body = $contents === false ? null : json_decode($contents, true);
        if (!is_array($body)) {
            throw new \InvalidArgumentException('O corpo da requisição deve conter um objeto JSON válido.');
        }
        return $body;
    }

    private function exportDevicesCsv(): void
    {
        $devices = $this->context->devices->getDevices(null);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="network-monitor-devices.csv"');
        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new \RuntimeException('Não foi possível iniciar a exportação CSV.');
        }
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['device_name', 'device_ip', 'category', 'location', 'plant', 'mac_address', 'serial', 'enabled'], ';', '"', '');
        foreach ($devices as $device) {
            fputcsv($output, [
                $device['device_name'],
                $device['device_ip'],
                $device['category'],
                $device['location'],
                $device['plant'],
                $device['mac_address'],
                $device['serial'],
                $device['enabled'],
            ], ';', '"', '');
        }
        fclose($output);
    }

    private function authorized(): bool
    {
        $username = (string) ($this->context->config['http']['username'] ?? '');
        $password = (string) ($this->context->config['http']['password'] ?? '');
        if ($username === '' && $password === '') {
            return true;
        }

        return isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])
            && hash_equals($username, (string) $_SERVER['PHP_AUTH_USER'])
            && hash_equals($password, (string) $_SERVER['PHP_AUTH_PW']);
    }

    private function isSameOriginRequest(): bool
    {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($origin === '' || $host === '') {
            return false;
        }

        $scheme = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off' ? 'https' : 'http';
        return hash_equals($scheme . '://' . $host, rtrim($origin, '/'));
    }

    private function serveStatic(string $requestedPath): void
    {
        $frontend = realpath($this->context->config['paths']['frontend']);
        $file = realpath($this->context->config['paths']['frontend'] . DIRECTORY_SEPARATOR . ($requestedPath === '' ? 'index.html' : $requestedPath));
        if ($frontend === false || $file === false || !str_starts_with($file, $frontend . DIRECTORY_SEPARATOR) || !is_file($file)) {
            $this->json(['error' => 'Arquivo não encontrado.'], 404);
            return;
        }

        $mime = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'html' => 'text/html; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'ico' => 'image/x-icon',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=3600');
        readfile($file);
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        if ($status >= 400) {
            $this->context->logger->log(
                $status >= 500 ? 'ERROR' : ($status === 401 || $status === 403 ? 'WARNING' : 'NOTICE'),
                'Api',
                'error_response',
                'A API retornou uma resposta de erro.',
                [
                    'http_status' => $status,
                    'route' => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/',
                    'response_error' => $data['error'] ?? $data['message'] ?? null,
                ],
                null,
                'failed',
                $status === 401 || $status === 403 ? 'authentication' : 'api'
            );
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
