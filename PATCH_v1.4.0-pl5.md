# fnControl 1.4.0-pl5

Requires 1.4.0-pl4.

## No built-in reference format
- The code no longer contains any company-specific reference format (the old "NNR" pattern is gone from `sh_from_crn`, the shipment form JS and the label-test samples).
- Installations without a saved `ref_config` learn their format once from their own automatic shipments (last 60 first references), save it and log "Reference format learned". With no usable history nothing is saved or recorded: the installation stays in free mode (sequential SH numbering) and a later request learns once usable shipments exist, unless an admin configures References first. (New installations already save a free format in the installer, so this only concerns updated installations.)
- Learning (review fixes): every window of 3 consecutive references among the 60 is a candidate; each candidate is checked against the whole sample and the one that accepts the most wins, only if it accepts at least half. The first save uses INSERT IGNORE inside a transaction with its history event, so it never overwrites a format an admin saved meanwhile and parallel requests write only once.
- Editing an existing shipment no longer re-checks its first reference against the current format (its SH is kept).
- `app/data/cmr_field_positions_mm.csv`: field descriptions no longer show a company reference example. Known exception: `sql/migrations/002_shipment_refs.sql` (historical migration, left unchanged on purpose).
- Placeholders are neutral ("Reference"), or show an example generated from the installation's own configured format.

## Fixed product name
- New `app/core/product.php`: `product_name()` = "fnControl" and `product_version()` (VERSION file).
- Header, login and privacy pages use `product_name()`; a stored `app_name` setting is ignored.
- Settings no longer save `app_name`; the field shows "fnControl · v<version>" read-only with an explanation that only the creator can change it.

## Tests
- `v140pl4_references_test` updated (learn-once, no NNR in app code).
- New `v140pl5_product_name_test`.
