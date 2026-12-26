<?php
declare(strict_types=1);

namespace NetworkMonitor;

use Throwable;

final class ErrorHandler
{
    private static ?Logger $logger = null;
    private static bool $registered = false;
    private static ?string $memoryReserve = null;

    public static function register(Logger $logger): void
    {
        self::$logger = $logger;
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        self::$memoryReserve = str_repeat('R', 65536);

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return true;
            }

            $level = match ($severity) {
                E_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR => 'ERROR',
                E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING => 'WARNING',
                E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED => 'NOTICE',
                default => 'DEBUG',
            };
            self::$logger?->log(
                $level,
                'PHP',
                'runtime_error',
                $message,
                [
                    'file' => $file,
                    'line' => $line,
                    'php_error_level' => $severity,
                    'stack_trace' => debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
                ],
                null,
                'failed',
                'app'
            );
            return true;
        });

        set_exception_handler(static function (Throwable $exception): void {
            self::$logger?->exception('Exceção não tratada.', $exception, [], 'PHP', 'uncaught_exception');
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, sprintf(
                    "Erro PHP não tratado (%s) em %s:%d. Consulte logs/error.log.\n",
                    $exception::class,
                    $exception->getFile(),
                    $exception->getLine()
                ));
                exit(1);
            }
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo 'Erro interno do servidor. Consulte os logs da aplicação.';
        });

        register_shutdown_function(static function (): void {
            $error = error_get_last();
            if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                return;
            }
            self::$memoryReserve = null;
            self::$logger?->log(
                'CRITICAL',
                'PHP',
                'fatal_error',
                (string) $error['message'],
                ['file' => $error['file'], 'line' => $error['line'], 'php_error_level' => $error['type']],
                null,
                'failed',
                'app'
            );
        });
    }
}
