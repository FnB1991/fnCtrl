# fnControl 1.4.0-pl6 — Licence

Requires 1.4.0-pl5.

## Licence
- New `app/core/license.php` and admin page **Licence** (`index.php?p=license`).
- A licence is a JSON file signed with the author's Ed25519 key (fnAdmin). The signed text is `"fncontrol-license-v1\n" + payload`. Public keys are fixed in `app/core/product.php` (no `function_exists` guard, no config.php or setting can add a key). Key ids allow replacing a key later.
- Payload: licence id, customer, plan (`cmr` | `cmr_labels`), modules (`dock` requires `cmr_labels`, `verification`), users, issued, until, domains, and the SHA-256 of the installation code.
- Installation code `FNC-XXXX-XXXX-XXXX-XXXX` (Crockford base32, 80 bits) is created once per installation (`install_id` setting). A licence for another installation code or domain is refused.
- No licence: 3-day trial with everything and 3 users. Licence: warning 30 days before the end, 14 days of grace, then read-only.
- Read-only: viewing, search, reprint and export stay available; `shipments.create/correct/cancel`, `loading.confirm`, `customers.edit`, `carriers.edit` are refused (admins included, checked in `can()` before the admin shortcut). Nothing is deleted.
- Modules: without labels the label PDFs, label print events, label reprint options and label buttons are blocked/hidden; without dock all `loading.*` permissions are refused; without verification the online customer verification and bulk verification do not run.
- Users: active users (admins included, deleted and inactive not counted) against the licence limit, on creation (named lock) and on reactivation.
- Banners: trial/expiring/grace for admins, read-only for everyone.

## Review fixes
- Domain: checked against the canonical base URL in config.php (written by the installer). A web request whose Host differs from it counts as another domain, so a forged Host header proves nothing. Honest limit: on a server the customer controls, config.php and the code are under their control; the installation code is the main binding.
- Users: seats are counted and taken under the named lock `fncontrol_user_slot`; without the lock the operation is refused (never done unprotected). Reactivation uses the same lock around its transaction.
- Read-only: bulk customer verification (web route, `customer_bulk_verify_batch()` and the CLI) writes nothing without a writable licence and the verification module.

## Review fixes (round 3)
- Host: CLI (no request) and a web request without a Host header are no longer confused. A web request needs a Host equal to the canonical one; an empty, malformed or different Host gives the marker `!host-mismatch`, which can never be a licence domain (licence domains are now validated, both in fnControl and in fnAdmin).
- Read-only also blocks `customers.review` and `customers.merge` (review queue, applying suggestions, merging, undoing automatic changes), for admins too. Administration (settings, page setup, references, updates, database) stays available.

## Review fixes (round 4)
- Without a base URL in config.php the Host header is not trusted at all: no web request is a licensed domain, and the Licence page refuses to install a licence until the base URL is set (the trial keeps working). Installations made before the installer existed must add `'base_url' => 'https://their.domain'` under `'app'` in config.php.

## Signed updates
- The author's update keys are fixed in `product.php`. As soon as that list has a key, every package must carry a valid `manifest.sig`; the config.php key is then ignored (used only while the fixed list is empty).

## 2FA key
- If `storage/secrets/totp.key` is missing while users still have 2FA secrets, fnControl no longer creates a new key silently: it records "2FA key missing" in the history once and explains how to restore the backup or reset 2FA. `fncontrol-2fa-reset.php` clears the report once no 2FA secret is left.

## Fixes
- `app/core/references.php`: transaction flag simplified (PHPStan level 4 "right side of && is always false" from 1.4.0-pl5).
- `phpstan.neon`: cache in `storage/phpstan` (several sites on one server no longer share `/tmp/phpstan`).

## Author keys
- `product.php` now holds the author's public keys from fnAdmin (licence `L1`, updates `U1`, created 2026-11-20). From this version on, licences can be installed and **every later update must be signed** with fnAdmin (`fnadmin-sign-update.php`). This package itself is installed by the previous version's updater, so it does not need a signature.

## Tests
- New `v140pl6_license_test` (33 checks). View render tests load license.php; the verification test checks the new helper.
