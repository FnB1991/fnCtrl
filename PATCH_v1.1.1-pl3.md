# fnControl patch 1.1.1-pl3

**Base required:** `1.1.1-pl2`  
**Target version:** `1.1.1-pl3`  
**Date:** 2026-11-17  
**Database migrations:** None

## Scope

This patch corrects the two visual defects reported after production validation of `1.1.1-pl2`. It does not change application workflows, permission rules, SQL, or database structure.

### 1. Edit User → Permissions table

- Force `.user-permission-table td` to use `display:table-cell`, `text-align:center`, `vertical-align:middle`, and `width:110px`.
- Set checkbox margins to zero.
- Keep the checkbox itself centered in the matching header column (maximum measured center delta: 2 CSS px).
- Position the `Personalized` badge inline immediately to the left of the user checkbox, without wrapping or moving the checkbox center.

### 2. Data / Permissions tabs

- Reset tab border/background and inactive text color.
- Active tab receives the theme accent as its 2 px bottom border and the ink text color.
- The browser test verifies computed active border color equals the resolved `--accent`, and the inactive border is transparent.

## Files in this patch

- `public/assets/app.css`
- `tests/admin_responsive_browser_test.py`
- `tests/version_sequence_test.php`
- `VERSION`
- `CHANGELOG.md`
- `PATCH_v1.1.1-pl3.md`
- `CHECKSUMS.sha256`

All patch files are listed in `manifest.json` with SHA-256 hashes. `manifest.json` is the only ZIP member not listed inside its own file list.

## Validation

### Testado aqui

- `php tests/admin_view_action_test.php user_dialog_edit`: passed; the changed Edit User view executed with the simulated PDO fixture.
- `php tests/admin_view_action_test.php all`: 42/42 administration view/action checks passed.
- `php tests/pl2_view_render_test.php`: 6/6 views executed and rendered using simulated PDO.
- `python3 tests/admin_responsive_browser_test.py`: passed in Chromium at 390, 768 and 1280 px. The test clicks Data and Permissions, checks computed tab styles, measures every checkbox against its corresponding column header (<=2 px), checks the badge stays adjacent and unwrapped, and retains existing dialog interactions.
- `php tests/pl2_render_assets_test.php`, `php tests/pl2_cache_busting_test.php`, `php tests/pl2_visual_test.php`, `php tests/pl3_regression_test.php`, and `php tests/lang_keys_test.php`: passed.
- PHP lint: all 71 PHP files passed. CSS parser: 609 rules, 0 parse errors. Full `CHECKSUMS.sha256` verification and ZIP manifest checks passed after packaging.

### Pendente em produção

- Install this patch over `1.1.1-pl2` and confirm the permissions table and tab appearance in the actual production browser/theme.
- No database migration or data update is required.

## Installation

Apply this patch only to `1.1.1-pl2`. Back up the application files first, extract the patch preserving paths, and verify the resulting version is `1.1.1-pl3`.
