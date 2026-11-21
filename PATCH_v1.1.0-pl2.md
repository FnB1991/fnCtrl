# fnControl 1.1.0-pl2

- **Requires:** `1.1.0-pl1`
- **Version:** `1.1.0-pl2`
- **Patch type:** incremental
- **Database migrations:** none

## Included

1. **Dashboard charts:** CSS specificity now explicitly controls the two SVGs. Desktop widths show only the wide chart; widths at or below 899 px show only the mobile chart.
2. **Shipments desktop table:** SH column is 132 px minimum and no-wrap; Date is 120 px minimum and no-wrap; Customer is at least 160 px; References may wrap. The desktop table uses automatic column layout to honor the minimums while fitting the available width.
3. **Cancelled shipments:** the Shipments list displays only the localized Cancelled badge when `cmr_status='Cancelled'`. Shipment detail shows only the CMR Cancelled status card, not a second Pending/Loaded card. Dashboard recent shipments already displayed one Cancelled badge and is covered by the render test.
4. **Button heights:** normal buttons use `--control-h` (44 px); compact/table buttons use `--control-h-sm` (36 px). Mobile Customers/Carriers action buttons remain 44 px for touch targets.
5. **Dashboard Top 5:** numeric Shipments and Pallets headings/cells are right-aligned with 12 px horizontal padding.

No business rules, SQL queries, permissions, PDFs, translation strings, CSRF flow or database schema were changed.

## Testado aqui

- Supplied `fnControl_source_v1.1.0-pl1.zip` extracted as the only base. `sha256sum -c CHECKSUMS.sha256`: **156/156 OK** before changes.
- PHP lint: all PHP files pass.
- JavaScript syntax: `node --check public/assets/app.js` passed.
- CSS parsing: zero parse errors.
- `tests/pl2_view_render_test.php`: **6/6 actual PHP view renders passed** with deterministic simulated PDO data:
  - Dashboard
  - Shipments (cancelled shipment with `loading_status='Pending'`)
  - Detail (same cancelled shipment)
  - Customers
  - Carriers
  - Users
- `tests/pl2_visual_test.php`: **11/11 checks passed**.
- All previous regression tests pass: alpha2 (12), alpha3 (26), alpha4 (46), alpha5 (35), alpha6 (21), final visual (19), language-key coverage (418 literal translation references), dashboard translations, client IP, login throttle and version sequence.
- Chromium responsive check on the rendered Dashboard view:
  - 1280 px: wide chart `block`, mobile chart `none`
  - 1024 px: wide chart `block`, mobile chart `none`
  - 768 px: wide chart `none`, mobile chart `block`
  - 390 px: wide chart `none`, mobile chart `block`
  - Exactly one chart visible at all four widths.
- Chromium desktop check on the rendered Shipments view at 1280 px, using a 240 px sidebar / 976 px content area:
  - Document width: 1280 px; no horizontal page overflow.
  - Table and wrapper: 976 px; table scroll width: 976 px.
  - SH cell: 132 px; Customer: 160 px; Date: 148 px; Actions: 220 px.
- Chromium button-height checks on rendered Customers, Carriers and Users views at 1280 and 390 px:
  - All measured buttons are exactly **36 px or 44 px**.
  - Compact table/user buttons are 36 px on desktop; Customers/Carriers row actions remain 44 px on mobile.
- Chromium Top 5 check at 390 px: numeric headings and values are right-aligned with 12 px left/right padding; document width remains 390 px.
- Manifest validation: all files included in the ZIP are declared and their SHA-256 values match.
- Simulated installation over the clean PL1 source: `VERSION` becomes `1.1.0-pl2`; all complete-tree checksums pass.

## Pendente em produção

- Confirm the same chart behavior on the production dashboard at 1280, 1024, 768 and 390 px.
- Confirm the real production Shipments dataset fits the 1280 px layout, especially unusually long customer names, CRNs and action combinations.
- Confirm Cancelled status presentation on a production shipment in the list, dashboard recent shipments and detail page.
- Confirm button heights and Top 5 spacing on the live Customers, Carriers and Users pages.

The view-render tests use a simulated PDO fixture rather than the production database. The actual PHP views were executed; they were not merely linted or inspected with grep. No production browser session or production data was available during this build.

**Install target:** `1.1.0-pl1` only. No database migration is required.
