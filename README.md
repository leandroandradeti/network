# Network Monitor — Infrastructure & Availability Dashboard

Local web dashboard for inventory and ICMP availability of explicitly registered devices.

**Stack:** PHP 8.2+, PDO/SQLite, HTML5, CSS3, JavaScript, and Apache; MySQL/MariaDB is optional.
**Documentation review:** 2026-12-26.
**Documentation:** this README summarizes the product and links to technical guides in [`docs/`](docs/).

> **Warning:** the initial configuration is for demonstration and allows unauthenticated access for local use only. The monitor uses loopback by default; configure authentication, allowed networks, and CSRF protection before exposing it to a network. This application is not a substitute for validated production monitoring.

## Part A — Project overview

### A.1 Header and technologies

The main backend uses PHP without a framework or Composer, PDO, and SQLite. The interface is a JavaScript/CSS SPA with no build step. The network monitor runs as a CLI process separate from HTTP.

### A.2 Executive summary

Network Monitor tracks devices that are already registered and enabled, records status and latency, and presents statistics and history on a dashboard. The demo database is independent and contains no real infrastructure data.

### A.3 System preview

![Network Monitor dashboard preview with demo data](docs/images/dashboard-preview.png)

The preview shows the local demo dataset with eight enabled devices. Dashboard values are read from SQLite, not hard-coded interface counters.

### A.4 Key features

- Dashboard with dark/light themes, categories, search, status, details, and history.
- CLI monitoring with bounded concurrency, timeouts, batches, and locks.
- Status cache in `device_state` and transition history.
- Separate camera inventory and read-only XLSM synchronization.
- CSV import/export; optional MySQL/MariaDB catalog.
- Optional SMTP reports, disabled by default.
- JSON Lines logs with redaction, rotation, and request IDs.

## Part B — Functional documentation

### 1. Project identification

- **Nome:** Network Monitor — Infrastructure & Availability Dashboard.
- **Type:** local web application for network inventory and availability.
- **Observed state:** PHP implementation with demo scripts and a custom test suite.
- **Repository:** this project's `network/` directory.

### 2. Overview

The application combines a web interface/API with an independent CLI monitor. The dashboard queries SQLite; the CLI runs `ping` only for registered, enabled devices within the allowed networks.

### 3. Problem addressed

It centralizes availability status, latency, and events for registered devices, avoiding automatic network scans and reducing repeated queries against full history.

### 4. Scope and audience

It is intended for local development, demonstration, and technical evaluation. It can help operators and developers inspect a monitored inventory. No formal user profiles or managed production deployment were identified.

### 5. Modules and features

| Module | Documented status |
|---|---|
| Dashboard and same-origin API | Implemented |
| Inventory, categories, search, and hidden devices | Implemented |
| CLI monitor and status/history | Implemented |
| Incidents and SQLite notification queue | Persistence implemented; incident panel is incomplete because its requested API route does not exist |
| Camera inventory and XLSM synchronization | Implemented; source is configured by the operator |
| CSV and MySQL/MariaDB catalog | Parser/API implemented; external catalog is optional |
| SMTP reports | Implemented; disabled by default |
| Demo database | Initialization, migration, seed, verification, and cleanup scripts |

### 6. Request and operation types

Health, dashboard, statistics, categories, devices, cameras, and history queries; CSV import/export; camera synchronization; manual ping; IP updates; enable/disable toggles; scheduler control; SMTP report configuration, testing, and manual sending.

### 7. Operational workflows

1. Initialize and migrate SQLite.
2. Load demo data or register/import devices.
3. Open the dashboard, which queries the API and SQLite.
4. Run `php monitor/run.php once` or keep `loop` running under supervision.
5. The monitor validates scope, collects results in batches, and records status/history.
6. Review results and logs; SMTP sends only when configured and enabled.

### 8. Business rules

- Only registered and enabled devices are included in batch monitoring.
- Manual ping also requires an enabled device and an allowed network.
- Automatic subnet scanning is not implemented.
- Current status is stored in `device_state`; identical responses do not create duplicate historical events.
- Camera synchronization deduplicates by IP and does not automatically delete cameras absent from the source.
- The demo database uses loopback; ranges reserved for documentation appear only in test fixtures.

### 9. Approvals and responsibilities

No approval workflows were identified in the code. The operator configuring the local installation is responsible for selecting the database, allowed networks, camera file, and optional credentials.

### 10. Status and lifecycle

