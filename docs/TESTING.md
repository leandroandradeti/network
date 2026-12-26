# Testing Strategy

## Quality objectives

The existing test runner protects key PHP behavior without using a populated or production database and without scanning real networks.

## Test command and isolation

```powershell
php tests\run.php
```

The runner creates temporary SQLite databases and temporary logs/configuration, then removes its temporary directory. ICMP process/lock tests use loopback only. No PHPUnit or CI test workflow is configured in the repository.

## Coverage observed in `tests/run.php`

- SQLite schema migration from base and version-one fixtures.
- State cache, status transitions, incident opening/resolution and notification queue records.
- CSV parsing, IPv4/IPv6 normalization, invalid rows and duplicate IPs.
- IP/CIDR checks, loopback ping, concurrent duplicate probe lock and response-time parsing.
- CFTV status derived from monitored-device state.
- SMTP password masking and structured log redaction/rotation.
- API authentication response, dashboard/camera payload, CSV export and scheduler times.

The suite does not establish end-to-end Apache behavior, a real SMTP delivery, a real MySQL catalog, XLSM file parsing against an actual workbook, full CSRF protection, or production network behavior.

## Test data and safety

Fixtures use loopback or RFC 5737 documentation addresses. Never add real hostnames, credentials, inventory exports, or private IP ranges to fixtures. Do not point automated tests at a non-demo database.

## Quality gates

Run the test command after PHP changes. For documentation-only changes, verify section coverage and relative links; no formatter, static analyzer, or browser test command is configured.
