<?php
declare(strict_types=1);

namespace NetworkMonitor;

use DateTimeImmutable;
use Throwable;

class Logger
{
    private const LEVELS = [
        'DEBUG' => 100,
        'INFO' => 200,
        'NOTICE' => 250,
        'WARNING' => 300,
        'ERROR' => 400,
        'CRITICAL' => 500,
        'ALERT' => 550,
    ];

    private const CHANNELS = [
        'app',
        'database',
        'api',
        'authentication',
        'email',
        'performance',
        'security',
        'cron',
    ];

    private string $requestId = '';
    private ?string $correlationId = null;
    private bool $writing = false;
    private readonly string $minimumLevel;
    private readonly int $maxFileBytes;
    private readonly int $retentionDays;
    private readonly int $maxArchiveBytes;
    private readonly string $projectRoot;

    public function __construct(private readonly string $directory, array $settings = [])
    {
        $level = strtoupper((string) ($settings['level'] ?? 'INFO'));
        $this->minimumLevel = isset(self::LEVELS[$level]) ? $level : 'INFO';
        $this->maxFileBytes = max(1024, (int) ($settings['max_file_bytes'] ?? 10485760));
        $this->retentionDays = max(1, (int) ($settings['retention_days'] ?? 30));
        $this->maxArchiveBytes = max($this->maxFileBytes, (int) ($settings['max_archive_bytes'] ?? 52428800));
        $this->projectRoot = dirname($directory);
        $this->requestId = PHP_SAPI === 'cli' ? '' : bin2hex(random_bytes(16));
    }

    public function setRequestContext(string $requestId, ?string $correlationId = null): void
    {
        $this->requestId = $requestId;
        $this->correlationId = $correlationId;
    }

