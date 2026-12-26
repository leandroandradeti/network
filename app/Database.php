<?php
declare(strict_types=1);

namespace NetworkMonitor;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class Database
{
    private ?PDO $connection = null;

    public function __construct(
        private readonly string $path,
        private readonly ?Logger $logger = null,
        private readonly array $loggingSettings = []
    ) {
        if (!extension_loaded('pdo_sqlite')) {
            $exception = new RuntimeException('A extensão pdo_sqlite do PHP precisa estar habilitada.');
            $this->logger?->exception('Extensão SQLite ausente durante inicialização do banco.', $exception, [], 'Database', 'sqlite_extension_missing', 'database');
            throw $exception;
        }
        if (!is_file($path)) {
            $exception = new RuntimeException('O banco de dados existente não foi encontrado: ' . $path);
            $this->logger?->exception('Arquivo do banco SQLite não encontrado.', $exception, ['database' => basename($path)], 'Database', 'database_file_missing', 'database');
            throw $exception;
        }
    }

    public function connection(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        $startedAt = hrtime(true);
        try {
            $this->connection = new PDO('sqlite:' . $this->path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $this->connection->exec('PRAGMA busy_timeout = 5000');
            $this->connection->exec('PRAGMA foreign_keys = ON');
            $this->logger?->debug('Conexão SQLite estabelecida.', ['database' => basename($this->path)]);
        } catch (PDOException $exception) {
            $this->logger?->exception('Falha ao conectar ao banco SQLite.', $exception, ['database' => basename($this->path)], 'Database', 'connect', 'database');
            throw $exception;
        } finally {
            $this->logSlowOperation('connect', $startedAt);
        }

        return $this->connection;
    }

    public function migrate(): void
    {
        $pdo = $this->connection();
        $startedAt = hrtime(true);
        try {
            $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
            if ($version >= 3) {
                $this->logger?->log('INFO', 'Database', 'schema_ready', 'Schema SQLite verificado e pronto.', [
                    'user_version' => $version,
                    'database' => basename($this->path),
                ], $this->elapsedMilliseconds($startedAt), 'ready', 'database');
                return;
            }
            $pdo->exec('PRAGMA journal_mode = WAL');
            $this->logger?->log('INFO', 'Database', 'migration_started', 'Iniciando migração aditiva do banco SQLite.', ['database' => basename($this->path), 'from_version' => $version], null, 'started', 'database');
            if ($version < 1) {
                $pdo->exec('BEGIN IMMEDIATE');
                $columns = $pdo->query('PRAGMA table_info(devices)')->fetchAll();
                if (!in_array('enabled', array_column($columns, 'name'), true)) {
                    $pdo->exec('ALTER TABLE devices ADD COLUMN enabled INTEGER NOT NULL DEFAULT 1');
                }

                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS device_state (
                        device_ip TEXT PRIMARY KEY NOT NULL,
                        status TEXT NOT NULL DEFAULT \'unknown\',
                        response_time REAL NULL,
                        checked_at TEXT NULL,
                        FOREIGN KEY(device_ip) REFERENCES devices(device_ip) ON DELETE CASCADE
                    )'
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_devices_enabled_category_name ON devices(enabled, category, device_name)');
                $pdo->exec(
                    'INSERT OR IGNORE INTO device_state (device_ip, status, response_time, checked_at)
                     SELECT d.device_ip,
                            COALESCE((SELECT h.status FROM status_history h WHERE h.device_ip = d.device_ip ORDER BY h.id DESC LIMIT 1), \'unknown\'),
                            (SELECT h.response_time FROM status_history h WHERE h.device_ip = d.device_ip ORDER BY h.id DESC LIMIT 1),
                            (SELECT h.checked_at FROM status_history h WHERE h.device_ip = d.device_ip ORDER BY h.id DESC LIMIT 1)
                     FROM devices d
                     LEFT JOIN device_state s ON s.device_ip = d.device_ip
                     WHERE s.device_ip IS NULL'
                );
                $pdo->exec('PRAGMA user_version = 1');
                $pdo->exec('COMMIT');
                $version = 1;
            }

            if ($version < 2) {
                $pdo->exec('BEGIN IMMEDIATE');
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS cameras (
                        device_ip TEXT PRIMARY KEY NOT NULL,
                        name TEXT NOT NULL,
                        location TEXT NULL,
                        sector TEXT NULL,
                        manufacturer TEXT NULL,
                        model TEXT NULL,
                        observations TEXT NULL,
                        source TEXT NOT NULL DEFAULT \'xlsm\',
                        source_identifier TEXT NULL,
                        active INTEGER NOT NULL DEFAULT 1,
                        source_present INTEGER NOT NULL DEFAULT 1,
                        last_seen TEXT NULL,
                        last_sync_at TEXT NULL,
                        created_at TEXT NOT NULL,
                        updated_at TEXT NOT NULL,
                        FOREIGN KEY(device_ip) REFERENCES devices(device_ip) ON UPDATE CASCADE ON DELETE RESTRICT
                    )'
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cameras_name ON cameras(name)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cameras_sector ON cameras(sector)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cameras_location ON cameras(location)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cameras_manufacturer ON cameras(manufacturer)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cameras_active_status ON cameras(active, source_present)');
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS camera_sync_history (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        started_at TEXT NOT NULL,
                        completed_at TEXT NULL,
                        status TEXT NOT NULL,
                        source_hash TEXT NULL,
                        imported_count INTEGER NOT NULL DEFAULT 0,
                        updated_count INTEGER NOT NULL DEFAULT 0,
                        ignored_count INTEGER NOT NULL DEFAULT 0,
                        removed_count INTEGER NOT NULL DEFAULT 0,
                        error_count INTEGER NOT NULL DEFAULT 0,
                        errors_json TEXT NOT NULL DEFAULT \'[]\',
                        sheets_json TEXT NOT NULL DEFAULT \'[]\'
                    )'
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_camera_sync_history_started ON camera_sync_history(started_at DESC)');
                $pdo->exec('PRAGMA user_version = 2');
                $pdo->exec('COMMIT');
                $version = 2;
            }

            if ($version < 3) {
                $pdo->exec('BEGIN IMMEDIATE');
                $pdo->exec('ALTER TABLE device_state ADD COLUMN stable_status TEXT NOT NULL DEFAULT \'unknown\'');
                $pdo->exec('ALTER TABLE device_state ADD COLUMN consecutive_failures INTEGER NOT NULL DEFAULT 0');
                $pdo->exec('ALTER TABLE device_state ADD COLUMN consecutive_successes INTEGER NOT NULL DEFAULT 0');
                $pdo->exec('ALTER TABLE device_state ADD COLUMN consecutive_degraded INTEGER NOT NULL DEFAULT 0');
                $pdo->exec('ALTER TABLE device_state ADD COLUMN consecutive_healthy INTEGER NOT NULL DEFAULT 0');
                $pdo->exec('ALTER TABLE device_state ADD COLUMN packet_loss_percent REAL NULL');
                $pdo->exec(
                    'UPDATE device_state
                     SET stable_status = CASE
                        WHEN status IN (\'online\', \'offline\') THEN status
                        WHEN status = \'suspect\' THEN \'online\'
                        WHEN status = \'recovering\' THEN \'offline\'
                        ELSE \'unknown\'
                     END'
                );
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS ping_history (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        device_ip TEXT NOT NULL,
                        status TEXT NOT NULL,
                        response_time REAL NULL,
                        packet_loss_percent REAL NULL,
                        checked_at TEXT NOT NULL,
                        FOREIGN KEY(device_ip) REFERENCES devices(device_ip) ON DELETE CASCADE
                    )'
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ping_history_device_checked ON ping_history(device_ip, checked_at DESC, id DESC)');
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS incidents (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        device_ip TEXT NOT NULL,
                        device_name TEXT NOT NULL,
                        category TEXT NOT NULL,
                        type TEXT NOT NULL,
                        priority TEXT NOT NULL,
                        status TEXT NOT NULL DEFAULT \'active\',
                        started_at TEXT NOT NULL,
                        resolved_at TEXT NULL,
                        duration_seconds INTEGER NULL,
                        details_json TEXT NOT NULL DEFAULT \'{}\',
                        FOREIGN KEY(device_ip) REFERENCES devices(device_ip) ON DELETE RESTRICT
                    )'
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_incidents_status_started ON incidents(status, started_at DESC)');
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_incidents_device_started ON incidents(device_ip, started_at DESC)');
                $pdo->exec(
                    'CREATE UNIQUE INDEX IF NOT EXISTS idx_incidents_one_active_type
                     ON incidents(device_ip, type) WHERE status = \'active\''
                );
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS notification_queue (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        event_key TEXT NOT NULL UNIQUE,
                        incident_id INTEGER NOT NULL,
                        device_ip TEXT NOT NULL,
                        event_type TEXT NOT NULL,
                        priority TEXT NOT NULL,
                        status TEXT NOT NULL DEFAULT \'queued\',
                        attempt_count INTEGER NOT NULL DEFAULT 0,
                        next_attempt_at TEXT NOT NULL,
                        last_attempt_at TEXT NULL,
                        sent_at TEXT NULL,
                        last_error TEXT NULL,
                        created_at TEXT NOT NULL,
                        FOREIGN KEY(incident_id) REFERENCES incidents(id) ON DELETE RESTRICT,
                        FOREIGN KEY(device_ip) REFERENCES devices(device_ip) ON DELETE RESTRICT
                    )'
                );
                $pdo->exec('CREATE INDEX IF NOT EXISTS idx_notification_queue_ready ON notification_queue(status, next_attempt_at, id)');
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS monitor_settings (
                        setting_key TEXT PRIMARY KEY NOT NULL,
                        setting_value TEXT NOT NULL,
                        updated_at TEXT NOT NULL
                    )'
                );
                $pdo->exec('PRAGMA user_version = 3');
                $pdo->exec('COMMIT');
            }
            $this->logger?->log('INFO', 'Database', 'migration_completed', 'Migração do banco SQLite concluída.', ['user_version' => 3], $this->elapsedMilliseconds($startedAt), 'success', 'database');
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            $this->logger?->exception('Falha na migração do banco SQLite.', $exception, ['database' => basename($this->path)], 'Database', 'migration_failed', 'database');
            throw $exception;
        }
    }

    public function measure(string $operation, callable $callback): mixed
    {
        $startedAt = hrtime(true);
        try {
            $result = $callback($this->connection());
            $this->logger?->log('DEBUG', 'Database', 'operation_completed', 'Operação SQLite concluída.', [
                'operation' => $operation,
            ], $this->elapsedMilliseconds($startedAt), 'success', 'database');
            return $result;
        } catch (Throwable $exception) {
            $this->logger?->exception('Falha em operação SQLite.', $exception, ['operation' => $operation], 'Database', $operation . '_failed', 'database');
            throw $exception;
        } finally {
            $this->logSlowOperation($operation, $startedAt);
        }
    }

    public function transaction(callable $operation, string $name = 'transaction'): mixed
    {
        $pdo = $this->connection();
        $startedAt = hrtime(true);
        try {
            $pdo->beginTransaction();
            $result = $operation($pdo);
            $pdo->commit();
            $this->logger?->log('DEBUG', 'Database', 'transaction_completed', 'Transação SQLite concluída.', [
                'operation' => $name,
            ], $this->elapsedMilliseconds($startedAt), 'success', 'database');
            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->logger?->exception('Falha em transação SQLite.', $exception, ['operation' => $name], 'Database', $name . '_failed', 'database');
            throw $exception;
        } finally {
            $this->logSlowOperation($name, $startedAt);
        }
    }

    private function logSlowOperation(string $operation, int $startedAt): void
    {
        $duration = $this->elapsedMilliseconds($startedAt);
        if ($duration >= (int) ($this->loggingSettings['slow_query_ms'] ?? 250)) {
            $this->logger?->log(
                'WARNING',
                'Database',
                'slow_operation',
                'Operação SQLite excedeu o limite de desempenho.',
                ['operation' => $operation],
                $duration,
                'completed',
                'performance'
            );
        }
    }

    private function elapsedMilliseconds(int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1_000_000;
    }
}
