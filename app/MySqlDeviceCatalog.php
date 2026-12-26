<?php
declare(strict_types=1);

namespace NetworkMonitor;

use PDO;
use RuntimeException;

final class MySqlDeviceCatalog
{
    private ?PDO $connection = null;

    public function __construct(private readonly array $settings)
    {
        if (!extension_loaded('pdo_mysql')) {
            throw new RuntimeException('A extensão pdo_mysql do PHP precisa estar habilitada para importar planilhas.');
        }
    }

    public function connection(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        $host = (string) ($this->settings['host'] ?? '127.0.0.1');
        $port = (int) ($this->settings['port'] ?? 3306);
        $database = (string) ($this->settings['database'] ?? 'network_monitor');
        $charset = (string) ($this->settings['charset'] ?? 'utf8mb4');
        if (preg_match('/^[a-zA-Z0-9_]+$/', $database) !== 1 || preg_match('/^[a-zA-Z0-9_]+$/', $charset) !== 1) {
            throw new RuntimeException('A configuração do catálogo MySQL contém valores inválidos.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);
        $this->connection = new PDO($dsn, (string) ($this->settings['username'] ?? ''), (string) ($this->settings['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->connection->query('SELECT device_ip FROM devices LIMIT 0');

        return $this->connection;
    }

    public function getExistingIps(): array
    {
        $existing = [];
        $statement = $this->connection()->query('SELECT device_ip FROM devices');
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $ip) {
            $existing[(string) $ip] = true;
        }

        return $existing;
    }

    public function insertDevices(array $devices): array
    {
        if ($devices === []) {
            return [];
        }

        $pdo = $this->connection();
        $inserted = [];
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'INSERT IGNORE INTO devices
                    (device_ip, device_name, category, location, plant, mac_address, serial, enabled)
                 VALUES
                    (:device_ip, :device_name, :category, :location, :plant, :mac_address, :serial, :enabled)'
            );
            foreach ($devices as $device) {
                $statement->execute([
                    'device_ip' => $device['device_ip'],
                    'device_name' => $device['device_name'],
                    'category' => $device['category'],
                    'location' => $device['location'],
                    'plant' => $device['plant'],
                    'mac_address' => $device['mac_address'],
                    'serial' => $device['serial'],
                    'enabled' => $device['enabled'],
                ]);
                if ($statement->rowCount() === 1) {
                    $inserted[] = $device;
                }
            }
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return $inserted;
    }

    public function deleteDevices(array $ips): void
    {
        if ($ips === []) {
            return;
        }

        $pdo = $this->connection();
        $statement = $pdo->prepare('DELETE FROM devices WHERE device_ip = :device_ip');
        $pdo->beginTransaction();
        try {
            foreach ($ips as $ip) {
                $statement->execute(['device_ip' => $ip]);
            }
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

}
