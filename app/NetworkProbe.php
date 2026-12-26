<?php
declare(strict_types=1);

namespace NetworkMonitor;

use RuntimeException;

final class NetworkProbe
{
    private array $settings;

    public function __construct(
        array $settings,
        private readonly string $lockDirectory,
        private readonly Logger $logger
    ) {
        $this->settings = $settings;
        if (!is_dir($lockDirectory) && !mkdir($lockDirectory, 0770, true) && !is_dir($lockDirectory)) {
            throw new RuntimeException('Não foi possível criar o diretório de bloqueios.');
        }
    }

    public function updateSettings(array $settings): void
    {
        $this->settings = $settings;
    }

    public function probeBatch(array $devices): array
    {
        $results = [];
        $groups = array_chunk($devices, min($this->settings['max_concurrent'], $this->settings['batch_size']));

        foreach ($groups as $group) {
            $processes = [];
            foreach ($group as $device) {
                $ip = (string) $device['device_ip'];
                if (!$this->isAllowed($ip)) {
                    $this->logger->log('WARNING', 'NetworkProbe', 'network_scope_rejected', 'Verificação de rede fora do escopo autorizado foi bloqueada.', [
                        'ip' => $ip,
                    ], null, 'blocked', 'security');
                    $results[] = $this->result($ip, 'error', null, null);
                    continue;
                }

                $lock = $this->acquireDeviceLock($ip);
                if ($lock === null) {
                    $results[] = ['device_ip' => $ip, 'skipped' => true];
                    continue;
                }

                try {
                    $processes[] = $this->startPing($ip, $lock);
                } catch (\Throwable $exception) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                    $this->logger->exception('Não foi possível iniciar o processo de ping.', $exception, ['ip' => $ip]);
                    $results[] = $this->result($ip, 'error', null, null);
                }
            }

            foreach ($processes as $process) {
                $status = 'offline';
                $responseTime = null;
                $failedAttempts = 0;
                $attempts = max(1, min(5, (int) ($this->settings['attempts'] ?? 2)));
                try {
                    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                        $currentProcess = $attempt === 1
                            ? $process
                            : $this->startPing($process['ip'], $process['lock']);
                        if ($attempt > 1) {
                            $this->logger->log('DEBUG', 'NetworkProbe', 'ping_retry_started', 'Nova tentativa de ping iniciada após ausência de resposta.', [
                                'ip' => $process['ip'],
                                'attempt' => $attempt,
                            ], null, 'started', 'monitoring');
                        }

                        $ping = $this->waitForPing($currentProcess);
                        if ($ping['timed_out']) {
                            $this->logger->log('ERROR', 'NetworkProbe', 'ping_process_timeout', 'O processo ping excedeu o limite de execução; o resultado não foi tratado como falha do dispositivo.', [
                                'ip' => $process['ip'],
                                'timeout_seconds' => $this->settings['timeout_seconds'],
                            ], null, 'error', 'monitoring');
                            $status = 'error';
                            break;
                        }
                        if ($ping['exit_code'] === null) {
                            $this->logger->log('ERROR', 'NetworkProbe', 'ping_exit_code_unavailable', 'O processo ping terminou sem código de saída confiável.', [
                                'ip' => $process['ip'],
                            ], null, 'error', 'monitoring');
                            $status = 'error';
                            break;
                        }
                        if ($ping['exit_code'] === 0) {
                            $status = 'online';
                            $responseTime = $this->responseTime($ping['output']);
                            if ($attempt > 1) {
                                $this->logger->log('NOTICE', 'NetworkProbe', 'ping_recovered_on_retry', 'Dispositivo respondeu à nova tentativa de ping.', [
                                    'ip' => $process['ip'],
                                ], null, 'online', 'monitoring');
                            }
                            break;
                        }
                        $failedAttempts++;
                    }
                } catch (\Throwable $exception) {
                    $status = 'error';
                    $this->logger->exception('Não foi possível concluir a verificação de ping.', $exception, ['ip' => $process['ip']]);
                } finally {
                    flock($process['lock'], LOCK_UN);
                    fclose($process['lock']);
                }

                $packetLoss = $status === 'error'
                    ? null
                    : round(($failedAttempts / $attempts) * 100, 2);
                $results[] = $this->result($process['ip'], $status, $responseTime, $packetLoss);
            }
        }

        return $results;
    }

    public function isAllowed(string $ip): bool
    {
        $packedIp = filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : false;
        if ($packedIp === false) {
            return false;
        }

        foreach ($this->settings['allowed_networks'] as $network) {
            [$address, $prefixText] = array_pad(explode('/', $network, 2), 2, null);
            $packedNetwork = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : false;
            if ($packedNetwork === false || strlen($packedNetwork) !== strlen($packedIp)) {
                continue;
            }

            $prefix = $prefixText === null ? strlen($packedIp) * 8 : filter_var($prefixText, FILTER_VALIDATE_INT);
            if ($prefix === false || $prefix < 0 || $prefix > strlen($packedIp) * 8) {
                continue;
            }

            $wholeBytes = intdiv($prefix, 8);
            $remainingBits = $prefix % 8;
            if (substr($packedIp, 0, $wholeBytes) !== substr($packedNetwork, 0, $wholeBytes)) {
                continue;
            }
            if ($remainingBits === 0) {
                return true;
            }

            $mask = (0xff << (8 - $remainingBits)) & 0xff;
            if ((ord($packedIp[$wholeBytes]) & $mask) === (ord($packedNetwork[$wholeBytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private function startPing(string $ip, mixed $lock): array
    {
        $timeout = (float) $this->settings['timeout_seconds'];
        if (PHP_OS_FAMILY === 'Windows') {
            $command = [$this->settings['ping_binary'], '-n', '1', '-w', (string) max(1, (int) ceil($timeout * 1000)), $ip];
        } else {
            $command = [$this->settings['ping_binary'], '-n', '-c', '1', '-W', (string) max(1, (int) ceil($timeout)), $ip];
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $resource = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($resource)) {
            throw new RuntimeException('O PHP não conseguiu criar o processo ping.');
        }

        fclose($pipes[0]);
        return [
            'ip' => $ip,
            'resource' => $resource,
            'stdout' => $pipes[1],
            'stderr' => $pipes[2],
            'lock' => $lock,
        ];
    }

    private function acquireDeviceLock(string $ip): mixed
    {
        $path = $this->lockDirectory . DIRECTORY_SEPARATOR . hash('sha256', $ip) . '.lock';
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Não foi possível abrir o bloqueio do dispositivo.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    private function responseTime(string $output): ?float
    {
        if (preg_match('/(?:time|tempo)\s*<\s*1\s*ms/i', $output) === 1) {
            return 0.5;
        }
        if (preg_match('/(?:time|tempo)\s*[=<]\s*([\d.,]+)\s*ms/i', $output, $matches) !== 1) {
            return null;
        }

        return (float) str_replace(',', '.', $matches[1]);
    }

    private function waitForPing(array $process): array
    {
        $stdout = $process['stdout'];
        $stderr = $process['stderr'];
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);

        $output = '';
        $deadline = hrtime(true) + (int) ((max(1, (float) $this->settings['timeout_seconds']) + 2.0) * 1_000_000_000);
        $exitCode = null;
        $timedOut = false;
        while (true) {
            $stdoutChunk = stream_get_contents($stdout);
            $stderrChunk = stream_get_contents($stderr);
            $output .= ($stdoutChunk === false ? '' : $stdoutChunk) . ($stderrChunk === false ? '' : $stderrChunk);

            $processStatus = proc_get_status($process['resource']);
            if (!$processStatus['running']) {
                $exitCode = (int) $processStatus['exitcode'];
                break;
            }
            if (hrtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process['resource']);
                $terminateDeadline = hrtime(true) + 500_000_000;
                do {
                    usleep(20_000);
                    $processStatus = proc_get_status($process['resource']);
                } while ($processStatus['running'] && hrtime(true) < $terminateDeadline);
                break;
            }
            usleep(20_000);
        }

        foreach ([$stdout, $stderr] as $pipe) {
            $remaining = stream_get_contents($pipe);
            if ($remaining !== false) {
                $output .= $remaining;
            }
            fclose($pipe);
        }
        $closeCode = proc_close($process['resource']);
        if (($exitCode === null || $exitCode < 0) && $closeCode >= 0) {
            $exitCode = $closeCode;
        }

        return [
            'exit_code' => $exitCode !== null && $exitCode >= 0 ? $exitCode : null,
            'output' => $output,
            'timed_out' => $timedOut,
        ];
    }

    private function result(string $ip, string $status, ?float $responseTime, ?float $packetLoss): array
    {
        return [
            'device_ip' => $ip,
            'status' => $status,
            'response_time' => $responseTime,
            'packet_loss_percent' => $packetLoss,
            'checked_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];
    }
}
