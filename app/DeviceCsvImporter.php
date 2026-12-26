<?php
declare(strict_types=1);

namespace NetworkMonitor;

use RuntimeException;
use Throwable;

final class DeviceCsvImporter
{
    private const MAX_FILE_BYTES = 5_242_880;
    private const MAX_ROWS = 5_000;

    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly MySqlDeviceCatalog $catalog,
        private readonly Logger $logger
    ) {
    }

    public function import(string $path): array
    {
        $rows = self::parse($path);
        $mysqlExisting = self::canonicalIpSet($this->catalog->getExistingIps());
        $sqliteExisting = self::canonicalIpSet($this->devices->getExistingIps());
        $candidates = [];
        $duplicates = $rows['duplicates'];

        foreach ($rows['devices'] as $device) {
            $canonicalIp = self::canonicalIp($device['device_ip']);
            if (isset($mysqlExisting[$canonicalIp]) || isset($sqliteExisting[$canonicalIp])) {
                $duplicates[] = [
                    'line' => $device['line'],
                    'device_ip' => $device['device_ip'],
                    'device_name' => $device['device_name'],
                    'reason' => 'IP já cadastrado',
                ];
                continue;
            }
            $candidates[] = $device;
        }

        foreach ($candidates as &$candidate) {
            unset($candidate['line']);
        }
        unset($candidate);

        $inserted = $this->catalog->insertDevices($candidates);
        try {
            $sqliteInserted = $this->devices->importDevices($inserted);
            if ($sqliteInserted !== count($inserted)) {
                throw new RuntimeException('O banco do monitor não confirmou a inclusão de todos os IPs.');
            }
        } catch (Throwable $exception) {
            $ipsToRemove = array_column($inserted, 'device_ip');
            try {
                $this->catalog->deleteDevices($ipsToRemove);
            } catch (Throwable $compensationException) {
                $this->logger->exception('Falha ao desfazer a importação parcial no catálogo MySQL.', $compensationException, [
                    'device_count' => count($ipsToRemove),
                ], 'DeviceCsvImporter', 'mysql_compensation_failed', 'database');
                throw new RuntimeException('A importação falhou e a sincronização entre os bancos precisa de verificação manual.', 0, $exception);
            }
            throw $exception;
        }

        return [
            'inserted' => count($inserted),
            'duplicates' => count($duplicates),
            'invalid' => count($rows['errors']),
            'duplicate_rows' => array_slice($duplicates, 0, 100),
            'errors' => array_slice($rows['errors'], 0, 100),
        ];
    }

    public static function parse(string $path): array
    {
        if (!is_file($path) || filesize($path) === false || filesize($path) > self::MAX_FILE_BYTES) {
            throw new \InvalidArgumentException('O CSV deve ter no máximo 5 MB.');
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException('Não foi possível ler o arquivo CSV enviado.');
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                throw new \InvalidArgumentException('O arquivo CSV está vazio.');
            }
            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            rewind($handle);
            $headers = fgetcsv($handle, 0, $delimiter, '"', '');
            if (!is_array($headers)) {
                throw new \InvalidArgumentException('Não foi possível ler o cabeçalho do CSV.');
            }
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]) ?? (string) $headers[0];
            $headerMap = [];
            foreach ($headers as $index => $header) {
                $headerMap[self::normalizeHeader((string) $header)] = $index;
            }
            $nameColumn = self::findHeader($headerMap, ['device_name', 'name', 'nome', 'dispositivo']);
            $ipColumn = self::findHeader($headerMap, ['device_ip', 'ip', 'endereco_ip', 'ip_address']);
            $categoryColumn = self::findHeader($headerMap, ['category', 'categoria', 'tipo']);
            if ($nameColumn === null || $ipColumn === null || $categoryColumn === null) {
                throw new \InvalidArgumentException('O CSV precisa ter as colunas device_name (nome), device_ip (IP) e category (categoria).');
            }

            $devices = [];
            $duplicates = [];
            $errors = [];
            $seen = [];
            $rowNumber = 1;
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $rowNumber++;
                if ($row === [null] || $row === []) {
                    continue;
                }
                if ($rowNumber > self::MAX_ROWS + 1) {
                    throw new \InvalidArgumentException('O CSV pode conter no máximo 5.000 linhas de dados.');
                }

                $name = self::field($row, $nameColumn);
                $ip = trim(self::field($row, $ipColumn));
                $category = self::field($row, $categoryColumn);
                if ($name === '' || $category === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    $errors[] = ['line' => $rowNumber, 'reason' => 'Nome, categoria ou endereço IP inválido'];
                    continue;
                }
                $ip = self::canonicalIp($ip);
                if (isset($seen[$ip])) {
                    $duplicates[] = [
                        'line' => $rowNumber,
                        'device_ip' => $ip,
                        'device_name' => $name,
                        'reason' => 'IP repetido no próprio CSV',
                    ];
                    continue;
                }
                if (mb_strlen($name) > 255 || mb_strlen($category) > 100) {
                    $errors[] = ['line' => $rowNumber, 'reason' => 'Nome excede 255 caracteres ou categoria excede 100 caracteres'];
                    continue;
                }
                $location = self::optionalField($row, $headerMap, ['location', 'localizacao', 'local']);
                $plant = self::optionalField($row, $headerMap, ['plant', 'planta']);
                $macAddress = self::optionalField($row, $headerMap, ['mac_address', 'mac', 'endereco_mac']);
                $serial = self::optionalField($row, $headerMap, ['serial', 'numero_serie']);
                if (($location !== null && mb_strlen($location) > 255)
                    || ($plant !== null && mb_strlen($plant) > 100)
                    || ($macAddress !== null && mb_strlen($macAddress) > 64)
                    || ($serial !== null && mb_strlen($serial) > 255)) {
                    $errors[] = ['line' => $rowNumber, 'reason' => 'Local, planta, MAC ou serial excede o limite permitido'];
                    continue;
                }

                $seen[$ip] = true;
                $devices[] = [
                    'line' => $rowNumber,
                    'device_name' => $name,
                    'device_ip' => $ip,
                    'category' => $category,
                    'location' => $location,
                    'plant' => $plant,
                    'mac_address' => $macAddress,
                    'serial' => $serial,
                    'enabled' => self::parseEnabled($row, $headerMap),
                ];
            }

            return ['devices' => $devices, 'duplicates' => $duplicates, 'errors' => $errors];
        } finally {
            fclose($handle);
        }
    }

    private static function normalizeHeader(string $header): string
    {
        $header = mb_strtolower(trim($header));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $header);
        $header = $ascii === false ? $header : $ascii;
        return preg_replace('/[^a-z0-9]+/', '_', $header) ?? $header;
    }

    private static function findHeader(array $headerMap, array $aliases): ?int
    {
        foreach ($aliases as $alias) {
            if (array_key_exists($alias, $headerMap)) {
                return $headerMap[$alias];
            }
        }
        return null;
    }

    private static function field(array $row, int $index): string
    {
        return trim((string) ($row[$index] ?? ''));
    }

    private static function optionalField(array $row, array $headerMap, array $aliases): ?string
    {
        $index = self::findHeader($headerMap, $aliases);
        if ($index === null) {
            return null;
        }
        $value = self::field($row, $index);
        return $value === '' ? null : $value;
    }

    private static function parseEnabled(array $row, array $headerMap): int
    {
        $index = self::findHeader($headerMap, ['enabled', 'ativo', 'habilitado']);
        if ($index === null) {
            return 1;
        }
        $value = mb_strtolower(self::field($row, $index));
        return in_array($value, ['0', 'false', 'nao', 'não', 'inativo', 'desabilitado'], true) ? 0 : 1;
    }

    private static function canonicalIpSet(array $ips): array
    {
        $canonical = [];
        foreach (array_keys($ips) as $ip) {
            $canonical[self::canonicalIp((string) $ip)] = true;
        }
        return $canonical;
    }

    private static function canonicalIp(string $ip): string
    {
        $packed = inet_pton($ip);
        return $packed === false ? $ip : (inet_ntop($packed) ?: $ip);
    }
}
