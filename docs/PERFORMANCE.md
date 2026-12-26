# Performance parameters

All limits can be set through environment variables; the values below are defaults in `config/config.php`.

| Variable | Default | Limit/effect |
|---|---:|---|
| `NM_PING_INTERVAL` | 1800 s | Interval between scheduled pings in `loop` mode; minimum 5 s |
| `NM_TIMEZONE` | `America/Sao_Paulo` | Time zone used by the daily monitoring window |
| `NM_PING_TIMEOUT` | 4 s | Per-target timeout; Windows uses milliseconds and Unix rounds to seconds |
| `NM_MAX_CONCURRENT_PINGS` | 12 | Maximum live `ping` processes; range 1–64 |
| `NM_PING_BATCH_SIZE` | 12 | Maximum work batch before the next batch; range 1–500 |
| `NM_DASHBOARD_REFRESH_MS` | 30000 ms | Controlled same-origin polling, minimum 5 s and maximum 5 min |
| `NM_HISTORY_RETENTION_DAYS` | 365 days | Daily cleanup of older `status_history` records |
| `NM_SLOW_QUERY_MS` | 250 ms | Logs slow SQLite operations to `logs/performance.log` |
| `NM_SLOW_REQUEST_MS` | 1000 ms | Logs slow HTTP requests to `logs/performance.log` |
| `NM_ALLOWED_NETWORKS` | `127.0.0.0/8` | Comma-separated CIDRs; other addresses are not pinged |
| `NM_PING_BINARY` | `ping.exe`/`ping` | Optional path to the ICMP executable |
| `NM_DATABASE_PATH` | `database/demo/network-monitor.sqlite` | Explicit path to a local SQLite database |

## Load controls

- The number of ping processes never exceeds `min(NM_MAX_CONCURRENT_PINGS, NM_PING_BATCH_SIZE)`; by default, no more than 12 devices are pinged concurrently, and each group completes before the next batch.
- Each cycle is protected by a global lock, and each address has its own lock shared between cycle and manual ping.
- The interface does not use WebSockets; one `/api/dashboard` call replaces the three parallel calls in the legacy implementation and does not start another refresh while the previous query is active.
- The `device_state` cache eliminates repeated history-table subqueries in listing and statistics routes.
- SQLite uses `busy_timeout`, prepared statements, and WAL journaling. Batch results are written transactionally.
- New history grows with status changes, not ping count. Retention is applied once per day.
- The CLI process waits for fixed daily-window times (08:00–16:30); the HTTP API does not load a scheduler, ping threads, or persistent workers.

## Cycle-time estimate

For `N` devices, `C` concurrent probes, and timeout `T`, the approximate worst-case duration for one round is `ceil(N / C) × T`, plus process startup/shutdown and database writes. Measure on an authorized network before adjusting concurrency and timeout; do not increase concurrency solely to compensate for targets that drop ICMP.

By default, cycles start every 30 minutes from 08:00 to 16:30 in the time zone configured by `NM_TIMEZONE`. Times are aligned to the clock, and no cycles run outside this window. If a cycle exceeds the next scheduled time, the lock prevents overlap and the scheduler waits for the next future time.

## Tuning procedure

1. Start with concurrency 5–10 and timeout 2–4 s.
2. Inspect `logs/cron.log`, `logs/api.log`, and `logs/performance.log`, including `execution_time_ms` for each cycle/request/operation.
3. If duration exceeds the interval, first verify reachability and the required timeout; only then adjust `NM_MAX_CONCURRENT_PINGS`.
4. Monitor CPU, memory, `ping` processes, and SQLite disk usage on the server for at least several cycles.
5. Keep a backup before changing retention; lower values remove older events during each daily cleanup.