Statuses include `unknown`, `online`, `offline`, `suspect`, `recovering`, and `error`; transitions and stability are maintained by the repository. Incidents may be `active` or `resolved`. Values may evolve with `DeviceRepository` rules.

### 11. Roles and permissions

No RBAC or user roles were identified. HTTP Basic is optional via `NM_HTTP_USERNAME` and `NM_HTTP_PASSWORD`; when both are empty, the API does not require authentication. Do not expose this configuration to a network.

### 12. Notifications and communications

Daily reports and manual SMTP sending are implemented but disabled by default. Incidents may create rows in `notification_queue`; no worker was identified to consume the queue and send notifications.

### 13. Queries and reports

The dashboard aggregates availability, categories, and latency; users can view per-device details and history. CSV export and email reports are available. No SLA guarantee or external analytics tool is documented.

### 14. Current project status

The demo database was initialized and verified; the dashboard and one CLI cycle were exercised locally. SMTP, the MySQL catalog, and XLSM synchronization require configuration and are not part of basic validation.

## Part C — Technical documentation

### 15. Arquitetura geral

```mermaid
flowchart LR
    Browser[Browser] --> Web[Apache / public/index.php]
    Web --> API[app/Api.php]
    API --> Repo[DeviceRepository / CameraSyncService]
    Repo --> DB[(SQLite via PDO)]
    CLI[monitor/run.php] --> Monitor[Monitor]
    Monitor --> Probe[NetworkProbe]
    Probe --> Ping[Processo ping do SO]
    Monitor --> Repo
    Repo --> DB
    API --> Assets[public/assets]
```

The HTTP process does not run monitoring cycles. The CLI and API share configuration and the database; locks prevent simultaneous cycles and concurrent checks for the same IP. See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md).

### 16. Technology stack

| Layer | Observed technology |
|---|---|
| Server | PHP 8.2+; Apache recommended for XAMPP |
| Data access | PDO SQLite |
| Primary database | SQLite |
| Interface | HTML, CSS, and JavaScript with no build step |
| ICMP probe | Operating-system `ping`/`ping.exe` executable |
| XLSM reader | PHP Phar and DOM |
| Import catalog | Optional MySQL/MariaDB via `pdo_mysql` |
| Email | SMTP via PHP sockets; TLS requires OpenSSL |
| Tests | Custom runner `php tests/run.php` |

### 17. Directory and file structure

```text
app/                 PHP API and services
config/              Environment configuration
database/            Migrations, optional schema, and demo scripts
docs/                Technical documentation and documentation inventory
logs/                Local log destination (ignored by Git)
monitor/             CLI commands
public/              Front controller and web assets
py/                  Legacy Python code, no corporate data
storage/             Local configuration and cache
tests/               PHP suite with temporary SQLite
tools/               XLSM reader
```

### 18. Frontend

`public/assets/index.html` and `theme.css` provide the interface; the front controller serves assets and API from the same origin. Features include dark/light themes, search, filters, lists, a modal, history, and batch operations. The preview is [`docs/images/dashboard-preview.png`](docs/images/dashboard-preview.png).

### 19. Backend

`app/Api.php` routes requests; `DeviceRepository` queries and updates the domain; `Database` applies SQLite migrations; `Monitor` coordinates CLI cycles; `NetworkProbe` manages ping processes; `CameraSyncService` handles cameras; `EmailService` handles SMTP; and `Logger` records events.

### 20. Routes and endpoints

| Method | Route | Purpose |
|---|---|---|
| GET | `/api/health` | Health and device count |
| GET | `/api/dashboard`, `/api/stats`, `/api/categories` | Dados agregados |
| GET | `/api/devices`, `/api/devices/disabled`, `/api/category/{category}` | Inventory and filters |
| GET | `/api/device/{ip}`, `/api/device/{ip}/history?hours=24` | Detalhes e eventos |
| GET | `/api/devices/export.csv` | Export inventory |
| POST | `/api/devices/import-csv` | Import; requires a configured MySQL catalog |
| POST | `/api/devices/batch-toggle` | Enable/disable devices in batches |
| POST | `/api/device/{ip}/toggle-enabled` | Toggle a device |
| POST | `/api/device/{ip}/ping` | Manual ping |
| PUT | `/api/device/{ip}/ip` | Update an IP |
| GET | `/api/cameras` | Camera inventory and sync audit |
| POST | `/api/cameras/sync` | Synchronize the configured workbook |
| GET | `/api/scheduler/status` | Scheduler status |
| POST | `/api/scheduler/start`, `/api/scheduler/stop` | Start/pause the loop |
| GET/POST/PUT | `/api/email/config` | Read/save configuration without returning the password |
| POST | `/api/email/config/reset`, `/api/email/test`, `/api/email/send-report` | Reset, test, and send an SMTP report |

