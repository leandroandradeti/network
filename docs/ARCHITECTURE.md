# Network Monitor PHP Architecture

## Migration context

The legacy version is preserved as historical reference code in `py/` and implemented a Flask application with SQLite, APScheduler, `ping3`, ten concurrent workers, and a JavaScript SPA. Its scheduler scanned all devices every 30 seconds and wrote one `status_history` row for each ping, even when the status did not change.

The expected legacy schema contains the `devices` and `status_history` tables. The public application does not include a copy of that database: the default path points to a local demo database initialized by scripts.

## Architecture decisions

```text
Browser
  └── public/assets/index.html (existing SPA, same-origin)
        └── public/index.php (router and JSON API)
              ├── app/Api.php
              ├── app/DeviceRepository.php / app/CameraSyncService.php ── PDO SQLite ── database/demo/network-monitor.sqlite
              └── app/Monitor.php (CLI only, never in HTTP)
                    ├── app/NetworkProbe.php ── bounded ping processes
                    ├── app/SchedulerControl.php ── enabled/paused state
                    └── app/DeviceRepository.php
  └── database/demo/network-monitor.sqlite (public demo database)
```

- PHP 8.2+ without Composer. Optional `.xlsm` reading uses the PHP Phar and DOM extensions; it does not start Excel or execute macros. `tools/read_xlsm.py` is a separate utility and is not called by the PHP workflow.
- `public/` is the document root. The static dashboard is in `public/assets/`; it is not loaded from `py/`.
- The default is `database/demo/network-monitor.sqlite`. `NM_DATABASE_PATH` can point to another explicitly selected local database.
- The additive migration creates one `device_state` row per device and initializes the cache from the historical row with the greatest `id`. Subsequent HTTP calls use a small `LEFT JOIN` rather than looking up the latest history row for each device.
- Legacy `status_history` remains available. New rows are written only for the first observation and status transitions; each ping updates the status cache and `last_check`.
- The UI requests `/api/dashboard` once per refresh. Categories, statistics, and the device list are derived through grouped/limited queries; there is no per-device query.
- The web process does not run scans. The CLI monitor can run one cycle (`once`) or remain in a supervised `loop`.

## Monitoring cycle

```text
Read enabled=1 once
  → validate the IP and allowed network
  → acquire the global cycle lock and an exclusive lock per IP
  → create ping processes in groups no larger than max_concurrent
  → retry one unanswered probe before classifying the device as offline
  → wait for and classify each process with a timeout
  → save status and transitions only in a SQLite transaction
  → apply daily retention and check the daily report
  → release locks; wait for the next scheduled time (08:00–16:30, every 30 min)
```

Locks use `flock`; a second execution does not overlap cycles, and a manual ping does not duplicate a ping for the same IP. A ping process does not run through a shell, and its IP must belong to an enabled device in an allowed network.

## Database and compatibility

| Table | Responsibility |
|---|---|
| `devices` | Existing device registration, category, location, and `enabled` flag |
| `status_history` | Legacy history plus change events produced by the PHP version |
| `device_state` | Persistent cache for current status, response, and last check |
| `cameras` | Camera metadata, unique by IP and linked to the monitored inventory |
| `camera_sync_history` | Sync audit, including errors and items removed from the source |

The new table is created by `php database/migrate.php` or during API/monitor startup. Migration does not rename or delete columns or rows. Before pointing `NM_DATABASE_PATH` to an existing local database, create a consistent SQLite backup and ensure no other process is writing to it.

SQLite migration version 2 creates the `cameras` and `camera_sync_history` tables without changing existing history. `.xlsm` import reads OOXML in read-only mode and does not execute macros. Existing records are matched by IP; new devices are inserted into `devices` with the camera category and use the same `Monitor`/`NetworkProbe`. Items absent from the spreadsheet are marked as missing from the source, never deleted. Conflicting or unrecognized headers cancel the import to avoid incorrect mappings. Configure Windows Task Scheduler to call `php monitor/sync-cameras.php` periodically; SHA-256 avoids reprocessing unchanged content.

## Security boundaries

- Parameterized SQL via PDO; no input is interpolated into shell commands.
- Same-origin API, with no broad CORS policy.
- Manual ping accepts only a valid, registered, enabled IP within `NM_ALLOWED_NETWORKS`.
- SMTP configuration never returns the password; its file is stored in `storage/config` and receives restricted permissions when the operating system supports chmod.
- Optional HTTP Basic via `NM_HTTP_USERNAME` and `NM_HTTP_PASSWORD`. For production, also use HTTPS/reverse proxy, ACL/firewall, and a service account with minimum permissions.
- The application does not import credentials from the legacy backend; configure new credentials through environment variables or the dashboard. Any credentials retained in the legacy system should be replaced.

## Deliberate limitations

- OFFLINE means an ICMP ping failure; devices that block ICMP may be active but classified as offline.
- A single lost packet does not mark a device offline: the monitor retries once while preserving the same maximum process count.
- PHP's built-in server is suitable for validation and small controlled environments; production should use Apache/Nginx with PHP-FPM or FastCGI.
- On Windows, `ping.exe` timeout granularity is in milliseconds; on Unix, `ping -W` is generally granular to seconds.
- Legacy history contains samples from every cycle. New samples are recorded as events, so historical density differs before and after migration.
