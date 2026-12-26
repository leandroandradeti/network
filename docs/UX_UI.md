# Dashboard UX and UI

## Purpose and navigation

The browser application is a same-origin SPA served from `public/assets/`. It provides dashboard, device inventory, disabled devices, categories, an incidents view, and CFTV navigation. The incidents view currently calls an API route that is not implemented, so its list cannot load.

## Implemented interactions

- Dark/light theme selection.
- Aggregate device availability and latency.
- Category/status/search filtering.
- Device detail modal and history.
- Hide/reactivate actions individually and in batches.
- CSV import by file selection or drag-and-drop and CSV export.
- Camera inventory filters and synchronization controls.
- Email configuration and report controls.

The visual preview in [`images/dashboard-preview.png`](images/dashboard-preview.png) is a user-provided screenshot of the fictitious demo dataset.

## Data and empty states

Dashboard values are returned by `/api/dashboard` from SQLite. Initial display depends on a successful API request; demo setup seeds sample inventory and history. If a database has no devices, the interface should be checked against the API response before assuming there are static fallback metrics.

## Design-system status

No separate token library, component framework, accessibility audit, or design-system document was identified. The HTML/CSS implement the current visual system directly. Keyboard/contrast compliance is pending formal validation.
