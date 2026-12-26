# Network Monitor - Infrastructure & Availability Dashboard

A PHP 8.2+ availability dashboard for monitoring explicitly registered devices through ICMP. It uses SQLite as the primary database and keeps HTTP/API processing separate from the CLI monitor.

## Features

- Dark theme by default with an alternative light theme
- Device search, categories, status filters, hidden devices, and batch actions
- Availability and latency history with a persistent `device_state` cache
- Separate CLI monitor with concurrency, timeouts, batching, locks, retries, and retention
- Independent CFTV/camera inventory and read-only XLSM synchronization
- CSV import/export with IP validation and deduplication
- Optional MySQL/MariaDB catalog; SQLite remains authoritative for monitoring history
- Optional SMTP reporting, disabled by default
- JSON Lines logs, request IDs, redaction, rotation, and slow-operation alerts

## Stack

- PHP 8.2+
- SQLite through PDO
- Apache or PHP's built-in server
- HTML5, CSS3, and JavaScript
- Python 3 only for legacy XLSM support
- Optional PHPUnit-style `php tests/run.php` runner

## Quick Start on Windows (XAMPP)

1. Install XAMPP and enable `pdo_sqlite`, `sqlite3`, `mbstring`, and `openssl`.
2. Copy `.env.example` to `.env` and keep the demo database path.
3. Initialize the demo database:

```powershell
& C:\xampp\php\php.exe database\demo\init.php
& C:\xampp\php\php.exe database\migrate.php
& C:\xampp\php\php.exe database\demo\seed.php
& C:\xampp\php\php.exe database\demo\verify.php
```

4. Place the project under `C:\xampp\htdocs\network-monitor`, or configure an Apache alias.
5. Start Apache and open `http://localhost/network-monitor/`.
6. Run a monitor cycle:

```powershell
& C:\xampp\php\php.exe monitor\run.php once
```

The demo uses loopback addresses and does not ping documentation-only addresses. The original/legacy database is never selected automatically.

## Structure

```text
app/                 PHP application services and API
config/              Configuration and environment defaults
database/            Migration and demo database scripts
docs/                Architecture, performance, logging, security, setup
monitor/             Independent CLI monitor and CFTV sync
public/              Apache-facing front controller and assets
storage/             Local cache/configuration
logs/                Runtime logs (not public)
tests/               Temporary-SQLite test runner
tools/               Read-only XLSM reader
py/                  Historical Python implementation
```

## Configuration

Copy `.env.example` to `.env`. The application loads it without requiring Composer or a dotenv package.

Important variables:

- `NM_DATABASE_PATH`: SQLite file path
- `NM_ALLOWED_NETWORKS`: comma-separated CIDRs; default is loopback only
- `NM_PING_INTERVAL`, `NM_PING_TIMEOUT`, `NM_MAX_CONCURRENT_PINGS`
- `NM_HISTORY_RETENTION_DAYS`
- `NM_HTTP_USERNAME`, `NM_HTTP_PASSWORD`
- `NM_CAMERA_WORKBOOK` and optional header overrides
- `NM_SMTP_*` and `NM_EMAIL_*`

Email sending is disabled by default. SMTP passwords are never returned by the API.

## CLI Monitor

```powershell
& C:\xampp\php\php.exe monitor\run.php once
& C:\xampp\php\php.exe monitor\run.php loop
```

Stop the loop with `Ctrl+C`, or pause it through `POST /api/scheduler/stop`. HTTP access never starts or overlaps a monitor cycle.

## Demo Database

```powershell
& C:\xampp\php\php.exe database\demo\init.php
& C:\xampp\php\php.exe database\migrate.php
& C:\xampp\php\php.exe database\demo\seed.php
& C:\xampp\php\php.exe database\demo\verify.php
& C:\xampp\php\php.exe database\demo\clean.php --force
```

The clean script is explicit and only removes `database/demo/network-monitor.sqlite` plus its WAL/SHM sidecars.

## Tests

```powershell
& C:\xampp\php\php.exe tests\run.php
```

Tests use temporary SQLite databases and loopback-only probes. They do not scan real networks or use the legacy database.

## API

Main routes include:

- `GET /api/health`
- `GET /api/dashboard`
- `GET /api/stats`
- `GET /api/categories`
- `GET /api/devices`
- `GET /api/devices/export.csv`
- `POST /api/devices/import-csv`
- `GET /api/cameras`
- `POST /api/cameras/sync`
- `GET/POST/PUT /api/email/config`
- `POST /api/email/test`
- `POST /api/email/send-report`

The interface and API remain same-origin. Do not enable open CORS.

## Security

- SQL uses prepared statements
- IP addresses and networks are validated
- ICMP uses controlled process arguments, never a shell
- Internal directories are blocked from Apache
- SMTP secrets are redacted
- Optional HTTP Basic protects the application
- Write requests from an external Origin are rejected

See [docs/SECURITY.md](docs/SECURITY.md).

## Documentation

- [Architecture](docs/ARCHITECTURE.md)
- [Performance](docs/PERFORMANCE.md)
- [Logging](docs/LOGGING.md)
- [Local setup](docs/LOCAL_SETUP.md)
- [Security](docs/SECURITY.md)

## Limitations

- ICMP availability depends on destinations allowing ping.
- The demo database is for presentation; loopback targets are local, not a production network.
- MySQL/MariaDB is optional and is only a CSV import catalog.
- Legacy Python code is historical and is not used by the PHP application.

## Roadmap

- Signed artifacts and release packaging
- Optional Docker/XAMPP-independent setup
- Expanded incident and notification reporting
- Additional dashboard charts

## GitHub Publication

Before publishing:

1. Review `git status` and `git log --stat`.
2. Keep `.env`, SQLite files, logs, uploads, dumps, and inventory files out of the repository.
3. Preserve the original SQLite locally only; do not add it to the public repository.
4. If earlier commits contain corporate data, create a clean public history rather than publishing the existing history.
