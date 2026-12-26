# Database Design

## Engine and responsibilities

SQLite accessed through PDO is authoritative for devices, monitoring state, history, camera inventory, incidents, and synchronization records. The application does not migrate monitoring history to MySQL.

The repository ships no populated database. `database/demo/` creates an independent local example using loopback addresses. `NM_DATABASE_PATH` explicitly selects another SQLite file.

## Tables

| Table | Responsibility | Key relationships |
|---|---|---|
| `devices` | Device inventory, category and enabled flag | `device_ip` is referenced by state/history tables |
| `status_history` | Status-transition history, including legacy schema data | Device IP |
| `device_state` | Current status, stability counters, response and last check | One row per device IP |
| `ping_history` | Ping samples and packet loss | Device IP |
| `cameras` | Camera-specific metadata and source presence | Unique device IP; linked to `devices` |
| `camera_sync_history` | XLSM synchronization audit and counts | Independent audit records |
| `incidents` | Active/resolved device incidents | Device IP |
| `notification_queue` | Notification work records created for incident events | Incident and device |
| `monitor_settings` | Persistent key/value monitor settings | Key |

The pre-migration `devices` and `status_history` schema is expected when upgrading an existing SQLite file. The demo initializer creates the minimal compatible base schema before migrations.

## Migrations

`NetworkMonitor\Database::migrate()` uses `PRAGMA user_version` and `BEGIN IMMEDIATE` transactions:

1. Version 1 adds the `enabled` column if needed, creates `device_state`, an inventory index and initializes state from latest history.
2. Version 2 creates camera catalog and synchronization audit tables/indexes.
3. Version 3 extends state, creates `ping_history`, `incidents`, `notification_queue`, and `monitor_settings`.

Migrations are additive; they do not automatically delete history. Back up a local database before applying migrations.

## Indexing and consistency

Indexes cover enabled device listing, camera filters, camera sync history, ping history, incident lookup, and notification queue processing. Foreign keys are enabled on the PDO connection. Monitor result writes use transactions and a 5-second SQLite busy timeout; WAL mode is enabled during migration.

## Optional MySQL catalog

`database/network_monitor.sql` creates a separate MySQL/MariaDB `devices` table for CSV import. It is optional, requires `pdo_mysql`, and is not the monitoring database. Local credentials belong in the ignored `storage/config/import-database.php`, created from its example file.

## Demo lifecycle

```powershell
php database\demo\init.php
php database\migrate.php
php database\demo\seed.php
php database\demo\verify.php
```

`clean.php --force` is an explicit destructive action affecting only the demo SQLite file and its WAL/SHM sidecars. Runtime database files are ignored by Git.

## Retention and backup

The CLI monitor invokes configured history retention during scheduled cycles. Confirm the exact retention window before using a non-demo database. Backup and restore automation, RPO, and RTO are not defined in the repository.
