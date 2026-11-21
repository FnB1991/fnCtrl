# fnControl v1.1.0-alpha4

- Previous version: `1.1.0-alpha3`
- New version: `1.1.0-alpha4`
- Requires: `1.1.0-alpha3`
- Database migrations: none.

## Included

- Loading list now has exactly the requested data columns: SH, Customer, CRN, Pallets, Qty and Carrier. The carrier cell shows the planned carrier or the translated “To be defined” label and a translated Load / Carregar / Laden button.
- Removed row-level loading forms. One shared native `<dialog>` is used for the entire page.
- The dialog offers active carriers only, plus an explicit Other option with a required free-text carrier name. Truck plate and loading notes are retained.
- A review step shows SH, customer and pallet count before the final Confirm action.
- Saving is handled by `index.php?p=loading-save`, with POST-only handling, `loading.confirm`, CSRF validation and server-side validation that a selected carrier is active (or that Other has a non-empty name).
- Success closes the dialog and reloads the list with a flash message. Errors remain visible in the open dialog without discarding entered values.
- The 60-second refresh pauses while the shared dialog is open, so it cannot replace rows during data entry.
- Loading rows render as responsive cards on mobile with no horizontal scrolling.
- Fixed Users → Edit permissions → Restore role defaults by replacing inline `onclick` JSON with an escaped `data-role-defaults` attribute and delegated event listener.
- Dashboard activity chart uses integer Y-axis ticks (`0`, `$step`, `$step*2`, `$step*3`, `$top`) and scales bars to the rounded-up top.
- Added the mobile 16px input/select/textarea rule to prevent iOS Safari focus zoom.
- Confirmed the dashboard Top 5 carriers query uses `loaded_carrier` for loaded shipments and `planned_carrier` otherwise; no query change was needed.
- All new interface strings are translated in EN/PT/NL.

## Testado aqui

- Source base `fnControl_source_v1.1.0-alpha3.zip`: `sha256sum -c CHECKSUMS.sha256` — 137 OK.
- PHP syntax checks for every changed PHP file.
- JavaScript syntax check with `node --check`.
- Static assertions for six loading columns, shared dialog, active-carrier lookup, CSRF and permission enforcement, refresh pause, role-default data attribute, integer chart ticks and mobile 16px inputs.
- Patch ZIP declaration test: every ZIP member except `manifest.json` is declared in `manifest.files` with a matching SHA-256.
- Simulated overlay of the patch on the alpha3 source tree and full-tree checksum verification.

## Pendente em produção

1. Install this incremental patch through the fnControl updater on the running `1.1.0-alpha3` instance. Expected: updater accepts `requires=1.1.0-alpha3`, backs up files/database and completes without undeclared-file or checksum errors.
2. Open Loading with pending shipments. Expected: six columns only; no open forms embedded in rows.
3. Open Load on a row. Expected: one shared dialog opens; active carriers are listed; Other reveals a required text field.
4. Attempt Confirm without a carrier. Expected: validation message and dialog remains open.
5. Review a valid shipment. Expected: summary shows the correct SH, customer and pallet count before Confirm.
6. Confirm. Expected: shipment becomes Loaded with selected actual carrier, truck plate and notes; dialog closes; list reloads and shows the success message.
7. Keep the dialog open for more than 60 seconds while typing. Expected: list refresh does not run and no entered value is lost.
8. Verify mobile cards at 390px and 768px and desktop at 1280px. Expected: no horizontal page scrolling and consistent row/dialog controls.
9. Verify Users role-default restoration and Dashboard chart labels. Expected: defaults apply without visible JavaScript text; Y-axis labels are unique integers.
10. Create a shipment, mark it loaded with an actual carrier, and inspect Dashboard Top 5 carriers. Expected: ranking uses the actual loaded carrier.
