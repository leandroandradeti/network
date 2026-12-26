<?php
declare(strict_types=1);

namespace NetworkMonitor;

use DateTimeImmutable;
use PDO;

final class DeviceRepository
{
    public function __construct(private readonly Database $database)
    {
    }

    public function findByIp(string $ip): ?array
    {
        return $this->database->measure('find_by_ip', static function (PDO $pdo) use ($ip): ?array {
        $statement = $pdo->prepare(
            'SELECT d.*, COALESCE(s.status, \'unknown\') AS current_status,
                    s.response_time AS last_response_time, s.checked_at AS last_check
             FROM devices d
             LEFT JOIN device_state s ON s.device_ip = d.device_ip
             WHERE d.device_ip = :ip'
        );
        $statement->execute(['ip' => $ip]);
        $device = $statement->fetch();

        return $device ?: null;
        });
    }

    public function findEnabledByIp(string $ip): ?array
    {
        $device = $this->findByIp($ip);
        return $device !== null && (int) $device['enabled'] === 1 ? $device : null;
    }

    public function getDevices(?bool $enabled, ?string $category = null, ?string $search = null, ?string $status = null): array
    {
        return $this->database->measure('list_devices', static function (PDO $pdo) use ($enabled, $category, $search, $status): array {
        $conditions = [];
        $parameters = [];
        if ($enabled !== null) {
            $conditions[] = 'd.enabled = :enabled';
            $parameters['enabled'] = $enabled ? 1 : 0;
        }

        if ($category !== null) {
            $conditions[] = 'd.category = :category';
            $parameters['category'] = $category;
        }
        if ($search !== null && trim($search) !== '') {
            $conditions[] = '(d.device_name LIKE :search OR d.device_ip LIKE :search)';
            $parameters['search'] = '%' . trim($search) . '%';
        }
        if ($status !== null && $status !== '') {
            if (!in_array($status, ['online', 'offline', 'suspect', 'recovering', 'error', 'unknown'], true)) {
                throw new \InvalidArgumentException('Status inválido.');
            }
            $conditions[] = 'COALESCE(s.status, \'unknown\') = :status';
            $parameters['status'] = $status;
        }

        $whereClause = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
        $sql = 'SELECT d.*, COALESCE(s.status, \'unknown\') AS current_status,
                       s.response_time AS last_response_time, s.checked_at AS last_check
                FROM devices d
                LEFT JOIN device_state s ON s.device_ip = d.device_ip
                ' . $whereClause . '
                ORDER BY d.category, d.device_name';
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
        });
    }

