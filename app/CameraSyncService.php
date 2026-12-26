<?php
declare(strict_types=1);

namespace NetworkMonitor;

use PDO;
use RuntimeException;

final class CameraSyncService
{
    private const FIELD_ALIASES = [
        'name' => ['nome', 'camera', 'câmera', 'camera name', 'nome camera', 'device name', 'equipamento', 'identificacao', 'identificação'],
        'ip' => ['ip', 'endereco ip', 'endereço ip', 'ip address', 'device ip', 'endereco ipv4', 'endereço ipv4'],
        'location' => ['local', 'localizacao', 'localização', 'location', 'ambiente'],
        'sector' => ['setor', 'sector', 'area', 'área', 'departamento'],
        'manufacturer' => ['fabricante', 'manufacturer', 'marca', 'brand'],
        'model' => ['modelo', 'model'],
        'observations' => ['observacoes', 'observações', 'observacao', 'observação', 'observations', 'obs'],
    ];

    public function __construct(
        private readonly Database $database,
        private readonly CameraXlsmReader $reader,
        private readonly Logger $logger,
        private readonly string $sourcePath,
        private readonly string $lockPath,
        private readonly array $headerOverrides = []
    ) {
    }

    public function list(array $filters = []): array
    {
        return $this->database->measure('list_cameras', static function (PDO $pdo) use ($filters): array {
            $conditions = ['c.active = 1', 'c.source_present = 1'];
            $parameters = [];
            foreach (['name' => 'c.name', 'ip' => 'c.device_ip', 'sector' => 'c.sector', 'location' => 'c.location', 'manufacturer' => 'c.manufacturer'] as $key => $column) {
                $value = trim((string) ($filters[$key] ?? ''));
                if ($value !== '') {
                    $conditions[] = $column . ' LIKE :' . $key;
                    $parameters[$key] = '%' . $value . '%';
                }
            }
            $status = (string) ($filters['status'] ?? '');
            if ($status !== '' && !in_array($status, ['online', 'offline', 'error', 'suspect', 'recovering', 'unknown'], true)) {
                throw new \InvalidArgumentException('Filtro de status inválido.');
            }
            if ($status !== '') {
                $conditions[] = '(CASE WHEN d.enabled = 0 THEN \'unknown\' ELSE COALESCE(s.status, \'unknown\') END) = :status';
                $parameters['status'] = $status;
            }

            $stateColumns = array_column($pdo->query('PRAGMA table_info(device_state)')->fetchAll(), 'name');
            $lastCheckIsUtc = in_array('packets_sent', $stateColumns, true)
                ? 'CASE WHEN s.packets_sent IS NOT NULL THEN 1 ELSE 0 END'
                : '0';
            $statement = $pdo->prepare(
                'SELECT c.device_ip, c.name, c.location, c.sector, c.manufacturer, c.model,
                        c.observations, c.source_identifier, c.last_seen, c.last_sync_at,
                        d.enabled, COALESCE(s.status, \'unknown\') AS current_status,
                        s.response_time AS response_time, s.checked_at AS last_check,
                        ' . $lastCheckIsUtc . ' AS last_check_is_utc,
                        (SELECT h.checked_at FROM status_history h
                         WHERE h.device_ip = c.device_ip AND h.status IN (\'offline\', \'error\')
                         ORDER BY h.id DESC LIMIT 1) AS last_failure
                 FROM cameras c
                 JOIN devices d ON d.device_ip = c.device_ip
                 LEFT JOIN device_state s ON s.device_ip = c.device_ip
                 WHERE ' . implode(' AND ', $conditions) . '
                 ORDER BY c.sector COLLATE NOCASE, c.name COLLATE NOCASE
                 LIMIT 5000'
            );
            $statement->execute($parameters);
            return $statement->fetchAll();
        });
    }

    public function stats(): array
    {
        return $this->database->measure('get_camera_stats', static function (PDO $pdo): array {
            $row = $pdo->query(
                'SELECT COUNT(*) AS total,
                        SUM(CASE WHEN d.enabled = 1 AND s.status = \'online\' THEN 1 ELSE 0 END) AS online,
                        SUM(CASE WHEN d.enabled = 1 AND s.status = \'offline\' THEN 1 ELSE 0 END) AS offline,
                        SUM(CASE WHEN d.enabled = 1 AND s.status = \'error\' THEN 1 ELSE 0 END) AS error,
                        SUM(CASE WHEN d.enabled = 1 AND s.status = \'suspect\' THEN 1 ELSE 0 END) AS suspect,
                        SUM(CASE WHEN d.enabled = 1 AND s.status = \'recovering\' THEN 1 ELSE 0 END) AS recovering,
                        SUM(CASE WHEN d.enabled = 0 OR s.status IS NULL OR s.status = \'unknown\' THEN 1 ELSE 0 END) AS unknown,
                        AVG(CASE WHEN d.enabled = 1 AND s.status = \'online\' THEN s.response_time END) AS average_response_time_ms
                 FROM cameras c
                 JOIN devices d ON d.device_ip = c.device_ip
                 LEFT JOIN device_state s ON s.device_ip = c.device_ip
                 WHERE c.active = 1 AND c.source_present = 1'
            )->fetch();
            $total = (int) ($row['total'] ?? 0);
            $online = (int) ($row['online'] ?? 0);
            return [
                'total' => $total,
                'online' => $online,
                'offline' => (int) ($row['offline'] ?? 0),
                'error' => (int) ($row['error'] ?? 0),
                'suspect' => (int) ($row['suspect'] ?? 0),
                'recovering' => (int) ($row['recovering'] ?? 0),
                'unknown' => (int) ($row['unknown'] ?? 0),
                'percentage_online' => $total === 0 ? 0 : round($online * 100 / $total, 2),
                'average_response_time_ms' => $row['average_response_time_ms'] === null
                    ? null
                    : round((float) $row['average_response_time_ms'], 2),
            ];
        });
    }

    public function filters(): array
    {
        return $this->database->measure('get_camera_filters', static function (PDO $pdo): array {
            $values = [];
            foreach (['sector', 'location', 'manufacturer'] as $column) {
                $values[$column] = $pdo->query(
                    'SELECT DISTINCT ' . $column . ' FROM cameras
                     WHERE active = 1 AND source_present = 1 AND ' . $column . ' IS NOT NULL AND ' . $column . ' <> \'\'
                     ORDER BY ' . $column . ' COLLATE NOCASE'
                )->fetchAll(PDO::FETCH_COLUMN);
            }
            return $values;
        });
    }

    public function sync(bool $force = false): array
    {
        if ($this->sourcePath === '') {
            throw new RuntimeException('Configure NM_CAMERA_WORKBOOK com o caminho da planilha .xlsm.');
        }
        $lock = fopen($this->lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Não foi possível abrir o bloqueio da sincronização de câmeras.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Já existe uma sincronização de câmeras em andamento.');
        }
        try {
            return $this->syncLocked($force);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function syncLocked(bool $force): array
    {
        $sourceHash = hash_file('sha256', $this->sourcePath);
        if ($sourceHash === false) {
            throw new RuntimeException('Não foi possível calcular a assinatura da planilha.');
        }
        $lastHash = $this->database->connection()->query(
            'SELECT source_hash FROM camera_sync_history WHERE status = \'success\' ORDER BY id DESC LIMIT 1'
        )->fetchColumn();
        if (!$force && is_string($lastHash) && hash_equals($lastHash, $sourceHash)) {
            return ['skipped' => true, 'reason' => 'unchanged', 'imported' => 0, 'updated' => 0, 'ignored' => 0, 'errors' => []];
        }

        $startedAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $runId = $this->database->connection()->prepare(
            'INSERT INTO camera_sync_history (started_at, source_hash, status) VALUES (:started_at, :source_hash, \'running\')'
        );
        $runId->execute(['started_at' => $startedAt, 'source_hash' => $sourceHash]);
        $syncId = (int) $this->database->connection()->lastInsertId();

        try {
            $workbook = $this->reader->read($this->sourcePath);
            [$records, $ignored, $errors, $errorCount, $sheets] = $this->extractRecords($workbook);
            $result = $this->persist($records, $ignored, $errors, $errorCount, $sheets, $syncId, $sourceHash);
            $this->logger->log('INFO', 'CameraSyncService', 'camera_sync_completed', 'Sincronização de câmeras concluída.', $result, null, 'success', 'database');
            return $result;
        } catch (\Throwable $exception) {
            $finishedAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $this->database->measure('fail_camera_sync', static function (PDO $pdo) use ($syncId, $finishedAt, $exception): void {
                $statement = $pdo->prepare(
                    'UPDATE camera_sync_history SET completed_at = :completed_at, status = \'failed\', errors_json = :errors_json WHERE id = :id'
                );
                $statement->execute([
                    'completed_at' => $finishedAt,
                    'errors_json' => json_encode([['message' => $exception->getMessage()]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    'id' => $syncId,
                ]);
            });
            $this->logger->exception('Falha ao sincronizar câmeras da planilha.', $exception, ['sync_id' => $syncId], 'CameraSyncService', 'camera_sync_failed', 'database');
            throw $exception;
        }
    }

    public function history(): array
    {
        return $this->database->measure('get_camera_sync_history', static function (PDO $pdo): array {
            $rows = $pdo->query(
                'SELECT id, started_at, completed_at, status, imported_count, updated_count,
                        ignored_count, removed_count, error_count, errors_json, sheets_json
                 FROM camera_sync_history ORDER BY id DESC LIMIT 20'
            )->fetchAll();
            foreach ($rows as &$row) {
                $row['errors'] = json_decode((string) ($row['errors_json'] ?? '[]'), true) ?: [];
                $row['sheets'] = json_decode((string) ($row['sheets_json'] ?? '[]'), true) ?: [];
                unset($row['errors_json'], $row['sheets_json']);
            }
            return $rows;
        });
    }

    private function extractRecords(array $workbook): array
    {
        $records = [];
        $seen = [];
        $ignored = 0;
        $errors = [];
        $errorCount = 0;
        $sheets = [];
        $addError = static function (array $error) use (&$errors, &$errorCount): void {
            $errorCount++;
            if (count($errors) < 100) {
                $errors[] = $error;
            }
        };
        foreach ($workbook['sheets'] as $sheet) {
            $rows = $sheet['rows'] ?? [];
            $header = null;
            $mapping = [];
            foreach (array_slice($rows, 0, 20, true) as $rowIndex => $row) {
                $candidate = $this->mapHeaders($row);
                if (isset($candidate['name'], $candidate['ip'])) {
                    if ($header !== null) {
                        $addError([
                            'sheet' => (string) ($sheet['name'] ?? ''),
                            'row' => (int) ($sheet['row_numbers'][$rowIndex] ?? $rowIndex + 1),
                            'message' => 'Mais de uma linha possível de cabeçalho; aba ignorada.',
                        ]);
                        $mapping = [];
                        break;
                    }
                    $header = $rowIndex;
                    $mapping = $candidate;
                }
            }
            if ($header === null || !isset($mapping['name'], $mapping['ip'])) {
                continue;
            }
            $sheets[] = (string) ($sheet['name'] ?? '');
            foreach (array_slice($rows, $header + 1, null, true) as $rowIndex => $row) {
                if ($this->isEmptyRow($row)) {
                    continue;
                }
                $sourceRowNumber = (int) ($sheet['row_numbers'][$rowIndex] ?? $rowIndex + 1);
                $ip = trim((string) ($row[$mapping['ip']] ?? ''));
                if ($ip === '') {
                    $ignored++;
                    continue;
                }
                if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    $ignored++;
                    $addError(['sheet' => (string) ($sheet['name'] ?? ''), 'row' => $sourceRowNumber, 'message' => 'Endereço IP inválido.']);
                    continue;
                }
                $canonicalIp = inet_ntop(inet_pton($ip)) ?: $ip;
                $duplicateKey = strtolower($canonicalIp);
                if (isset($seen[$duplicateKey])) {
                    $ignored++;
                    $addError(['sheet' => (string) ($sheet['name'] ?? ''), 'row' => $sourceRowNumber, 'message' => 'IP repetido nesta planilha; registro ignorado.']);
                    continue;
                }
                $name = trim((string) ($row[$mapping['name']] ?? ''));
                if ($name === '') {
                    $ignored++;
                    $addError(['sheet' => (string) ($sheet['name'] ?? ''), 'row' => $sourceRowNumber, 'message' => 'Nome da câmera ausente; registro ignorado.']);
                    continue;
                }
                $seen[$duplicateKey] = true;
                $records[] = [
                    'device_ip' => $canonicalIp,
                    'name' => $name,
                    'location' => $this->mappedValue($row, $mapping, 'location'),
                    'sector' => $this->mappedValue($row, $mapping, 'sector'),
                    'manufacturer' => $this->mappedValue($row, $mapping, 'manufacturer'),
                    'model' => $this->mappedValue($row, $mapping, 'model'),
                    'observations' => $this->mappedValue($row, $mapping, 'observations'),
                    'source_identifier' => (string) ($sheet['name'] ?? '') . ':' . $sourceRowNumber,
                    'mapped_fields' => array_values(array_intersect(
                        ['location', 'sector', 'manufacturer', 'model', 'observations'],
                        array_keys($mapping)
                    )),
                ];
            }
        }
        if ($sheets === []) {
            throw new RuntimeException('Nenhuma aba apresentou cabeçalhos inequívocos de nome e IP. A sincronização foi cancelada sem alterar o catálogo.');
        }
        if ($records === []) {
            throw new RuntimeException('Nenhuma câmera válida foi encontrada; o catálogo existente foi preservado.');
        }
        return [$records, $ignored, $errors, $errorCount, $sheets];
    }

    private function mapHeaders(array $headers): array
    {
        $mapping = [];
        foreach ($headers as $index => $header) {
            $normalized = $this->normalizeHeader((string) $header);
            foreach (self::FIELD_ALIASES as $field => $aliases) {
                $override = trim((string) ($this->headerOverrides[$field] ?? ''));
                if ($override !== '') {
                    if ($normalized === $this->normalizeHeader($override)) {
                        if (isset($mapping[$field])) {
                            throw new RuntimeException('Cabeçalho configurado para o campo ' . $field . ' aparece mais de uma vez.');
                        }
                        $mapping[$field] = (int) $index;
                    }
                    continue;
                }
                $matches = in_array($normalized, array_map($this->normalizeHeader(...), $aliases), true);
                if ($field === 'ip' && preg_match('/^(ip|endereco ip|address ip)(?:\\b|\\s|\\()/u', $normalized) === 1) {
                    $matches = true;
                }
                if ($matches) {
                    if (isset($mapping[$field])) {
                        throw new RuntimeException('Cabeçalho ambíguo para o campo ' . $field . '; ajuste os títulos das colunas para continuar.');
                    }
                    $mapping[$field] = (int) $index;
                }
            }
        }
        return $mapping;
    }

    private function normalizeHeader(string $header): string
    {
        $header = mb_strtolower(trim($header));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $header);
        $header = $ascii === false ? $header : $ascii;
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $header));
    }

    private function mappedValue(array $row, array $mapping, string $field): ?string
    {
        if (!isset($mapping[$field])) {
            return null;
        }
        $value = trim((string) ($row[$mapping[$field]] ?? ''));
        return $value === '' ? null : mb_substr($value, 0, 2000);
    }

    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }
        return true;
    }

    private function persist(array $records, int $ignored, array $errors, int $errorCount, array $sheets, int $syncId, string $sourceHash): array
    {
        return $this->database->transaction(static function (PDO $pdo) use ($records, $ignored, $errors, $errorCount, $sheets, $syncId, $sourceHash): array {
            $imported = 0;
            $updated = 0;
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $findCamera = $pdo->prepare('SELECT device_ip FROM cameras WHERE device_ip = :ip');
            $findDevice = $pdo->prepare('SELECT device_name FROM devices WHERE device_ip = :ip');
            $insertDevice = $pdo->prepare(
                'INSERT INTO devices (device_name, device_ip, category, location, plant, mac_address, serial, enabled, created_at, updated_at)
                 VALUES (:name, :ip, \'CFTV\', :location, :sector, NULL, NULL, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
            );
            $insertState = $pdo->prepare(
                'INSERT OR IGNORE INTO device_state (device_ip, status, response_time, checked_at)
                 VALUES (:ip, \'unknown\', NULL, NULL)'
            );
            $upsertCamera = $pdo->prepare(
                'INSERT INTO cameras (device_ip, name, location, sector, manufacturer, model, observations,
                    source, source_identifier, active, source_present, last_seen, last_sync_at, created_at, updated_at)
                 VALUES (:ip, :name, :location, :sector, :manufacturer, :model, :observations,
                    \'xlsm\', :source_identifier, 1, 1, :last_seen, :last_sync_at, :created_at, :updated_at)
                 ON CONFLICT(device_ip) DO UPDATE SET
                    name = excluded.name,
                    location = CASE WHEN :update_location = 1 THEN excluded.location ELSE cameras.location END,
                    sector = CASE WHEN :update_sector = 1 THEN excluded.sector ELSE cameras.sector END,
                    manufacturer = CASE WHEN :update_manufacturer = 1 THEN excluded.manufacturer ELSE cameras.manufacturer END,
                    model = CASE WHEN :update_model = 1 THEN excluded.model ELSE cameras.model END,
                    observations = CASE WHEN :update_observations = 1 THEN excluded.observations ELSE cameras.observations END,
                    source_identifier = excluded.source_identifier,
                    active = 1,
                    source_present = 1,
                    last_seen = excluded.last_seen,
                    last_sync_at = excluded.last_sync_at,
                    updated_at = excluded.updated_at'
            );
            foreach ($records as $record) {
                $findDevice->execute(['ip' => $record['device_ip']]);
                $deviceName = $findDevice->fetchColumn();
                if ($deviceName === false) {
                    $insertDevice->execute([
                        'name' => $record['name'], 'ip' => $record['device_ip'],
                        'location' => $record['location'], 'sector' => $record['sector'],
                    ]);
                    $insertState->execute(['ip' => $record['device_ip']]);
                }
                $findCamera->execute(['ip' => $record['device_ip']]);
                if ($findCamera->fetchColumn() === false) {
                    $imported++;
                } else {
                    $updated++;
                }
                $cameraParameters = $record;
                $cameraParameters['ip'] = $cameraParameters['device_ip'];
                $mappedFields = $cameraParameters['mapped_fields'];
                unset($cameraParameters['device_ip'], $cameraParameters['mapped_fields']);
                foreach (['location', 'sector', 'manufacturer', 'model', 'observations'] as $field) {
                    $cameraParameters['update_' . $field] = in_array($field, $mappedFields, true) ? 1 : 0;
                }
                $upsertCamera->execute($cameraParameters + [
                    'last_seen' => $now, 'last_sync_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $pdo->exec('CREATE TEMP TABLE IF NOT EXISTS camera_sync_seen (device_ip TEXT PRIMARY KEY)');
            $pdo->exec('DELETE FROM temp.camera_sync_seen');
            $markSeen = $pdo->prepare('INSERT OR IGNORE INTO camera_sync_seen (device_ip) VALUES (:ip)');
            foreach ($records as $record) {
                $markSeen->execute(['ip' => $record['device_ip']]);
            }
            $markSeen->closeCursor();
            unset($markSeen);
            $removed =             $pdo->exec(
                'UPDATE cameras SET source_present = 0
                 WHERE active = 1 AND source_present = 1 AND NOT EXISTS (
                    SELECT 1 FROM camera_sync_seen seen WHERE seen.device_ip = cameras.device_ip
                 )'
            );
            $summary = [
                'sync_id' => $syncId,
                'imported' => $imported,
                'updated' => $updated,
                'ignored' => $ignored,
                'removed' => $removed,
                'error_count' => $errorCount,
                'errors' => $errors,
                'sheets' => $sheets,
            ];
            $history = $pdo->prepare(
                'UPDATE camera_sync_history SET completed_at = :completed, status = \'success\',
                    imported_count = :imported, updated_count = :updated, ignored_count = :ignored,
                    removed_count = :removed, error_count = :error_count, errors_json = :errors_json, sheets_json = :sheets_json,
                    source_hash = :source_hash WHERE id = :id'
            );
            $history->execute([
                'completed' => $now,
                'imported' => $imported,
                'updated' => $updated,
                'ignored' => $ignored,
                'removed' => $removed,
                'error_count' => $errorCount,
                'errors_json' => json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'sheets_json' => json_encode($sheets, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'source_hash' => $sourceHash,
                'id' => $syncId,
            ]);
            return $summary;
        }, 'sync_cameras');
    }
}