Endpoints and validation are implemented in `app/Api.php`; see [`docs/API.md`](docs/API.md) for details.

**Known inconsistency:** the interface calls `GET /api/incidents?status=...`, but this route was not found in `app/Api.php`; the incident list cannot load through the current API.

### 21. Database

SQLite is the authoritative database for monitoring and history. The versioned schema is at version 3: `devices`, `status_history`, `device_state`, `cameras`, `camera_sync_history`, `ping_history`, `incidents`, `notification_queue`, and `monitor_settings`. The optional MySQL catalog is only used for imports and does not replace SQLite history. See [`docs/DATABASE.md`](docs/DATABASE.md).

### 22. Security

The application uses parameterized PDO, IP/network validation, ping execution without a shell, upload restrictions, XLSM reading without Excel/macros, secret redaction, and Apache access rules. The demo configuration does not enable authentication. The code does not implement complete CSRF protection for every operation; see [`docs/SECURITY.md`](docs/SECURITY.md) before exposing the application.

### 23. Authentication and authorization

HTTP Basic is optional and global; there are no roles, persistent accounts, or role-based authorization. Some operations check the `Origin` header, but there is no universal CSRF token. `GET` access is open when credentials are not configured.

### 24. Environment variables

The [`.env.example`](.env.example) file lists the accepted `NM_*` variables. The bootstrap reads `.env` without an external dependency and preserves variables already set in the process. Main groups include database, networks/ping, HTTP Basic, camera workbook, SMTP/email, and logs. Never commit real secrets.

### 25. Dependencies and tools

PHP 8.2+ with `pdo_sqlite`, `sqlite3`, `mbstring`, and `openssl`; Phar and DOM are required for XLSM synchronization. `pdo_mysql` is only required when using the MySQL catalog. The main workflow has no Composer, npm, or project-installed dependencies. `tools/read_xlsm.py` is not called by the PHP workflow.

### 26. Integrations

- Operating system: `ping` process with constrained arguments.
- SMTP: optional, empty/disabled by default.
- MySQL/MariaDB: optional CSV import catalog.
- Local XLSM: PHP OOXML reading (Phar/DOM) only when a workbook is configured; macros are not executed.
- AI, webhooks, and other external integrations: not identified.

### 27. Logging and monitoring

The logger writes JSON lines to `logs/`, with channels, request IDs, redaction, and rotation; slow operations have configurable limits. Logs are local data and remain outside Git. See [`docs/LOGGING.md`](docs/LOGGING.md).

### 28. Testing and quality

`php tests/run.php` uses temporary SQLite and tests migrations, transitions/cache, loopback probing/locks, CSV, API, cameras, masked SMTP, and logs. No CI pipeline, installed PHPUnit, or automated browser test was identified in the snapshot. See [`docs/TESTING.md`](docs/TESTING.md).

### 29. Engineering and technical decisions

- `device_state` keeps current-status reads efficient.
- Status history records events/transitions rather than every identical ping.
- Locks use `flock`; ping does not run through a shell.
- Migrations are additive and versioned via `PRAGMA user_version`.
- The demo configuration does not point to a legacy database.
- Monitor execution and retention run in the CLI, outside the HTTP API.

## Part D — Installation, operation, and maintenance

### 30. Prerequisites

Windows with XAMPP/PHP 8.2+, Apache, and the extensions listed in section 25. The PHP CLI executable must be available. `pdo_mysql` is only needed for the optional MySQL catalog; Python is not required by the documented PHP workflows.

### 31. Installation

Place the clone in `C:\xampp\htdocs\network-monitor` or configure Apache's DocumentRoot to point to `public/`. Enable `mod_rewrite` and `AllowOverride` as described in the [`local setup guide`](docs/LOCAL_SETUP.md).

### 32. Initial configuration

```powershell
Copy-Item .env.example .env
php database\demo\init.php
php database\migrate.php
php database\demo\seed.php
php database\demo\verify.php
```

Confirm that both Apache's PHP and the CLI have the required extensions enabled. The demo database is ignored by Git.

### 33. First access

Start Apache and open `http://localhost/network-monitor/`. The demo database contains categories and initial statuses. The continuous monitor does not need to be running to open the dashboard.

### 34. Running and usage

The dashboard queries live SQLite data. To update ICMP status, run a CLI cycle; for recurring execution, use `loop` under supervision. Optional imports or integrations require local configuration.

