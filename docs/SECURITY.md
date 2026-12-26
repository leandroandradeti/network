# Security

## Data Handling

The public project does not include the legacy SQLite database, inventory CSV files, private logs, screenshots, or SMTP credentials. The demo database contains only loopback and reserved documentation addresses.

## Database

SQLite access uses PDO prepared statements. Database migrations are additive and do not delete existing history. Production copies should be backed up before migration.

## Network Monitoring

Only devices already present and enabled in the database are monitored. IP addresses and allowed CIDRs are validated. Ping is started with a controlled argument array and `bypass_shell`, never from user-provided shell text.

## Web and API

The dashboard and API are intended to share one origin. Open CORS is disabled. Requests with a mismatching `Origin` header are rejected for generic write methods; selected endpoints additionally require a same-origin header. Requests with no `Origin` header are not universally rejected, and there is no general CSRF-token mechanism. Keep the default deployment local; add a complete CSRF/authentication boundary before exposing it to untrusted networks. HTTP Basic is optional and is activated with `NM_HTTP_USERNAME` and `NM_HTTP_PASSWORD`.

When HTTP Basic credentials are unset (the demo default), the API is unauthenticated. Do not expose that configuration to a network.

## Secrets

Environment variables and local `storage/config/` files hold credentials. SMTP passwords are masked and never returned by API responses. The public repository ignores `.env`, database files, logs, uploads, dumps, spreadsheets, cache, locks, and configuration files.

## Files and Uploads

CSV uploads are validated by size and type and parsed only in temporary upload storage. XLSM files are read in read-only OOXML mode; Excel is not started and macros are not executed. Apache rules and folder `.htaccess` files block direct access to internal directories.