    public function debug(string $message, array $context = []): void
    {
        $this->write('DEBUG', $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function notice(string $message, array $context = []): void
    {
        $this->write('NOTICE', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->write('CRITICAL', $message, $context);
    }

    public function alert(string $message, array $context = []): void
    {
        $this->write('ALERT', $message, $context);
    }

    public function log(
        string $level,
        string $module,
        string $action,
        string $message,
        array $context = [],
        ?float $executionTimeMs = null,
        string $status = 'success',
        ?string $channel = null
    ): void {
        $this->write($level, $message, $context, $module, $action, $executionTimeMs, $status, $channel);
    }

    public function exception(
        string $message,
        Throwable $exception,
        array $context = [],
        ?string $module = null,
        string $action = 'exception',
        ?string $channel = null
    ): void {
        $this->write(
            'ERROR',
            $message,
            $context,
            $module,
            $action,
            null,
            'failed',
            $channel,
            $exception
        );
    }

    private function write(
        string $level,
        string $message,
        array $context,
        ?string $module = null,
        ?string $action = null,
        ?float $executionTimeMs = null,
        string $status = 'success',
        ?string $channel = null,
        ?Throwable $exception = null
    ): void {
        if ($this->writing) {
            return;
        }

        $level = strtoupper($level);
        if (!isset(self::LEVELS[$level]) || self::LEVELS[$level] < self::LEVELS[$this->minimumLevel]) {
            return;
        }

        $this->writing = true;
        try {
            $origin = $this->origin();
            $module ??= $origin['module'];
            $action ??= $this->inferAction($message);
            $channel ??= $this->inferChannel($module, $level);
            if (!in_array($channel, self::CHANNELS, true)) {
                $channel = 'app';
            }

            $now = new DateTimeImmutable();
            $record = [
                'timestamp' => $now->format('Y-m-d\TH:i:s.uP'),
                'level' => $level,
                'module' => $module,
                'action' => $action,
                'message' => $this->redactString($message),
                'file' => $exception !== null
                    ? $this->relativePath($exception->getFile())
                    : $origin['file'],
                'line' => $exception?->getLine() ?? $origin['line'],
                'function' => $origin['function'],
                'request_id' => $this->requestId !== '' ? $this->requestId : null,
                'correlation_id' => $this->correlationId,
                'context' => $this->sanitize($context),
                'execution_time_ms' => $executionTimeMs === null ? null : round($executionTimeMs, 3),
                'status' => $status,
            ];
            if ($exception !== null) {
                $record['exception'] = $this->redactString($exception::class . ': ' . $exception->getMessage());
                $record['stack_trace'] = $this->redactString($exception->getTraceAsString());
            }

            $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded === false) {
                $encoded = '{"level":"ERROR","module":"Logger","action":"encode","message":"Log record encoding failed"}';
            }
            if (strlen($encoded) > 262144) {
                $record['message'] = substr($record['message'], 0, 4096);
                $record['context'] = ['truncated' => true];
                if (isset($record['stack_trace'])) {
                    $record['stack_trace'] = substr($record['stack_trace'], 0, 65536);
                }
                $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                if ($encoded === false) {
                    $encoded = '{"level":"ERROR","module":"Logger","action":"truncate","message":"Log record was too large"}';
                }
            }

            $this->append('app', $encoded, $now);
            $categoryFile = match ($level) {
                'DEBUG' => 'debug',
                'WARNING' => 'warning',
                'ERROR', 'CRITICAL', 'ALERT' => 'error',
                default => null,
            };
            if ($categoryFile !== null && $categoryFile !== $channel) {
                $this->append($categoryFile, $encoded, $now);
            }
            if ($channel !== 'app') {
                $this->append($channel, $encoded, $now);
            }
        } catch (Throwable $failure) {
            error_log('[NetworkMonitor Logger] ' . $this->redactString($failure->getMessage()));
        } finally {
            $this->writing = false;
        }
    }

    private function append(string $channel, string $encoded, DateTimeImmutable $now): void
    {
        $archiveDirectory = $this->directory . DIRECTORY_SEPARATOR . 'archive';
        if (!is_dir($archiveDirectory) && !@mkdir($archiveDirectory, 0770, true) && !is_dir($archiveDirectory)) {
            throw new \RuntimeException('Unable to create the log archive directory.');
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to create the log directory.');
        }

        $logPath = $this->directory . DIRECTORY_SEPARATOR . $channel . '.log';
        $lockPath = $this->directory . DIRECTORY_SEPARATOR . $channel . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open the log lock file.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Unable to lock the log file.');
            }

            clearstatcache(true, $logPath);
            if (is_file($logPath) && filesize($logPath) > 0) {
                $lastWrite = filemtime($logPath);
                $dateChanged = $lastWrite !== false && date('Y-m-d', $lastWrite) !== $now->format('Y-m-d');
                if ($dateChanged || filesize($logPath) >= $this->maxFileBytes) {
                    $suffix = $lastWrite === false ? $now->format('Y-m-d') : date('Y-m-d', $lastWrite);
                    $archivePath = $archiveDirectory . DIRECTORY_SEPARATOR
                        . $channel . '-' . $suffix . '-' . $now->format('His') . '-' . bin2hex(random_bytes(3)) . '.log';
                    if (!@rename($logPath, $archivePath)) {
                        throw new \RuntimeException('Unable to rotate the log file.');
                    }
                    @chmod($archivePath, 0660);
                    $this->pruneArchives($archiveDirectory, $now->getTimestamp());
                }
            }

            $written = @file_put_contents($logPath, $encoded . PHP_EOL, FILE_APPEND | LOCK_EX);
            if ($written === false) {
                throw new \RuntimeException('Unable to append to the log file.');
            }
            @chmod($logPath, 0660);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function pruneArchives(string $directory, int $now): void
    {
        $archives = [];
        $totalBytes = 0;
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.log') ?: [] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $modifiedAt = filemtime($path) ?: $now;
            $size = filesize($path) ?: 0;
            if ($modifiedAt < $now - ($this->retentionDays * 86400)) {
                @unlink($path);
                continue;
            }
            $archives[] = ['path' => $path, 'modified_at' => $modifiedAt, 'size' => $size];
            $totalBytes += $size;
        }

        usort($archives, static fn (array $left, array $right): int => $left['modified_at'] <=> $right['modified_at']);
        foreach ($archives as $archive) {
            if ($totalBytes <= $this->maxArchiveBytes) {
                break;
            }
            if (@unlink($archive['path'])) {
                $totalBytes -= $archive['size'];
            }
        }
    }

    private function sanitize(mixed $value, ?string $key = null, int $depth = 0): mixed
    {
        if ($key !== null && preg_match('/pass(word|wd)?|secret|token|api[_-]?key|authorization|cookie|credential|smtp_user|session|card/i', $key) === 1) {
            return '[REDACTED]';
        }
        if ($depth > 8) {
            return '[MAX_DEPTH]';
        }
        if (is_string($value)) {
            return $this->redactString($value);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        if (is_array($value)) {
            $sanitized = [];
            foreach ($value as $itemKey => $item) {
                $sanitized[$itemKey] = $this->sanitize($item, (string) $itemKey, $depth + 1);
            }
            return $sanitized;
        }
        if ($value instanceof Throwable) {
            return ['class' => $value::class, 'message' => $this->redactString($value->getMessage())];
        }
        if (is_object($value)) {
            return '[OBJECT ' . $value::class . ']';
        }
        if (is_resource($value)) {
            return '[RESOURCE]';
        }

        return '[UNSUPPORTED_VALUE]';
    }

    private function redactString(string $value): string
    {
        $value = preg_replace(
            '/\b(password|passwd|secret|token|api[_-]?key|authorization|cookie|credential|smtp[_-]?user(?:name)?|session[_-]?id|card[_-]?number)(\s*[=:]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i',
            '$1$2[REDACTED]',
            $value
        ) ?? '[REDACTED]';
        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [REDACTED]', $value) ?? '[REDACTED]';
        $value = preg_replace('/([a-z][a-z0-9+.-]*:\/\/)[^\/@\s:]+:[^\/@\s]+@/i', '$1[REDACTED]@', $value) ?? '[REDACTED]';
        return preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[REDACTED_EMAIL]', $value) ?? '[REDACTED]';
    }

    private function origin(): array
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $frame) {
            if (($frame['file'] ?? null) === __FILE__) {
                continue;
            }
            if (!isset($frame['file'])) {
                continue;
            }
            return [
                'module' => isset($frame['class']) ? basename(str_replace('\\', '/', $frame['class'])) : 'Application',
                'file' => $this->relativePath($frame['file']),
                'line' => $frame['line'] ?? null,
                'function' => isset($frame['class']) ? $frame['class'] . ($frame['type'] ?? '::') . ($frame['function'] ?? '') : ($frame['function'] ?? null),
            ];
        }
        return ['module' => 'Application', 'file' => null, 'line' => null, 'function' => null];
    }

    private function relativePath(string $path): string
    {
        $root = rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    private function inferAction(string $message): string
    {
        $action = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $message), '_'));
        return $action === '' ? 'event' : substr($action, 0, 80);
    }

    private function inferChannel(string $module, string $level): string
    {
        $name = strtolower($module);
        if (str_contains($name, 'database') || str_contains($name, 'repository')) {
            return 'database';
        }
        if (str_contains($name, 'api')) {
            return 'api';
        }
        if (str_contains($name, 'auth')) {
            return 'authentication';
        }
        if (str_contains($name, 'email')) {
            return 'email';
        }
        if (str_contains($name, 'monitor') || str_contains($name, 'scheduler')) {
            return 'cron';
        }
        if ($level === 'DEBUG') {
            return 'debug';
        }
        return 'app';
    }
}
