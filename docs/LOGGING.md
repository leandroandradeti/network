# Logging and operational diagnostics

The PHP application uses one `NetworkMonitor\Logger` service for HTTP requests, the CLI monitor, SQLite operations, email integration, security events, and PHP runtime errors. The archived Python application under `py/` is legacy and is not loaded by the PHP application.

## Files

All paths are relative to the repository root:

| File | Contents |
|---|---|
| `logs/app.log` | Every event accepted by the configured minimum level |
| `logs/error.log` | `ERROR`, `CRITICAL`, and `ALERT` events |
| `logs/warning.log` | `WARNING` events |
| `logs/debug.log` | `DEBUG` events |
| `logs/database.log` | SQLite connection, migration, and operation failures/events |
| `logs/api.log` | HTTP request summaries and API failures |
| `logs/authentication.log` | Failed HTTP Basic authentication attempts |
| `logs/email.log` | SMTP tests, report delivery, and email configuration changes |
| `logs/performance.log` | Slow HTTP requests, SQLite operations, and monitor measurements |
| `logs/security.log` | Authorization-scope blocks and security events |
| `logs/cron.log` | CLI monitor and scheduler lifecycle/cycle records |
| `logs/archive/` | Rotated log files with channel and date in the filename |

Files are created when the first event for that level/channel is written. Each line is a standalone JSON object, so files can be queried with `jq`, PowerShell `ConvertFrom-Json`, or standard log collectors. `app.log` is the canonical stream; matching events are also copied to their category and severity files for convenient filtering.

Common fields include a microsecond ISO-8601 timestamp, level, module, action, message, source file/line/function, request and correlation IDs when available, sanitized context, execution time, status, and (for exceptions) exception class/message and full stack trace. HTTP clients receive `X-Request-Id`; a valid `X-Correlation-ID` is propagated into all events for that request.

## Events and automatic capture

- Every HTTP request logs method, route, status, duration, and request ID. Request bodies, cookies, headers, and response bodies are not logged.
- Failed authentication, rejected validation, unhandled API errors, and PHP runtime errors are recorded with their responsible module and operation.
- SQLite failures/migrations are written to `database.log`; read and write operations crossing `NM_SLOW_QUERY_MS` also go to `performance.log`. SQL parameter values are not logged.
- Monitor cycle start/completion/failure, scheduler lifecycle, skipped overlapping cycles, duration, device counts, transitions, and peak PHP memory are recorded in `cron.log`.
- Email configuration changes and SMTP/report successes are logged without including addresses, usernames, or credentials.
- PHP warnings/notices/errors are routed to the logger. Uncaught exceptions and fatal shutdown errors are recorded with stack/source details; HTTP responses remain generic and do not expose stack traces.

The PHP application has no JavaScript promise or session-login subsystem. A failed HTTP Basic credential check is logged without recording the supplied username/password. Successful requests are represented by their API request summary rather than recording credentials or a user identity.

## Privacy and security

Sensitive context keys (passwords, tokens, authorization, cookies, API keys, credentials, sessions, card data, and SMTP usernames) are replaced with a redaction marker. String values are additionally scanned for credential assignments, bearer credentials, URL credentials, and email-address patterns. The API does not include request bodies or authentication headers in log context.

Logs can still contain operational identifiers such as route paths, device IPs, database operation names, and PHP source paths. Restrict filesystem access to the application/service account and administrators. Keep `logs/` outside the web document root; `logs/.htaccess` is defense in depth for Apache configurations that allow overrides, not a substitute for VirtualHost access controls. Never enable public access to log files.

Logger failures do not interrupt application operations: the logger falls back to PHP's configured `error_log` and suppresses recursive logging. Files are created with restrictive permissions where the platform supports `chmod`; on Windows, set equivalent NTFS ACLs on the project `logs/` directory.

## Level, rotation, and retention

Set environment variables before starting Apache/PHP or the CLI process:

| Variable | Default | Meaning |
|---|---:|---|
| `NM_LOG_LEVEL` | `INFO` | Minimum level written; valid levels: `DEBUG`, `INFO`, `NOTICE`, `WARNING`, `ERROR`, `CRITICAL`, `ALERT` |
| `NM_LOG_MAX_FILE_BYTES` | `10485760` | Rotate an active channel file at 10 MiB; accepted range 1 KiB–1 GiB |
| `NM_LOG_RETENTION_DAYS` | `30` | Maximum age for archived files |
| `NM_LOG_MAX_ARCHIVE_BYTES` | `52428800` | Total archive size limit (50 MiB) |
| `NM_SLOW_REQUEST_MS` | `1000` | HTTP requests at or above this duration produce a performance warning |
| `NM_SLOW_QUERY_MS` | `250` | SQLite operations at or above this duration produce a performance warning |

Active files are rotated when their size limit is reached or when the date changes. Rotations go to `logs/archive/<channel>-YYYY-MM-DD-<time>-<unique>.log`. Retention and total archive size are enforced during rotation, deleting the oldest archived files first. The number of active channels is finite, and each active file has an individual size threshold.

`DEBUG` may generate substantially more records and should be enabled only during diagnosis. Restore `INFO` after troubleshooting. Avoid manually editing active files while the application is running.

## Reading logs

PowerShell examples:

```powershell
Get-Content .\logs\error.log -Tail 50
Get-Content .\logs\api.log -Tail 100 | ForEach-Object { $_ | ConvertFrom-Json }
Get-Content .\logs\app.log | ForEach-Object { $_ | ConvertFrom-Json } |
    Where-Object { $_.request_id -eq '<request-id>' }
Get-ChildItem .\logs\archive -Filter '*.log' |
    Sort-Object LastWriteTime -Descending
```

For a failing HTTP request, use the response's `X-Request-Id` to find all related records. For a CLI cycle, search `cron.log` by `action` and timestamp, then inspect corresponding `database.log`, `performance.log`, or `email.log` entries.

## Operational checks

1. Confirm `logs/` is writable by the Apache/PHP and monitor CLI service accounts.
2. Trigger `/api/health` and confirm a JSON request record appears in `logs/api.log` and `logs/app.log`.
3. Execute `php monitor\run.php once` and inspect `logs/cron.log`.
4. For filesystem/permission failures, inspect PHP's configured `error_log` because writing the application log may itself be impossible.
5. Estimate storage from active file sizes and `logs/archive/`; adjust limits for local disk capacity and required incident-retention policy.
