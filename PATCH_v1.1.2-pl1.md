# fnControl 1.1.2-pl1 (hotfix)

**Requires:** 1.1.2 · **Migrations:** none

## Fixes
1. **Users page – Edit button hidden.** `.users-table` uses `table-layout:fixed` with explicit widths for columns 1–6 that summed to 100%. Version 1.1.2 inserted the 2FA column at position 5, so the Actions column became column 7 with no width and its Edit button was clipped. Widths are now defined for all seven columns (16/18/13/11/10/16/16 %). The mobile card layout (<900 px) is unchanged because its header row is hidden.
2. **Test fix.** `tests/totp_static_security_test.php` asserted that `storage/` and `config.php` do not exist, which is false on every real installation. It now checks that the TOTP key path lives under `storage/secrets/`.

No PHP application code, database schema or translation changes.
