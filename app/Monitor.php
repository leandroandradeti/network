<?php
declare(strict_types=1);

namespace NetworkMonitor;

use RuntimeException;
use Throwable;
use DateTimeImmutable;
use DateTimeZone;

final class Monitor
{
    private readonly NetworkProbe $probe;
    private readonly SchedulerControl $scheduler;
    private readonly DateTimeZone $timezone;
    private readonly string $cycleLockPath;
    private readonly string $loopLockPath;

    public function __construct(
        private readonly array $config,
        private readonly DeviceRepository $devices,
        private readonly Logger $logger,
        private readonly EmailService $email
    ) {
        $cache = $config['paths']['cache'];
        $this->timezone = new DateTimeZone($config['monitor']['timezone'] ?? date_default_timezone_get());
        foreach ([$cache, $cache . DIRECTORY_SEPARATOR . 'ping-locks'] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
                throw new RuntimeException('Não foi possível criar o armazenamento temporário do monitor.');
            }
        }
        $this->scheduler = new SchedulerControl($cache);
        $this->cycleLockPath = $cache . DIRECTORY_SEPARATOR . 'monitor.lock';
        $this->loopLockPath = $cache . DIRECTORY_SEPARATOR . 'scheduler.lock';
        $this->probe = new NetworkProbe($config['monitor'], $cache . DIRECTORY_SEPARATOR . 'ping-locks', $logger);
    }

    public function runCycle(): array
    {
        $lock = fopen($this->cycleLockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Não foi possível abrir o bloqueio do ciclo.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->logger->log('NOTICE', 'Monitor', 'cycle_skipped', 'Ciclo não iniciado porque outro processo já mantém o bloqueio.', [], null, 'skipped', 'cron');
            return ['started' => false, 'message' => 'Já existe um ciclo de monitoramento em execução.'];
        }

        $startedAt = hrtime(true);
        try {
            $this->logger->log('DEBUG', 'Monitor', 'cycle_started', 'Ciclo de monitoramento iniciado.', [], null, 'started', 'cron');
            $devices = $this->devices->getDevices(true);
            $results = [];
            foreach (array_chunk($devices, $this->config['monitor']['batch_size']) as $deviceBatch) {
                $results = array_merge($results, $this->probe->probeBatch($deviceBatch));
            }

            $validResults = array_values(array_filter($results, static fn (array $result): bool => !isset($result['skipped'])));
            $saved = $this->devices->saveResults($validResults);
            $counts = ['online' => 0, 'offline' => 0, 'error' => 0, 'skipped' => count($results) - count($validResults)];
            foreach ($validResults as $result) {
                $counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
            }
            $this->cleanupHistoryIfDue();
            $this->sendDailyReportIfDue();

            $summary = [
                'started' => true,
                'devices' => count($devices),
                'online' => $counts['online'],
                'offline' => $counts['offline'],
                'error' => $counts['error'],
                'skipped' => $counts['skipped'],
                'transitions' => $saved['transitions'],
                'duration_ms' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
                'peak_memory_bytes' => memory_get_peak_usage(true),
                'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
            ];
            $this->logger->log('INFO', 'Monitor', 'cycle_completed', 'Ciclo de monitoramento concluído.', $summary, (float) $summary['duration_ms'], 'success', 'cron');
            return $summary;
        } catch (Throwable $exception) {
            $this->logger->exception('Falha no ciclo de monitoramento.', $exception, [
                'execution_time_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
            ], 'Monitor', 'cycle_failed', 'cron');
            throw $exception;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function runLoop(): void
    {
        $lock = fopen($this->loopLockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Já existe um processo do scheduler em execução.');
        }

        $this->logger->log('INFO', 'Monitor', 'scheduler_started', 'Scheduler CLI iniciado.', [], null, 'started', 'cron');
        try {
            while ($this->scheduler->isEnabled()) {
                $nextRun = $this->nextPingTime(new DateTimeImmutable('now', $this->timezone));
                while ($this->scheduler->isEnabled()) {
                    $now = new DateTimeImmutable('now', $this->timezone);
                    $remaining = $nextRun->getTimestamp() - $now->getTimestamp();
                    if ($remaining <= 0) {
                        break;
                    }
                    sleep(min(60, $remaining));
                }
                if ($this->scheduler->isEnabled()) {
                    $this->runCycle();
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            $this->logger->log('INFO', 'Monitor', 'scheduler_stopped', 'Scheduler CLI encerrado.', [], null, 'completed', 'cron');
        }
    }

    public function schedulerStatus(?DateTimeImmutable $now = null): array
    {
        $now = ($now ?? new DateTimeImmutable('now', $this->timezone))->setTimezone($this->timezone);
        $nextPing = $this->nextPingTime($now);
        $emailConfig = $this->email->getConfig();
        $nextReport = $now->setTime((int) $emailConfig['schedule_hour'], (int) $emailConfig['schedule_minute']);
        if ($nextReport <= $now) {
            $nextReport = $nextReport->modify('+1 day');
        }

        return [
            'running' => $this->scheduler->isEnabled(),
            'daemon_active' => $this->scheduler->hasRunningLoop($this->loopLockPath),
            'jobs' => [
                [
                    'id' => 'ping_all_devices',
                    'name' => 'Ping de todos os dispositivos',
                    'next_run_time' => $nextPing->format('Y-m-d H:i:sP'),
                ],
                [
                    'id' => 'daily_report',
                    'name' => 'Relatório diário de status',
                    'next_run_time' => $nextReport->format('Y-m-d H:i:sP'),
                ],
            ],
            'timestamp' => $now->format(DATE_ATOM),
        ];
    }

    public function setSchedulerEnabled(bool $enabled): void
    {
        $this->scheduler->setEnabled($enabled);
        $this->logger->log('NOTICE', 'Monitor', $enabled ? 'scheduler_enabled' : 'scheduler_disabled', $enabled ? 'Monitoramento habilitado.' : 'Monitoramento pausado.', [], null, 'success', 'cron');
    }

    public function pingOne(string $ip): array
    {
        if (!$this->probe->isAllowed($ip)) {
            throw new \InvalidArgumentException('O endereço está fora das redes autorizadas.');
        }
        if ($this->devices->findEnabledByIp($ip) === null) {
            throw new \OutOfBoundsException('Dispositivo não encontrado ou desabilitado.');
        }

        $result = $this->probe->probeBatch([['device_ip' => $ip]]);
        if ($result === [] || isset($result[0]['skipped'])) {
            throw new \RuntimeException('O dispositivo já está sendo verificado.');
        }
        $this->devices->saveResults($result);
        return $result[0];
    }

    public function updateDeviceIp(string $currentIp, string $newIp): array
    {
        if ($this->devices->findByIp($currentIp) === null) {
            throw new \OutOfBoundsException('Dispositivo não encontrado.');
        }
        if (!$this->probe->isAllowed($newIp)) {
            throw new \InvalidArgumentException('O endereço está fora das redes autorizadas para o monitoramento.');
        }

        $this->devices->updateDeviceIp($currentIp, $newIp);
        return $this->devices->findByIp($newIp) ?? throw new RuntimeException('O dispositivo atualizado não foi encontrado.');
    }

    public function runReport(): array
    {
        return $this->email->sendDailyReport($this->devices->getDevices(true));
    }

    private function cleanupHistoryIfDue(): void
    {
        $markerPath = $this->config['paths']['cache'] . DIRECTORY_SEPARATOR . 'history-cleanup.json';
        $today = (new DateTimeImmutable('now', $this->timezone))->format('Y-m-d');
        $state = is_file($markerPath) ? json_decode((string) file_get_contents($markerPath), true) : [];
        if (is_array($state) && ($state['last_cleanup'] ?? null) === $today) {
            return;
        }

        $deleted = $this->devices->purgeHistory($this->config['monitor']['history_retention_days']);
        $temporaryPath = $markerPath . '.tmp';
        if (file_put_contents($temporaryPath, json_encode(['last_cleanup' => $today]), LOCK_EX) === false
            || !rename($temporaryPath, $markerPath)) {
            throw new RuntimeException('Não foi possível atualizar o controle de retenção do histórico.');
        }
        if ($deleted > 0) {
            $this->logger->info('Registros antigos de histórico removidos conforme a retenção configurada.', ['deleted' => $deleted]);
        }
    }

    private function sendDailyReportIfDue(): void
    {
        $emailConfig = $this->email->getConfig();
        if (!$emailConfig['enabled']) {
            return;
        }

        $now = new DateTimeImmutable('now', $this->timezone);
        if (((int) $now->format('G') * 60 + (int) $now->format('i')) < ((int) $emailConfig['schedule_hour'] * 60 + (int) $emailConfig['schedule_minute'])) {
            return;
        }

        $markerPath = $this->config['paths']['cache'] . DIRECTORY_SEPARATOR . 'last-email-report.txt';
        $today = $now->format('Y-m-d');
        if (is_file($markerPath) && trim((string) file_get_contents($markerPath)) === $today) {
            return;
        }

        try {
            $this->email->sendDailyReport($this->devices->getDevices(true));
            if (file_put_contents($markerPath, $today, LOCK_EX) === false) {
                throw new RuntimeException('Não foi possível salvar o controle do relatório diário.');
            }
        } catch (Throwable $exception) {
            $this->logger->exception('Não foi possível enviar o relatório diário; será tentado no próximo ciclo.', $exception);
        }
    }

    private function nextPingTime(DateTimeImmutable $now): DateTimeImmutable
    {
        $startTime = $this->config['monitor']['schedule_start'] ?? '08:00';
        $endTime = $this->config['monitor']['schedule_end'] ?? '16:30';
        [$startHour, $startMinute] = array_map('intval', explode(':', $startTime));
        [$endHour, $endMinute] = array_map('intval', explode(':', $endTime));
        $start = $now->setTime($startHour, $startMinute);
        $end = $now->setTime($endHour, $endMinute);

        if ($now <= $start) {
            return $start;
        }
        if ($now > $end) {
            return $start->modify('+1 day');
        }

        $interval = $this->config['monitor']['interval_seconds'];
        $elapsed = $now->getTimestamp() - $start->getTimestamp();
        $steps = intdiv($elapsed, $interval);
        if ($elapsed % $interval !== 0) {
            $steps++;
        }
        $next = $start->modify('+' . ($steps * $interval) . ' seconds');

        return $next <= $end ? $next : $start->modify('+1 day');
    }
}
