# API Reference

## Overview

The PHP front controller serves the dashboard and JSON API from the same origin. Routes are implemented in `app/Api.php`; the application does not publish an API versioning, pagination, or rate-limit policy.

## Authentication and request behavior

- HTTP Basic is optional and controlled by `NM_HTTP_USERNAME` and `NM_HTTP_PASSWORD`.
- If both values are empty, the application does not require authentication. This is the demo default and is suitable only for local use.
- JSON write routes expect JSON objects; CSV import uses multipart upload field `devices_csv`.
- An external `Origin` is rejected on generic write methods. Some routes explicitly require a same-origin `Origin`; no universal CSRF token is implemented.
- Responses are JSON UTF-8 except CSV export. `X-Request-Id` is returned for requests.

## Routes

| Method | Path | Request / query | Behavior |
|---|---|---|---|
| GET | `/api/health` | — | Health status, device count, scheduler status |
| GET | `/api/dashboard` | — | Combined stats, CFTV stats, categories, devices and refresh interval |
| GET | `/api/stats` | — | Device statistics |
| GET | `/api/categories` | — | Category totals |
| GET | `/api/devices` | `search` or `q`, `status` | Filtered enabled-device list |
| GET | `/api/devices/disabled` | — | Disabled-device list |
| GET | `/api/category/{category}` | URL-encoded category | Devices and totals for category |
| GET | `/api/device/{ip}` | URL-encoded IP | Device details |
| GET | `/api/device/{ip}/history` | `hours` (1–8760; default 24) | Recent device history |
| POST | `/api/device/{ip}/ping` | — | Probe one enabled device within allowed CIDRs |
| POST | `/api/device/{ip}/toggle-enabled` | — | Toggle device monitoring |
| PUT | `/api/device/{ip}/ip` | JSON `device_ip` | Update a device IP |
| POST | `/api/devices/batch-toggle` | JSON `device_ips`, `enabled` | Toggle up to 500 devices |
| GET | `/api/devices/export.csv` | — | Export device inventory as UTF-8 CSV |
| POST | `/api/devices/import-csv` | Upload `devices_csv` | Import CSV through optional MySQL catalog |
| GET | `/api/cameras` | `name`, `ip`, `sector`, `location`, `manufacturer`, `status` | Camera inventory, filters and sync history |
| POST | `/api/cameras/sync` | — | Read configured XLSM source; requires same-origin Origin |
| GET | `/api/scheduler/status` | — | Scheduler and next-run information |
| POST | `/api/scheduler/start` | — | Enable CLI loop scheduling |
| POST | `/api/scheduler/stop` | — | Pause after the active cycle |
| GET | `/api/email/config` | — | Email configuration without returning the password |
| POST/PUT | `/api/email/config` | JSON configuration | Save local SMTP/report settings |
| POST | `/api/email/config/reset` | — | Remove saved local email settings |
| POST | `/api/email/test` | — | Test SMTP connection |
| POST | `/api/email/send-report` | — | Send report only when email is enabled |

## Known UI/API mismatch

The current dashboard JavaScript requests `GET /api/incidents?status=...`, but `app/Api.php` has no matching incidents route. Incident persistence exists in SQLite, but the incident list does not load through the current API.

## Validation and errors

Inputs are checked in route handlers and service classes. Typical responses include `400` for invalid input, `401` when configured Basic credentials are absent/incorrect, `403` for rejected origin, `404` for unknown routes/devices, `409` when a disabled operation is requested, and `503` when an optional integration is unavailable. Unhandled failures return a generic `500`; details go to local logs.

The CSV importer enforces file/row limits and reports duplicates and invalid entries. When the optional MySQL catalog is not configured, import returns an unavailable response; SQLite monitoring remains usable.

## Compatibility and security

No formal API version/deprecation contract is documented. Do not expose real credentials or infrastructure values in examples. Review [`SECURITY.md`](SECURITY.md) before enabling access outside localhost.
