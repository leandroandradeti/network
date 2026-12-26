<?php
declare(strict_types=1);

namespace NetworkMonitor;

use RuntimeException;

final class EmailService
{
    private readonly string $configPath;

    public function __construct(
        private readonly array $defaults,
        string $configDirectory,
        private readonly Logger $logger
    ) {
        if (!is_dir($configDirectory) && !mkdir($configDirectory, 0770, true) && !is_dir($configDirectory)) {
            throw new RuntimeException('Não foi possível criar o diretório de configuração de email.');
        }
        $this->configPath = $configDirectory . DIRECTORY_SEPARATOR . 'email.json';
    }

    public function getConfig(): array
    {
        $config = $this->readConfigWithPassword();
        $passwordConfigured = (string) ($config['smtp_password'] ?? '') !== '';
        $config['smtp_password'] = '';
        $config['password_configured'] = $passwordConfigured;

        return $config;
    }

    public function saveConfig(array $input): array
    {
        $current = $this->readConfigWithPassword();
        $stored = $this->readStoredConfig();
        $config = [
            'smtp_server' => trim((string) ($input['smtp_server'] ?? $current['smtp_server'])),
            'smtp_port' => (int) ($input['smtp_port'] ?? $current['smtp_port']),
            'smtp_protocol' => strtoupper(trim((string) ($input['smtp_protocol'] ?? $current['smtp_protocol']))),
            'smtp_username' => trim((string) ($input['smtp_username'] ?? $current['smtp_username'])),
            'smtp_password' => (string) ($input['smtp_password'] ?? '') !== '' ? (string) $input['smtp_password'] : (string) ($stored['smtp_password'] ?? ''),
            'email_from' => trim((string) ($input['email_from'] ?? $current['email_from'])),
            'email_from_name' => trim((string) ($input['email_from_name'] ?? $current['email_from_name'])),
            'email_to' => trim((string) ($input['email_to'] ?? $current['email_to'])),
            'schedule_hour' => (int) ($input['schedule_hour'] ?? $current['schedule_hour']),
            'schedule_minute' => (int) ($input['schedule_minute'] ?? $current['schedule_minute']),
            'enabled' => filter_var($input['enabled'] ?? $current['enabled'], FILTER_VALIDATE_BOOLEAN),
        ];

        $errors = [];
        if ($config['smtp_server'] === '' && $config['enabled']) {
            $errors[] = 'Servidor SMTP é obrigatório quando o relatório está ativo.';
        }
        if ($config['smtp_port'] < 1 || $config['smtp_port'] > 65535) {
            $errors[] = 'Porta SMTP inválida.';
        }
        if (!in_array($config['smtp_protocol'], ['TLS', 'SSL', 'NONE', 'PLAIN'], true)) {
            $errors[] = 'Protocolo SMTP inválido.';
        }
        if ($config['email_from'] !== '' && filter_var($config['email_from'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Email do remetente inválido.';
        }
        if ($config['email_to'] !== '' && filter_var($config['email_to'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Email do destinatário inválido.';
        }
        if ($config['schedule_hour'] < 0 || $config['schedule_hour'] > 23
            || $config['schedule_minute'] < 0 || $config['schedule_minute'] > 59) {
            $errors[] = 'Horário de envio inválido.';
        }
        if ($config['enabled'] && ($config['email_from'] === '' || $config['email_to'] === '')) {
            $errors[] = 'Remetente e destinatário são obrigatórios quando o relatório está ativo.';
        }
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($this->configPath, $json, LOCK_EX) === false) {
            throw new RuntimeException('Não foi possível salvar a configuração de email.');
        }
        @chmod($this->configPath, 0600);
        $this->logger->log('INFO', 'EmailService', 'configuration_saved', 'Configuração de email atualizada.', [
            'enabled' => $config['enabled'],
            'smtp_server_configured' => $config['smtp_server'] !== '',
            'password_configured' => $config['smtp_password'] !== '',
        ], null, 'success', 'email');

        return $this->getConfig();
    }

    public function resetConfig(): array
    {
        if (is_file($this->configPath) && !unlink($this->configPath)) {
            throw new RuntimeException('Não foi possível remover a configuração de email.');
        }
        $this->logger->log('NOTICE', 'EmailService', 'configuration_reset', 'Configuração local de email removida.', [], null, 'success', 'email');
        return $this->getConfig();
    }

    public function testConnection(): array
    {
        $config = $this->readConfigWithPassword();
        $socket = $this->connect($config);
        try {
            $this->expectResponse($socket, [220]);
            $this->command($socket, 'EHLO network-monitor', [250]);
            if ($config['smtp_protocol'] === 'TLS') {
                $this->command($socket, 'STARTTLS', [220]);
                if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new RuntimeException('Não foi possível negociar TLS com o servidor SMTP.');
                }
                $this->command($socket, 'EHLO network-monitor', [250]);
            }
            $this->authenticate($socket, $config);
            $this->command($socket, 'QUIT', [221]);
        } finally {
            fclose($socket);
        }

        $this->logger->log('INFO', 'EmailService', 'smtp_test_succeeded', 'Teste de conexão SMTP concluído.', [], null, 'success', 'email');
        return ['success' => true, 'message' => 'Conexão SMTP estabelecida.'];
    }

    public function sendDailyReport(array $devices): array
    {
        $config = $this->readConfigWithPassword();
        if (!$config['enabled']) {
            throw new RuntimeException('O envio diário de relatórios está desabilitado.');
        }
        $online = count(array_filter($devices, static fn (array $device): bool => $device['current_status'] === 'online'));
        $offlineDevices = array_values(array_filter($devices, static fn (array $device): bool => $device['current_status'] !== 'online'));
        $total = count($devices);
        $percentage = $total === 0 ? 0 : round($online * 100 / $total, 2);
        $subject = $offlineDevices === []
            ? 'Relatório de Rede - Todos os Dispositivos Online'
            : 'Relatório de Rede - Dispositivos Offline Detectados';
        $rows = '';
        foreach ($offlineDevices as $device) {
            $rows .= '<tr><td>' . $this->escape((string) $device['device_name']) . '</td><td>'
                . $this->escape((string) $device['device_ip']) . '</td><td>'
                . $this->escape((string) $device['category']) . '</td><td>'
                . $this->escape((string) $device['current_status']) . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="4">Todos os dispositivos monitorados estão online.</td></tr>';
        }

        $html = '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><h1>Relatório de Monitoramento de Rede</h1>'
            . '<p>Gerado em ' . $this->escape((new \DateTimeImmutable())->format('d/m/Y H:i:s')) . '</p>'
            . '<p>Total: ' . $total . ' | Online: ' . $online . ' | Offline: ' . count($offlineDevices)
            . ' | Disponibilidade: ' . number_format($percentage, 2, ',', '.') . '%</p>'
            . '<table border="1" cellpadding="6" cellspacing="0"><thead><tr><th>Dispositivo</th><th>IP</th><th>Categoria</th><th>Status</th></tr></thead><tbody>'
            . $rows . '</tbody></table></html>';

        $this->sendMessage($config, $subject, $html);
        $this->logger->log('INFO', 'EmailService', 'report_sent', 'Relatório diário enviado.', [
            'device_count' => $total,
            'offline_count' => count($offlineDevices),
        ], null, 'success', 'email');

        return ['message' => 'Relatório enviado com sucesso.', 'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM)];
    }

    private function readConfigWithPassword(): array
    {
        $config = array_merge($this->defaults, $this->readStoredConfig());
        $environmentPassword = getenv('NM_SMTP_PASSWORD');
        if ($environmentPassword !== false && $environmentPassword !== '') {
            $config['smtp_password'] = $environmentPassword;
        }
        return $config;
    }

    private function readStoredConfig(): array
    {
        if (!is_file($this->configPath)) {
            return [];
        }
        $contents = file_get_contents($this->configPath);
        if ($contents === false) {
            throw new RuntimeException('Não foi possível ler a configuração de email.');
        }
        $stored = json_decode($contents, true);
        if (!is_array($stored)) {
            throw new RuntimeException('A configuração de email está inválida.');
        }
        return $stored;
    }

    private function connect(array $config): mixed
    {
        if ($config['smtp_server'] === '' || $config['email_from'] === '' || $config['email_to'] === '') {
            throw new RuntimeException('Configure servidor SMTP, remetente e destinatário antes de enviar emails.');
        }
        if ($config['smtp_protocol'] === 'TLS' && !extension_loaded('openssl')) {
            throw new RuntimeException('A extensão openssl do PHP é necessária para SMTP com TLS.');
        }

        $scheme = $config['smtp_protocol'] === 'SSL' ? 'ssl://' : 'tcp://';
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $socket = @stream_socket_client(
            $scheme . $config['smtp_server'] . ':' . (int) $config['smtp_port'],
            $errorCode,
            $errorMessage,
            10,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($socket === false) {
            throw new RuntimeException(sprintf('Falha ao conectar ao servidor SMTP (%d).', $errorCode));
        }
        stream_set_timeout($socket, 10);
        return $socket;
    }

    private function authenticate(mixed $socket, array $config): void
    {
        if ($config['smtp_username'] === '' && $config['smtp_password'] === '') {
            return;
        }
        $this->command($socket, 'AUTH LOGIN', [334]);
        $this->command($socket, base64_encode((string) $config['smtp_username']), [334]);
        $this->command($socket, base64_encode((string) $config['smtp_password']), [235]);
    }

    private function sendMessage(array $config, string $subject, string $html): void
    {
        $socket = $this->connect($config);
        try {
            $this->expectResponse($socket, [220]);
            $this->command($socket, 'EHLO network-monitor', [250]);
            if ($config['smtp_protocol'] === 'TLS') {
                $this->command($socket, 'STARTTLS', [220]);
                if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new RuntimeException('Não foi possível negociar TLS com o servidor SMTP.');
                }
                $this->command($socket, 'EHLO network-monitor', [250]);
            }
            $this->authenticate($socket, $config);
            $this->command($socket, 'MAIL FROM:<' . $config['email_from'] . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . $config['email_to'] . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);

            $fromName = mb_encode_mimeheader((string) $config['email_from_name'], 'UTF-8');
            $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8');
            $body = preg_replace('/^\./m', '..', $html) ?? $html;
            $message = 'From: ' . $fromName . ' <' . $config['email_from'] . ">\r\n"
                . 'To: <' . $config['email_to'] . ">\r\n"
                . 'Subject: ' . $encodedSubject . "\r\n"
                . "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . str_replace(["\r\n", "\n", "\r"], "\r\n", $body) . "\r\n.";
            fwrite($socket, $message . "\r\n");
            $this->expectResponse($socket, [250]);
            $this->command($socket, 'QUIT', [221]);
        } finally {
            fclose($socket);
        }
    }

    private function command(mixed $socket, string $command, array $expectedCodes): string
    {
        if ($command !== '') {
            fwrite($socket, $command . "\r\n");
        }
        return $this->expectResponse($socket, $expectedCodes);
    }

    private function expectResponse(mixed $socket, array $expectedCodes): string
    {
        $response = '';
        do {
            $line = fgets($socket, 2048);
            if ($line === false) {
                throw new RuntimeException('Conexão SMTP encerrada antes da resposta completa.');
            }
            $response .= $line;
        } while (strlen($line) >= 4 && $line[3] === '-');

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException('Servidor SMTP respondeu com o código ' . $code . '.');
        }
        return $response;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
