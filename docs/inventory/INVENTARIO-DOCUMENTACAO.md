# Documentation Inventory

Review date: 2026-12-26. Recursive inventory of Markdown files in the project snapshot after migration to the `network` repository.

| File | Path | Category / purpose | Status | README sections | Action |
|---|---|---|---|---|---|
| README.md | `/README.md` | Project, overview, installation, and documentation index | Restructured into 48 sections; aligned with observed implementation | 1–48 | Keep as the central reference |
| ARCHITECTURE.md | `/docs/ARCHITECTURE.md` | Architecture, monitor, migrations, and limitations | Updated; legacy database metrics removed and demo path corrected | 15–17, 21–22, 29 | Keep |
| API.md | `/docs/API.md` | Routes, observed contracts, authentication, and errors | Created from `app/Api.php` | 20, 23, 26 | Keep with the code |
| DATABASE.md | `/docs/DATABASE.md` | Tables, migrations, integrity, and optional catalog | Created from `Database.php`, schema, and demo scripts | 21, 24, 29, 38 | Keep with migrations |
| LOCAL_SETUP.md | `/docs/LOCAL_SETUP.md` | XAMPP setup, PHP CLI/Apache, and optional integrations | Reviewed; XLSM documented according to PHP Phar/DOM implementation | 30–37 | Keep |
| LOGGING.md | `/docs/LOGGING.md` | JSON Lines events, channels, redaction, and rotation | Reviewed against `Logger.php`; preserved | 27, 38–39 | Keep |
| OPERATIONS.md | `/docs/OPERATIONS.md` | Local runbook, checks, and troubleshooting | Created without inventing production procedures | 34–39 | Keep |
| PERFORMANCE.md | `/docs/PERFORMANCE.md` | Limits, indexes, locks, and performance | Updated; real legacy statistics removed | 21, 27, 29, 38 | Keep |
| SECURITY.md | `/docs/SECURITY.md` | Data, networking, API, files, and secrets | Updated to state CSRF limitations and optional Basic auth | 22–23 | Review before any remote exposure |
| TESTING.md | `/docs/TESTING.md` | Isolation, coverage, and test limitations | Created from `tests/run.php` | 28, 35 | Update with the test suite |
| UX_UI.md | `/docs/UX_UI.md` | Navigation, interactions, and design-system status | Created from the dashboard and screenshot | A.3, 5, 13, 18, 36 | Keep if the UI evolves |
| STATUS-DOCUMENTACAO.md | `/docs/inventory/STATUS-DOCUMENTACAO.md` | Tracking for this activity | Created and populated after validation | 48 | Update in future audits |
| INVENTARIO-DOCUMENTACAO.md | `/docs/inventory/INVENTARIO-DOCUMENTACAO.md` | List, purpose, and action for each document | Created in this review | 17, 48 | Update when docs change |

## Documents not found in the snapshot

No other project Markdown files were found under `py/`, nor were LICENSE, CHANGELOG, CONTRIBUTING, independent API contracts, backup policy, CI/CD, or release documentation found. Private legacy data was not copied to the new repository.

## Template references

The instruction README in `Desktop/markdown`, indexes for 12 categories, the PHP example, and representative templates for projects, architecture/ADR, development, API, database, testing, security, DevOps, operations/observability, UX/UI, and governance were reviewed. AI, webhook, SLO, DR, privacy-law, and postmortem templates were not adopted because there is no corresponding product or environment evidence. Reference files remained outside the repository.
