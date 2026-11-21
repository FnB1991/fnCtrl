# fnControl 1.2.0-pl1 (hotfix)

**Requires:** 1.2.0 · **Migrations:** none

## Bug
Saving a shipment failed with
`SQLSTATE[22007]: Invalid datetime format: 1366 Incorrect integer value: '' for column cmrweb.shipments.customer_id`
whenever the recipient typed in the form did not exactly match a customer record and "save customer" was not ticked. `PDOStatement::fetchColumn()` returned `false`, which the driver sent as `''` to the INT column.

## Fix
`app/core/shipments.php`: the customer lookup result is normalised — no match → `NULL`, a match → `(int)` id. The column already allows NULL (`ON DELETE SET NULL`). Both create and correction paths use the same variable.

## Tests
- lint; new static test `tests/pl120_1_customer_id_test.php`; `version_sequence_test.php` includes 1.2.0-pl1; full suite passes.

## Pending in production
Create a shipment with a recipient that is not in the customer list and "save customer" unticked → it must save and print normally.