### 35. Operational commands

```powershell
php database\demo\init.php
php database\migrate.php
php database\demo\seed.php
php database\demo\verify.php
php monitor\run.php once
php monitor\run.php loop
php monitor\sync-cameras.php
php tests\run.php
```

`php database\demo\clean.php --force` removes only the demo database and its sidecars. Do not run it if you need to preserve local data.

### 36. User guide

Use the side navigation for the dashboard, categories, all/hidden devices, and cameras; search by name or IP; open details to view history; use CSV import/export; and enable/disable devices before monitoring them. Incident navigation is present, but its view cannot load data until the `/api/incidents` route exists.

### 37. Infrastructure and deployment

The documented target is local/XAMPP. Prefer `public/` as the DocumentRoot and keep `app/`, `config/`, `database/`, `storage/`, `logs/`, `tests/`, `docs/`, and `py/` outside direct web access. Production deployment, TLS, and service operations have not been validated.

### 38. Maintenance and support

Back up SQLite before migrations or retention changes; monitor logs and permissions; use compatible CLI/Apache PHP versions; keep SMTP and MySQL disabled if they are not needed. Local logs and databases must not be published.

### 39. Troubleshooting

| Symptom | Check |
|---|---|
| SQLite error | Check `pdo_sqlite`, `NM_DATABASE_PATH`, file existence, and write ACLs |
| Dashboard has no data | Run init, migrate, and seed for the demo database |
| Ping does not respond | Check registration/enabled status, allowed CIDR, `ping.exe`, and timeout |
| CSV unavailable | Configure the MySQL catalog and `pdo_mysql`; the main monitor remains available |
| XLSM sync fails | Configure a readable local file and PHP Phar/DOM extensions; verify headers |
| Email is not sent | Explicitly enable SMTP and verify OpenSSL/server/port |
| Apache blocks the route | Check `mod_rewrite`, `AllowOverride`, and DocumentRoot |

See [`docs/OPERATIONS.md`](docs/OPERATIONS.md) and [`docs/LOGGING.md`](docs/LOGGING.md).

### 40. FAQ

**Do I need MySQL?** No; only for the CSV import catalog.

**Must the monitor be running to open the dashboard?** No.

**Does the demo ping external networks?** No; the default scope is loopback.

**Does XLSM processing run macros?** No; it reads OOXML only.

**Is authentication required?** No; HTTP Basic is optional, so configure it before exposure.

**Can I use this in production?** Not without reviewing security, networking, backups, authentication, and deployment.

## Part E — Governance and references

### 41. Open items and future improvements

- Complete uniform CSRF protection and strengthen authorization before remote deployment.
- Implement or remove the UI call to `GET /api/incidents`; the route is absent from the current backend.
- Validate a consumer for `notification_queue`; no worker was identified.
- Test SMTP, MySQL, and XLSM integrations in configured environments.
- Define a license, contribution policy, and vulnerability reporting channel.

### 42. Roadmap and evolution

No approved roadmap or schedule was found in the repository. Items in section 41 are observed technical open items, not delivery commitments.

### 43. Versioning

The local primary branch is `main`. SemVer policy, release tags, and version compatibility are not documented. SQLite migrations use `PRAGMA user_version` (currently up to 3).

### 44. Changelog

There is no CHANGELOG file in the snapshot. Use the new repository's Git history to track changes; verify tags/releases before distributing binaries.

### 45. Contributing

No `CONTRIBUTING.md` or formal pull request workflow was identified. Changes should preserve fictitious demo data, update related documentation, and run `php tests\run.php`.

### 46. License

No `LICENSE` file was found. Usage and redistribution rights still need to be defined by the maintainer.

### 47. Owners and contacts

The technical owner and contact channel are not documented in this repository. Use the hosted repository's contact mechanisms after maintainer approval.

### 48. Additional documentation and references

- [Architecture](docs/ARCHITECTURE.md)
- [API](docs/API.md)
- [Database](docs/DATABASE.md)
- [Local setup](docs/LOCAL_SETUP.md)
- [Security](docs/SECURITY.md)
- [Performance](docs/PERFORMANCE.md)
- [Logging](docs/LOGGING.md)
- [Operations](docs/OPERATIONS.md)
- [Testing](docs/TESTING.md)
- [User interface](docs/UX_UI.md)
- [Documentation inventory](docs/inventory/INVENTARIO-DOCUMENTACAO.md)
- [Documentation status](docs/inventory/STATUS-DOCUMENTACAO.md)
