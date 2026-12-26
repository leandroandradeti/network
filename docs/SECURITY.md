# Security

## Data Handling

The public project does not include the legacy SQLite database, inventory CSV files, private logs, screenshots, or SMTP credentials. The demo database contains only loopback and reserved documentation addresses.

## Database

SQLite access uses PDO prepared statements. Database migrations are additive and do not delete existing history. Production copies should be backed up before migration.

## Network Monitoring

Only devices already present and enabled in the database are monitored. IP addresses and allowed CIDRs are validated. Ping is started with a controlled argument array and `bypass_shell`, never from user-provided shell text.

## Web and API

The dashboard and API are intended to share one origin. Open CORS is disabled. POST/PUT/PATCH/DELETE requests with an external `Origin` header are rejected. HTTP Basic is optional and is activated with `NM_HTTP_USERNAME` and `NM_HTTP_PASSWORD`.

## Secrets

Environment variables and local `storage/config/` files hold credentials. SMTP passwords are masked and never returned by API responses. The public repository ignores `.env`, database files, logs, uploads, dumps, spreadsheets, cache, locks, and configuration files.

## Files and Uploads

CSV uploads are validated by size and type and parsed only in temporary upload storage. XLSM files are read in read-only OOXML mode; Excel is not started and macros are not executed. Apache rules and folder `.htaccess` files block direct access to internal directories.
