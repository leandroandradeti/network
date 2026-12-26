<?php
declare(strict_types=1);

namespace NetworkMonitor;

use RuntimeException;

final class AppContext
{
    public readonly Logger $logger;
    public readonly Database $database;
    public readonly DeviceRepository $devices;
    public readonly EmailService $email;
    public readonly Monitor $monitor;
    public readonly ?DeviceCsvImporter $deviceCsvImporter;
    public readonly ?string $deviceCsvImportUnavailableReason;
    public readonly CameraSyncService $cameras;

    public function __construct(public readonly array $config)
    {
        date_default_timezone_set('UTC');
        $this->logger = new Logger($config['paths']['logs'], $config['logging'] ?? []);
        ErrorHandler::register($this->logger);

        foreach ([$config['paths']['storage'], $config['paths']['cache'], $config['paths']['config']] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
                $exception = new RuntimeException('Não foi possível criar o diretório de armazenamento: ' . $directory);
                $this->logger->exception('Falha ao inicializar diretório da aplicação.', $exception, ['directory' => $directory], 'AppContext', 'initialize_storage');
                throw $exception;
            }
        }

        $this->database = new Database($config['paths']['database'], $this->logger, $config['logging'] ?? []);
        $this->database->migrate();
        $this->devices = new DeviceRepository($this->database);
        $this->cameras = new CameraSyncService(
            $this->database,
            new CameraXlsmReader(),
            $this->logger,
            $config['cameras']['workbook'],
            $config['paths']['cache'] . DIRECTORY_SEPARATOR . 'camera-sync.lock',
            $config['cameras']['header_overrides'] ?? []
        );
        $importDatabase = $config['import_database'] ?? null;
        if (is_array($importDatabase) && !in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            $this->deviceCsvImporter = null;
            $this->deviceCsvImportUnavailableReason = 'Importação CSV indisponível: o driver pdo_mysql não está habilitado no PHP deste servidor.';
            $this->logger->log('WARNING', 'AppContext', 'csv_import_driver_missing', $this->deviceCsvImportUnavailableReason, [], null, 'disabled', 'configuration');
        } elseif (is_array($importDatabase)) {
            $this->deviceCsvImporter = new DeviceCsvImporter(
                $this->devices,
                new MySqlDeviceCatalog($importDatabase),
                $this->logger
            );
            $this->deviceCsvImportUnavailableReason = null;
        } else {
            $this->deviceCsvImporter = null;
            $this->deviceCsvImportUnavailableReason = 'Importação CSV indisponível: configure o catálogo MySQL local.';
        }
        $this->email = new EmailService($config['email'], $config['paths']['config'], $this->logger);
        $this->monitor = new Monitor($config, $this->devices, $this->logger, $this->email);
        $this->logger->info('Contexto da aplicação inicializado.', ['database' => basename($config['paths']['database'])]);
    }
}
