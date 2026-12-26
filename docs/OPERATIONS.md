# Operations Runbook

## Service boundary

The dashboard/API is an HTTP application. ICMP monitoring is a separate CLI process. A permanent monitor process is not required to view the dashboard.

## Local startup

1. Confirm PHP extensions and `.env`.
2. Initialize/migrate/seed the demo database if needed.
3. Start Apache and browse to `http://localhost/network-monitor/`.
4. Run a single monitor cycle:

```powershell
php monitor\run.php once
```

For a supervised loop:

```powershell
php monitor\run.php loop
```

Stop a foreground loop with `Ctrl+C`. Do not start multiple loop instances; global and scheduler locks prevent overlap.

## Health and checks

- `GET /api/health` reports API/database health and device count.
- `GET /api/dashboard` returns current SQLite-backed dashboard data.
- `php database\demo\verify.php` checks demo integrity and address scope.
- `php tests\run.php` verifies the custom automated test suite.
- Inspect `logs/api.log`, `logs/cron.log`, `logs/database.log`, `logs/security.log`, and `logs/error.log` as relevant.

## Common issues

| Symptom | Diagnostics | Safe action |
|---|---|---|
| Database file missing | Check `NM_DATABASE_PATH` and file existence | Initialize demo or correct the explicit path |
| No device appears | Check enabled flag and selected filters | Review SQLite inventory |
| Ping result is error/timeout | Check executable, timeout, network CIDR and local permissions | Probe only a registered demo/local target |
| A cycle is skipped | Another process may own a lock | Confirm one monitor process; do not delete live locks |
| Camera sync unavailable | Workbook unset/unreadable or invalid XLSM | Configure a local read-only workbook and required PHP extensions |
| CSV import unavailable | Optional catalog config/`pdo_mysql` missing | Configure MySQL only if the feature is needed |
| SMTP fails | Empty/invalid local SMTP config or TLS issue | Keep disabled until credentials and OpenSSL are configured |

## Safety and recovery

Back up SQLite before migration or retention changes. Do not remove locks while a monitor is running. Do not put production inventory or secrets into the demo database/repository. Apache should use `public/` as DocumentRoot and keep internal directories inaccessible.

No production escalation, DR, backup schedule, RPO/RTO, or service objective is defined.
