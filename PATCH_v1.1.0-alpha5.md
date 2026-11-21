# fnControl 1.1.0-alpha5

- **Requires:** 1.1.0-alpha4
- **Version:** 1.1.0-alpha5
- **Patch type:** incremental
- **Database migrations:** none

## Included

### Customers
- Standardized the six customer fields in this order: Company Name, Street, Postcode - City, Country, ISO, Status.
- ISO is filled from the selected country through an authenticated, permission-checked endpoint and remains editable.
- Status is editable as Active/Inactive.
- CSV import/export uses the same six-field order; imported and saved text has duplicate whitespace collapsed.
- Existing customer records and the current database schema are retained.

### Global hidden state and shipment dialogs
- Added `[hidden]{display:none!important}` as the first rule in `public/assets/app.css`.
- Loading dialog title includes SH and customer. Fields are one column and full width, with the carrier-name field shown only for Other.
- Review is primary; Confirm loading is primary and replaces Review only after the summary is shown. Cancel is outlined.
- Existing 60-second refresh is paused while the dialog is open and the response is discarded if the dialog opens during a fetch.
- Cancel summary uses `{customer}` consistently. Reprint has its own `confirm_reprint_details` translation in EN/PT/NL.

### History
- Shipment History dialog and Admin History default view now render a newest-first timeline.
- Each event shows local date/time, user and translated event name. Changes are rendered as translated field labels and readable old/new values, including reasons.
- UUID, IP, source, revision and raw JSON are excluded from the timeline.
- Admin-only technical data is behind the collapsed **Technical details** disclosure.

### Quantity
- Added `qty_label(int $n, ?string $lang=null)` using `qty_one` and `qty_other` translations.
- Replaced user-facing CTN/CTNS/Carton(s) text with Quantity / Quantidade / Aantal and localized singular/plural values throughout New Shipment, Shipments, Loading, Dashboard recent shipments, Detail, and CSV export.
- The loading-data endpoint now returns the already formatted `qty_text`, so automatic refresh does not drop the unit.
- PDF output remains English: labels use `1 CARTON` / `N CARTONS` and `QUANTITY - TOTAL SHIPMENT`; CMR uses `1 carton` / `N cartons`. The previews use matching English text.
- Removed the unused `qty_unit` setting from Settings and the installer. The legacy database column name `ctn` is retained internally; no CTN wording remains visible in the UI.

## Planned for 1.1.1 — not implemented in alpha5

The next administration phase is planned as a role-permission matrix:
- Rows are permissions grouped under Dashboard, Shipments, Loading, Customers, Carriers, History and Administration.
- Columns are Admin, Operator, Viewer and custom roles.
- Light-lilac header, centered 18px checkboxes, thin row separators, fixed first column and horizontal scrolling contained within the card on mobile.
- Admin permissions are always checked, grey and disabled.
- White card title: “Choose what each role can access”; outlined “+ New role” action.
- Top-right pill actions: outlined Cancel and primary Save.
- User-specific exceptions use the same visual matrix with read-only “Role default” and editable “This user” columns.

## Testado aqui

- Base archive `fnControl_source_v1.1.0-alpha4.zip`: `VERSION` is 1.1.0-alpha4; `sha256sum -c CHECKSUMS.sha256` passed all 139 entries.
- PHP syntax: all 56 PHP files passed `php -l`.
- JavaScript syntax: `public/assets/app.js`, the rendered New Shipment inline script and the Shipments dialog inline script passed `node --check`.
- Regression suite: alpha2 static checks, alpha3 static checks (26), alpha4 static checks (46), alpha5 static checks, client IP tests (8), dashboard translations, login throttle tests and version sequence tests passed.
- Headless Chromium browser fixture using the production CSS, production `app.js` and production Shipments dialog handler: all five dialogs (Load, Cancel, Reprint, Correct, History) opened and closed with Esc at 390, 768 and 1280px (15/15 viewport-dialog checks). Verified hidden Other field and Confirm button, conditional Other field, Review-to-Confirm transition, contextual Load title, cancel/reprint summaries, lazy Correct/History fetch and timeline wrapping without horizontal overflow.
- No database migration is required. The patch ZIP manifest and file hashes are validated separately before delivery.

## Pendente em produção

1. Install through the fnControl updater over 1.1.0-alpha4; confirm backup and successful integrity status 1.1.0-alpha5.
2. Test customer create/edit, ISO auto-fill and manual override, Active/Inactive, six-column CSV import/export and whitespace cleanup with real records.
3. Export a filtered Shipments CSV and confirm Quantity label and singular/plural values in EN/PT/NL.
4. Test loading with an active carrier and Other, including validation errors, plate, notes, review, confirmation, success flash and a 60-second refresh while the dialog remains open.
5. Open Cancel, Reprint, Correct and History dialogs on the production site; confirm translations, timeline event labels, change summaries and Admin Technical details.
6. Print sample label and CMR PDFs for quantities 1 and greater than 1; compare both previews to the generated PDFs.
7. Verify the real production site at 390, 768 and 1280px and confirm `document.documentElement.scrollWidth === document.documentElement.clientWidth`.

**Do not install directly over a non-alpha4 version.** The patch requires 1.1.0-alpha4.
