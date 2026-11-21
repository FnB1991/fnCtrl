# fnControl 1.2.0-pl2 (hotfix)

**Requires:** 1.2.0-pl1 · **Migrations:** none

## Change
References must always be uppercase. Before, the CRN was normalised to uppercase only for validation and SH generation, while the displayed text (`crn_display`), "other" references and PO were stored exactly as typed (e.g. `2611nnr350005`).

- `app/core/shipments.php`: each reference and PO is `mb_strtoupper(…, 'UTF-8')` right after reading the form, so storage, CMR, labels, history and corrections all use the uppercase value.
- `public/assets/shipment-form.js`: reference and PO inputs are converted to uppercase while typing (caret position preserved), so the live preview matches.

## Existing data
Shipments saved before this patch keep their stored text. To convert them once, run on the VM (only `shipment_refs`):
`sudo mariadb cmrweb -e "UPDATE shipment_refs SET crn_display=UPPER(crn_display), po=UPPER(po), ref_value=IF(ref_type='other',UPPER(ref_value),ref_value)"`

## Tests
Lint, `node --check`, new `tests/pl120_2_refs_uppercase_test.php`, `version_sequence_test.php` with 1.2.0-pl2, full suite.

## Pending in production
New shipment with a lowercase reference (e.g. `2611nnr350099`) → field turns uppercase while typing; list, CMR and labels show `2611NNR350099`.
