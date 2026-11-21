# fnControl v1.1.0-alpha2

- Previous version: `1.1.0-alpha1`
- New version: `1.1.0-alpha2`
- Requires: `1.1.0-alpha1`
- Database migrations: none.

## Included

- Compact Dashboard: four primary cards, conditional overdue and partial sections, 14-day SVG chart, conditional 90-day top-five rankings, and five recent shipments.
- Ranking carrier selection: `loaded_carrier` for loaded shipments; otherwise `planned_carrier`; empty values excluded.
- Responsive ranking grid uses `minmax(0,1fr)`. The 280px minimum width is scoped to `.col-actions`.
- New Shipment: Carton(s), Computer Parts default (including server-side fallback), English-only label content, Label/CMR tabs, live overlays from `cmr_fields`, simplified 24-box CMR background, optional PNG/JPG background upload up to 2 MB.
- Empty carrier does not render a line in label PDF or preview.

## Changed files

- `VERSION`
- `CHANGELOG.md`
- `app/views/dashboard.php`
- `app/views/new.php`
- `app/views/settings.php`
- `app/core/shipments.php`
- `app/core/documents.php`
- `public/assets/app.css`
- `lang/en.php`
- `lang/pt.php`
- `lang/nl.php`
- `tests/alpha2_static_test.php`
- `app/views/shipments.php`
- `app/views/users.php`

## Tested here

- PHP lint across the application source tree.
- `node --check public/assets/app.js`.
- Static alpha2 regression checks.
- `version_compare()` sequence from 1.0.17 through 1.1.0.
- ZIP structure and SHA-256 integrity.

## Pending in production

- Actual updater installation/rollback on production.
- MariaDB execution of Dashboard queries against production schema/data.
- Browser verification at 1280, 768 and 390 px; confirm `document.documentElement.scrollWidth === document.documentElement.clientWidth` on every screen.
- Physical label/CMR preview comparison and PDF print verification.
- Upload/remove CMR background through Settings and confirm permissions/serving path.

## Installation

Install `fnControl_patch_v1.1.0-alpha2.zip` using the current updater while running v1.1.0-alpha1. No SQL migration is required. Take a database and application backup first.
