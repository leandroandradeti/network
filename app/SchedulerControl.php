<?php
declare(strict_types=1);

namespace NetworkMonitor;

use RuntimeException;

final class SchedulerControl
{
    private readonly string $path;

    public function __construct(string $cacheDirectory)
    {
        $this->path = $cacheDirectory . DIRECTORY_SEPARATOR . 'scheduler.json';
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->read()['enabled'] ?? true);
    }

    public function setEnabled(bool $enabled): void
    {
        $state = $this->read();
        $state['enabled'] = $enabled;
        $state['updated_at'] = (new \DateTimeImmutable())->format(DATE_ATOM);
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Não foi possível criar o diretório de configuração do scheduler.');
        }

        $temporaryPath = $this->path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents($temporaryPath, $json, LOCK_EX) === false) {
            throw new RuntimeException('Não foi possível salvar o estado do scheduler.');
        }
        if (!rename($temporaryPath, $this->path)) {
            @unlink($temporaryPath);
            throw new RuntimeException('Não foi possível ativar o novo estado do scheduler.');
        }
    }

    public function hasRunningLoop(string $lockPath): bool
    {
        $handle = fopen($lockPath, 'c');
        if ($handle === false) {
            return false;
        }
        $running = !flock($handle, LOCK_EX | LOCK_NB);
        if (!$running) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return $running;
    }

    private function read(): array
    {
        if (!is_file($this->path)) {
            return ['enabled' => true];
        }

        $contents = file_get_contents($this->path);
        if ($contents === false) {
            throw new RuntimeException('Não foi possível ler o estado do scheduler.');
        }
        $state = json_decode($contents, true);
        if (!is_array($state) || !array_key_exists('enabled', $state)) {
            throw new RuntimeException('O arquivo de estado do scheduler está inválido.');
        }

        return $state;
    }
}