    public function getExistingIps(): array
    {
        return $this->database->measure('get_existing_device_ips', static function (PDO $pdo): array {
            $existing = [];
            $statement = $pdo->query('SELECT device_ip FROM devices');
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $ip) {
                $existing[(string) $ip] = true;
            }

            return $existing;
        });
    }

    public function importDevices(array $devices): int
    {
        if ($devices === []) {
            return 0;
        }

        return $this->database->transaction(static function (PDO $pdo) use ($devices): int {
            $insertDevice = $pdo->prepare(
                'INSERT INTO devices
                    (device_name, device_ip, category, location, plant, mac_address, serial, enabled, created_at, updated_at)
                 VALUES
                    (:device_name, :device_ip, :category, :location, :plant, :mac_address, :serial, :enabled, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
            );
            $insertState = $pdo->prepare(
                'INSERT OR IGNORE INTO device_state (device_ip, status, response_time, checked_at)
                 VALUES (:device_ip, \'unknown\', NULL, NULL)'
            );

            foreach ($devices as $device) {
                $insertDevice->execute([
                    'device_name' => $device['device_name'],
                    'device_ip' => $device['device_ip'],
                    'category' => $device['category'],
                    'location' => $device['location'],
                    'plant' => $device['plant'],
                    'mac_address' => $device['mac_address'],
                    'serial' => $device['serial'],
                    'enabled' => $device['enabled'],
                ]);
                $insertState->execute(['device_ip' => $device['device_ip']]);
            }

            return count($devices);
        }, 'import_devices');
    }

    public function getStats(): array
    {
        return $this->database->measure('get_dashboard_stats', static function (PDO $pdo): array {
        $row = $pdo->query(
            'SELECT COUNT(*) AS total_devices,
                    SUM(CASE WHEN s.status = \'online\' THEN 1 ELSE 0 END) AS online,
                    SUM(CASE WHEN s.status = \'offline\' THEN 1 ELSE 0 END) AS offline,
                    SUM(CASE WHEN s.status = \'suspect\' THEN 1 ELSE 0 END) AS suspect,
                    SUM(CASE WHEN s.status = \'recovering\' THEN 1 ELSE 0 END) AS recovering,
                    SUM(CASE WHEN s.status = \'error\' THEN 1 ELSE 0 END) AS error,
                    SUM(CASE WHEN s.status IS NULL OR s.status = \'unknown\' THEN 1 ELSE 0 END) AS unknown,
                    (SELECT COUNT(*) FROM incidents WHERE status = \'active\') AS active_incidents,
                    AVG(CASE WHEN s.status = \'online\' THEN s.response_time END) AS average_response_time_ms
             FROM devices d
             LEFT JOIN device_state s ON s.device_ip = d.device_ip
             WHERE d.enabled = 1'
        )->fetch();
        $total = (int) ($row['total_devices'] ?? 0);
        $online = (int) ($row['online'] ?? 0);

        return [
            'total_devices' => $total,
            'online' => $online,
            'offline' => (int) ($row['offline'] ?? 0),
            'suspect' => (int) ($row['suspect'] ?? 0),
            'recovering' => (int) ($row['recovering'] ?? 0),
            'error' => (int) ($row['error'] ?? 0),
            'unknown' => (int) ($row['unknown'] ?? 0),
            'active_incidents' => (int) ($row['active_incidents'] ?? 0),
            'percentage_online' => $total === 0 ? 0 : round($online * 100 / $total, 2),
            'average_response_time_ms' => round((float) ($row['average_response_time_ms'] ?? 0), 2),
            'timestamp' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];
        });
    }

    public function getCategories(): array
    {
        return $this->database->measure('get_categories', static function (PDO $pdo): array {
        $rows = $pdo->query(
            'SELECT d.category, COUNT(*) AS total,
                    SUM(CASE WHEN s.status = \'online\' THEN 1 ELSE 0 END) AS online,
                    SUM(CASE WHEN s.status = \'offline\' THEN 1 ELSE 0 END) AS offline,
                    SUM(CASE WHEN s.status = \'suspect\' THEN 1 ELSE 0 END) AS suspect,
                    SUM(CASE WHEN s.status = \'recovering\' THEN 1 ELSE 0 END) AS recovering,
                    SUM(CASE WHEN s.status = \'error\' THEN 1 ELSE 0 END) AS error,
                    SUM(CASE WHEN s.status IS NULL OR s.status = \'unknown\' THEN 1 ELSE 0 END) AS unknown
             FROM devices d
             LEFT JOIN device_state s ON s.device_ip = d.device_ip
             WHERE d.enabled = 1
             GROUP BY d.category
             ORDER BY d.category'
        )->fetchAll();
        $categories = [];

        foreach ($rows as $row) {
            $total = (int) $row['total'];
            $online = (int) $row['online'];
            $categories[$row['category']] = [
                'total' => $total,
                'online' => $online,
                'offline' => (int) $row['offline'],
                'suspect' => (int) $row['suspect'],
                'recovering' => (int) $row['recovering'],
                'error' => (int) $row['error'],
                'unknown' => (int) $row['unknown'],
                'percentage_online' => $total === 0 ? 0 : round($online * 100 / $total, 2),
            ];
        }

        return $categories;
        });
    }

    public function getHistory(string $ip, int $hours): array
    {
        return $this->database->measure('get_device_history', static function (PDO $pdo) use ($ip, $hours): array {
        $since = (new DateTimeImmutable())->modify(sprintf('-%d hours', $hours))->format('Y-m-d H:i:s');
        $statement = $pdo->prepare(
            'SELECT id, device_ip, status, response_time, checked_at
             FROM status_history
             WHERE device_ip = :ip AND checked_at >= :since
             ORDER BY checked_at DESC, id DESC
             LIMIT 1000'
        );
        $statement->execute(['ip' => $ip, 'since' => $since]);

        return $statement->fetchAll();
        });
    }

    public function setEnabled(array $ips, bool $enabled): int
    {
        return $this->database->transaction(static function (PDO $pdo) use ($ips, $enabled): int {
            $statement = $pdo->prepare('UPDATE devices SET enabled = :enabled WHERE device_ip = :ip');
            $updated = 0;
            foreach ($ips as $ip) {
                $statement->execute(['enabled' => $enabled ? 1 : 0, 'ip' => $ip]);
                $updated += $statement->rowCount();
            }
            return $updated;
        }, 'set_enabled');
    }

    public function updateDeviceIp(string $currentIp, string $newIp): void
    {
        if (filter_var($newIp, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException('Informe um endereço IPv4 ou IPv6 válido.');
        }
        if ($currentIp === $newIp) {
            return;
        }

        $this->database->transaction(static function (PDO $pdo) use ($currentIp, $newIp): void {
            $pdo->exec('PRAGMA defer_foreign_keys = ON');
            $findDevice = $pdo->prepare('SELECT device_ip FROM devices WHERE device_ip = :ip');
            $findDevice->execute(['ip' => $currentIp]);
            if ($findDevice->fetchColumn() === false) {
                throw new \OutOfBoundsException('Dispositivo não encontrado.');
            }

            $findExisting = $pdo->prepare('SELECT 1 FROM devices WHERE device_ip = :ip');
            $findExisting->execute(['ip' => $newIp]);
            if ($findExisting->fetchColumn() !== false) {
                throw new \InvalidArgumentException('Esse endereço IP já está cadastrado em outro dispositivo.');
            }

            $updateDevice = $pdo->prepare(
                'UPDATE devices SET device_ip = :new_ip, updated_at = CURRENT_TIMESTAMP WHERE device_ip = :current_ip'
            );
            $updateDevice->execute(['new_ip' => $newIp, 'current_ip' => $currentIp]);

            foreach (['device_state', 'status_history', 'ping_history', 'incidents', 'notification_queue'] as $table) {
                $updateReferences = $pdo->prepare('UPDATE ' . $table . ' SET device_ip = :new_ip WHERE device_ip = :current_ip');
                $updateReferences->execute(['new_ip' => $newIp, 'current_ip' => $currentIp]);
            }
        }, 'update_device_ip');
    }

    public function saveResults(array $results, array $settings = []): array
    {
        $failureThreshold = max(1, min(10, (int) ($settings['failure_threshold'] ?? 3)));
        $recoveryThreshold = max(1, min(10, (int) ($settings['recovery_threshold'] ?? 2)));
        $instabilityThreshold = max(2, min(20, (int) ($settings['instability_threshold'] ?? 3)));
        $lossThreshold = max(1, min(100, (float) ($settings['packet_loss_threshold'] ?? 25)));
        $latencyThreshold = max(1, min(60000, (float) ($settings['latency_warning_ms'] ?? 100)));

        return $this->database->transaction(static function (PDO $pdo) use (
            $results,
            $failureThreshold,
            $recoveryThreshold,
            $instabilityThreshold,
            $lossThreshold,
            $latencyThreshold
        ): array {
            $getCurrent = $pdo->prepare(
                'SELECT s.status, s.stable_status, s.consecutive_failures, s.consecutive_successes,
                        s.consecutive_degraded, s.consecutive_healthy, d.device_name, d.category
                 FROM device_state s JOIN devices d ON d.device_ip = s.device_ip
                 WHERE s.device_ip = :ip'
            );
            $saveState = $pdo->prepare(
                'INSERT INTO device_state (
                    device_ip, status, response_time, checked_at, stable_status,
                    consecutive_failures, consecutive_successes, consecutive_degraded,
                    consecutive_healthy, packet_loss_percent
                 )
                 VALUES (
                    :ip, :status, :response_time, :checked_at, :stable_status,
                    :consecutive_failures, :consecutive_successes, :consecutive_degraded,
                    :consecutive_healthy, :packet_loss_percent
                 )
                 ON CONFLICT(device_ip) DO UPDATE SET
                    status = excluded.status,
                    response_time = excluded.response_time,
                    checked_at = excluded.checked_at,
                    stable_status = excluded.stable_status,
                    consecutive_failures = excluded.consecutive_failures,
                    consecutive_successes = excluded.consecutive_successes,
                    consecutive_degraded = excluded.consecutive_degraded,
                    consecutive_healthy = excluded.consecutive_healthy,
                    packet_loss_percent = excluded.packet_loss_percent'
            );
            $saveEvent = $pdo->prepare(
                'INSERT INTO status_history (device_ip, status, response_time, checked_at)
                 VALUES (:ip, :status, :response_time, :checked_at)'
            );
            $savePing = $pdo->prepare(
                'INSERT INTO ping_history (device_ip, status, response_time, packet_loss_percent, checked_at)
                 VALUES (:ip, :status, :response_time, :packet_loss_percent, :checked_at)'
            );
            $findIncident = $pdo->prepare(
                'SELECT id, started_at FROM incidents
                 WHERE device_ip = :ip AND type = :type AND status = \'active\'
                 ORDER BY id DESC LIMIT 1'
            );
            $insertIncident = $pdo->prepare(
                'INSERT INTO incidents
                    (device_ip, device_name, category, type, priority, status, started_at, details_json)
                 VALUES (:ip, :name, :category, :type, :priority, \'active\', :started_at, :details)'
            );
            $resolveIncident = $pdo->prepare(
                'UPDATE incidents
                 SET status = \'resolved\', resolved_at = :resolved_at, duration_seconds = :duration,
                     details_json = :details
                 WHERE id = :id AND status = \'active\''
            );
            $queueNotification = $pdo->prepare(
                'INSERT OR IGNORE INTO notification_queue
                    (event_key, incident_id, device_ip, event_type, priority, next_attempt_at, created_at)
                 VALUES (:event_key, :incident_id, :ip, :event_type, :priority, :next_attempt_at, :created_at)'
            );
            $baselineQuery = $pdo->prepare(
                'SELECT response_time FROM ping_history
                 WHERE device_ip = :ip AND status = \'online\' AND response_time IS NOT NULL
                 ORDER BY id DESC LIMIT 20'
            );
            $closeIncident = $pdo->prepare(
                'UPDATE incidents SET status = \'resolved\', resolved_at = :resolved_at,
                    duration_seconds = CAST((julianday(:resolved_at) - julianday(started_at)) * 86400 AS INTEGER),
                    details_json = :details
                 WHERE id = :id AND status = \'active\''
            );
            $transitions = 0;
            $events = [];

            foreach ($results as $result) {
                $ip = (string) ($result['device_ip'] ?? '');
                $rawStatus = (string) ($result['status'] ?? '');
                if (!in_array($rawStatus, ['online', 'offline', 'error'], true)) {
                    throw new \InvalidArgumentException('Resultado de ping inválido.');
                }
                $getCurrent->execute(['ip' => $result['device_ip']]);
                $previous = $getCurrent->fetch();
                if (!is_array($previous)) {
                    throw new \RuntimeException('O ping retornou um endereço que não existe no inventário.');
                }

                $previousStatus = (string) $previous['status'];
                $stableStatus = (string) $previous['stable_status'];
                $failures = (int) $previous['consecutive_failures'];
                $successes = (int) $previous['consecutive_successes'];
                $degraded = (int) $previous['consecutive_degraded'];
                $healthy = (int) $previous['consecutive_healthy'];
                $nextStatus = $rawStatus;
                $resolvedIncident = null;
                $now = (string) $result['checked_at'];

                if ($rawStatus === 'offline') {
                    $failures++;
                    $successes = 0;
                    $degraded = 0;
                    $healthy = 0;
                    if ($failures >= $failureThreshold) {
                        $nextStatus = 'offline';
                        if ($stableStatus !== 'offline') {
                            $stableStatus = 'offline';
                            $findIncident->execute(['ip' => $ip, 'type' => 'offline']);
                            if ($findIncident->fetch() === false) {
                                $priority = self::incidentPriority((string) $previous['category']);
                                $details = json_encode([
                                    'failure_threshold' => $failureThreshold,
                                    'consecutive_failures' => $failures,
                                ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                                $insertIncident->execute([
                                    'ip' => $ip,
                                    'name' => $previous['device_name'],
                                    'category' => $previous['category'],
                                    'type' => 'offline',
                                    'priority' => $priority,
                                    'started_at' => $now,
                                    'details' => $details === false ? '{}' : $details,
                                ]);
                                $incidentId = (int) $pdo->lastInsertId();
                                $queueNotification->execute([
                                    'event_key' => 'incident:' . $incidentId . ':offline',
                                    'incident_id' => $incidentId,
                                    'ip' => $ip,
                                    'event_type' => 'offline',
                                    'priority' => $priority,
                                    'next_attempt_at' => $now,
                                    'created_at' => $now,
                                ]);
                                $events[] = ['incident_id' => $incidentId, 'device_ip' => $ip, 'type' => 'offline', 'priority' => $priority];
                            }
                        }
                    } else {
                        $nextStatus = 'suspect';
                    }
                } elseif ($rawStatus === 'online') {
                    $failures = 0;
                    $successes++;
                    $isDegraded = (float) ($result['packet_loss_percent'] ?? 0) >= $lossThreshold
                        || (float) ($result['response_time'] ?? 0) >= $latencyThreshold;
                    if ($isDegraded) {
                        $degraded++;
                        $healthy = 0;
                    } else {
                        $healthy++;
                        $degraded = 0;
                    }

                    if ($stableStatus === 'offline' && $successes < $recoveryThreshold) {
                        $nextStatus = 'recovering';
                    } else {
                        $nextStatus = 'online';
                        if ($stableStatus === 'offline') {
                            $stableStatus = 'online';
                            $findIncident->execute(['ip' => $ip, 'type' => 'offline']);
                            $resolvedIncident = $findIncident->fetch();
                            if (is_array($resolvedIncident)) {
                                $duration = max(0, (int) (
                                    (new \DateTimeImmutable($now, new \DateTimeZone('UTC')))->getTimestamp()
                                    - (new \DateTimeImmutable((string) $resolvedIncident['started_at'], new \DateTimeZone('UTC')))->getTimestamp()
                                ));
                                $details = json_encode(['duration_seconds' => $duration], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                                $resolveIncident->execute([
                                    'resolved_at' => $now,
                                    'duration' => $duration,
                                    'details' => $details === false ? '{}' : $details,
                                    'id' => $resolvedIncident['id'],
                                ]);
                                $incidentId = (int) $resolvedIncident['id'];
                                $queueNotification->execute([
                                    'event_key' => 'incident:' . $incidentId . ':recovered',
                                    'incident_id' => $incidentId,
                                    'ip' => $ip,
                                    'event_type' => 'recovered',
                                    'priority' => self::incidentPriority((string) $previous['category']),
                                    'next_attempt_at' => $now,
                                    'created_at' => $now,
                                ]);
                                $events[] = ['incident_id' => $incidentId, 'device_ip' => $ip, 'type' => 'recovered', 'priority' => self::incidentPriority((string) $previous['category'])];
                            }
                        } elseif ($stableStatus === 'unknown') {
                            $stableStatus = 'online';
                        }
                    }

                    if ($nextStatus === 'online' && $degraded >= $instabilityThreshold) {
                        $findIncident->execute(['ip' => $ip, 'type' => 'instability']);
                        if ($findIncident->fetch() === false) {
                            $priority = 'low';
                            $details = json_encode([
                                'consecutive_degraded_checks' => $degraded,
                                'response_time_ms' => $result['response_time'] ?? null,
                                'packet_loss_percent' => $result['packet_loss_percent'] ?? null,
                            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                            $insertIncident->execute([
                                'ip' => $ip,
                                'name' => $previous['device_name'],
                                'category' => $previous['category'],
                                'type' => 'instability',
                                'priority' => $priority,
                                'started_at' => $now,
                                'details' => $details === false ? '{}' : $details,
                            ]);
                            $incidentId = (int) $pdo->lastInsertId();
                            $queueNotification->execute([
                                'event_key' => 'incident:' . $incidentId . ':instability',
                                'incident_id' => $incidentId,
                                'ip' => $ip,
                                'event_type' => 'instability',
                                'priority' => $priority,
                                'next_attempt_at' => $now,
                                'created_at' => $now,
                            ]);
                            $events[] = ['incident_id' => $incidentId, 'device_ip' => $ip, 'type' => 'instability', 'priority' => $priority];
                        }
                    } elseif ($healthy >= $recoveryThreshold) {
                        $findIncident->execute(['ip' => $ip, 'type' => 'instability']);
                        $instabilityIncident = $findIncident->fetch();
                        if (is_array($instabilityIncident)) {
                            $closeIncident->execute([
                                'resolved_at' => $now,
                                'details' => json_encode(['recovered_at' => $now], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}',
                                'id' => $instabilityIncident['id'],
                            ]);
                        }
                    }
                } else {
                    $nextStatus = 'error';
                }

                $packetLoss = isset($result['packet_loss_percent']) && is_numeric($result['packet_loss_percent'])
                    ? (float) $result['packet_loss_percent']
                    : null;
                if ($packetLoss !== null && ($packetLoss < 0 || $packetLoss > 100)) {
                    throw new \InvalidArgumentException('O percentual de perda de pacotes deve estar entre 0 e 100.');
                }

                $savePing->execute([
                    'ip' => $ip,
                    'status' => $rawStatus,
                    'response_time' => $result['response_time'] ?? null,
                    'packet_loss_percent' => $packetLoss,
                    'checked_at' => $now,
                ]);
                if ($previousStatus !== $nextStatus) {
                    $saveEvent->execute([
                        'ip' => $ip,
                        'status' => $nextStatus,
                        'response_time' => $result['response_time'],
                        'checked_at' => $now,
                    ]);
                    $transitions++;
                }
                $saveState->execute([
                    'ip' => $ip,
                    'status' => $nextStatus,
                    'response_time' => $result['response_time'] ?? null,
                    'checked_at' => $now,
                    'stable_status' => $stableStatus,
                    'consecutive_failures' => $failures,
                    'consecutive_successes' => $successes,
                    'consecutive_degraded' => $degraded,
                    'consecutive_healthy' => $healthy,
                    'packet_loss_percent' => $packetLoss,
                ]);
            }

            return ['transitions' => $transitions, 'events' => $events];
        }, 'save_monitor_results');
    }

    public function getIncidents(string $status = 'all', int $limit = 500): array
    {
        if (!in_array($status, ['all', 'active', 'resolved'], true)) {
            throw new \InvalidArgumentException('Filtro de incidentes inválido.');
        }
        $limit = max(1, min(1000, $limit));
        return $this->database->measure('list_incidents', static function (PDO $pdo) use ($status, $limit): array {
            $where = $status === 'all' ? '' : 'WHERE i.status = :status';
            $statement = $pdo->prepare(
                'SELECT i.*, COUNT(n.id) AS notification_count,
                        SUM(CASE WHEN n.status = \'sent\' THEN 1 ELSE 0 END) AS notifications_sent
                 FROM incidents i
                 LEFT JOIN notification_queue n ON n.incident_id = i.id
                 ' . $where . '
                 GROUP BY i.id
                 ORDER BY CASE WHEN i.status = \'active\' THEN 0 ELSE 1 END, i.started_at DESC
                 LIMIT :limit'
            );
            if ($status !== 'all') {
                $statement->bindValue(':status', $status);
            }
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->execute();
            $incidents = $statement->fetchAll();
            foreach ($incidents as &$incident) {
                $incident['details'] = json_decode((string) $incident['details_json'], true) ?: [];
                unset($incident['details_json']);
            }
            return $incidents;
        });
    }

    public function getRecentEvents(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return $this->database->measure('list_recent_events', static function (PDO $pdo) use ($limit): array {
            $statement = $pdo->prepare(
                'SELECT h.id, h.device_ip, d.device_name, d.category, h.status, h.response_time, h.checked_at
                 FROM status_history h
                 JOIN devices d ON d.device_ip = h.device_ip
                 ORDER BY h.id DESC LIMIT :limit'
            );
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->execute();
            return $statement->fetchAll();
        });
    }

    private static function incidentPriority(string $category): string
    {
        $normalized = mb_strtolower($category);
        if (str_contains($normalized, 'firewall') || str_contains($normalized, 'server')) {
            return 'critical';
        }
        if (str_contains($normalized, 'switch') || str_contains($normalized, 'core')) {
            return 'high';
        }
        return 'medium';
    }

    public function purgeHistory(int $retentionDays): int
    {
        $cutoff = (new DateTimeImmutable())->modify(sprintf('-%d days', $retentionDays))->format('Y-m-d H:i:s');
        return $this->database->measure('purge_history', static function (PDO $pdo) use ($cutoff): int {
            $statement = $pdo->prepare('DELETE FROM status_history WHERE checked_at < :cutoff');
            $statement->execute(['cutoff' => $cutoff]);
            return $statement->rowCount();
        });
    }
}
