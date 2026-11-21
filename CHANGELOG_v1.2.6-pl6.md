# Changelog — fnControl 1.2.6-pl6

- Fix the mobile More sheet so icons and labels remain horizontally aligned without overlapping adjacent entries at 390 px; preserve the EN/PT/NL language segment and bottom navigation layout.
- Fix customer verification navigation when the current URL contains a stale customer fragment; review suggestions now receive focus, while non-review results appear inline beneath the correct customer row.
- Add reversible before/after History records for customer and carrier creation, edits, activation changes, CSV imports, and automatic customer creation/update from CMR operations.
- Add field-level before/after rendering for customer and carrier History events, including all required customer recovery fields.
- Record technical OSM/VIES failure reasons without response bodies and pause Nominatim requests for 10 minutes after HTTP 403/429.
- No database migration. CMR PDF generation and shipment snapshots remain unchanged.
