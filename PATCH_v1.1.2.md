# fnControl 1.1.2 — TOTP 2FA

**Base:** fnControl `1.1.1-pl7`  
**Base ZIP SHA-256:** `912450c38937366241249eb7620b78c57274ea09f91741c5ff55a21d4e0a6173`  
**Version:** `1.1.2`  
**Requires:** `1.1.1-pl7`  
**Migration:** `015_totp_2fa.sql`

## Scope

This patch adds optional TOTP two-factor authentication only. UptimeRobot, VM automatic updates, and backup-restore testing are not included.

The following decisions are retained:

- 2FA is optional for every user, including administrators.
- A successfully verified computer can be remembered for 30 days.
- Recovery is available only through the CLI command on the VM. There are no backup codes and no administrator reset button in the web interface.

## Changes

### TOTP

- RFC 6238, SHA-1, six digits, 30-second time step, ±1 step tolerance.
- Twenty random bytes encoded as unpadded Base32.
- Constant-time code comparison with `hash_equals`.
- Anti-replay using `users.totp_last_step`, updated atomically while the user row is locked.

### Secret storage

- TOTP secret is stored encrypted with `sodium_crypto_secretbox` as Base64 of `nonce || ciphertext`.
- The 32-byte key is generated on first setup at `storage/secrets/totp.key`.
- The secrets directory is set to `0700`; the key file is set to `0600` and its permissions are verified.
- If sodium is unavailable, the account page explains that 2FA cannot be enabled and does not offer the activation form.
- The key is never displayed and `storage/` is not part of this patch.

**Backup note:** include `storage/secrets/totp.key` in the server's protected backups. Restoring the database without this key makes existing encrypted TOTP secrets unreadable; recovery would then require the CLI reset for each affected account.

### Database

Migration `015_totp_2fa.sql` adds:

- `users.totp_secret_enc`, `users.totp_enabled_at`, `users.totp_last_step`.
- `trusted_devices`, with a unique SHA-256 token hash, 30-day expiry, device metadata, user/expiry index, and `ON DELETE CASCADE` foreign key.

`014_user_sessions_maintenance.sql` is preserved byte-for-byte. The migration uses MariaDB `IF NOT EXISTS` clauses.

### Account and login

- The Password page contains the optional two-step verification section.
- Activation confirms the current password, keeps the secret only in the session until a valid code is entered, displays a QR PNG data URI from the bundled QR encoder and a grouped manual key, then stores the encrypted secret and trusts the current computer.
- Disabling requires both the current password and a valid TOTP code.
- Trusted computers can be listed, removed individually, or all revoked.
- Login asks for a TOTP code only after the password is valid and no valid trusted-device cookie exists.
- The pending login expires after five minutes, is not an authenticated session, and cannot access `index.php` routes.
- Five invalid codes discard the pending login and are recorded in the existing `login_attempts` throttling path.
- The cookie is `__Host-fnc_td`, Secure, HttpOnly, SameSite=Lax, Path=/, with a 30-day Max-Age. Only its SHA-256 hash is stored in the database.
- Expired trusted devices are removed by `login_attempt_cleanup()`.
- Trusted devices are revoked on 2FA disable, password changes, user deactivation/anonymization, and maintenance session-version revocation.

### Administration and recovery

- User Administration has a read-only 2FA status column. There is no web reset action.
- Integrity verification and baseline generation now include `bin/`.
- The CLI recovery command is outside `public/` and refuses non-CLI SAPIs.

List users with active 2FA:

```bash
cd /home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online && sudo -u fnsolutions-cmr php bin/fncontrol-2fa-reset.php --list
```

Reset 2FA for one login:

```bash
cd /home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online && sudo -u fnsolutions-cmr php bin/fncontrol-2fa-reset.php <login>
```

The command clears the three TOTP columns, removes all trusted devices for that user, records `2FA reset via CLI` in History, and prints a short confirmation. A nonexistent login returns a non-zero exit code.

## Security and compatibility

- No inline executable JavaScript was added. The PL7 CSP policy remains unchanged (`script-src 'self'`).
- Existing users are not forced to enable 2FA.
- Existing password-only login behavior remains unchanged for users without TOTP enabled.
- No `config.php`, `storage/`, `install.lock`, or `public/install/` content is included.
- No change was made to migration 014.

## Validation performed

- PHP lint: all PHP files passed.
- Existing regression suite: passed, including the 42/42 administration view/action checks.
- Translation parity: EN/PT/NL identical; all 563 literal keys used by the application exist in all languages.
- RFC 6238 SHA-1 test vectors (6 digits), ±1 window, malformed-code rejection, and anti-replay passed.
- Secretbox round-trip and key permissions (`0700` directory, `0600` key file) passed.
- Simulated login-flow tests passed: no-2FA compatibility, password-first pending state, valid TOTP, trusted-device bypass, wrong-user/expired cookie rejection, replay rejection, five-failure throttling, and pending expiry.
- Login, 2FA challenge, Password-page disabled/setup/enabled states, and Users view were rendered.
- Chromium UI tests passed for the login challenge, QR PNG data URI, trusted-device list, and disable form. Zero observed `securitypolicyviolation` events and zero console/page errors. Responsive checks passed at 390, 768, and 1280 px.
- The CLI recovery endpoint returned 404 under PHP's non-CLI `cli-server` SAPI.
- The migration runner function was exercised with a PDO-compatible test fixture; `015_totp_2fa.sql` was selected and passed through the runner, and migration 014's SHA-256 remained unchanged.

### Environment limitation

This build environment has no PDO drivers installed (`PDO drivers =>` empty) and no MariaDB server/client. Therefore the migration could not be applied to a live MariaDB instance here; the migration runner contract was tested with a deterministic PDO-compatible fixture. The production updater must apply `015_totp_2fa.sql` during installation. The Chromium harness used rendered PHP fixtures and the equivalent CSP policy in a test document; it did not validate a production HTTP response header.

## Installation

Install this patch through the existing fnControl updater while the production version is `1.1.1-pl7`. The updater will apply `015_totp_2fa.sql`. Confirm the updater reports the new version as `1.1.2` and the migration as applied before testing TOTP activation with a real authenticator app.
