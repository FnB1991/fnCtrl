# fnControl 1.2.0 — first production release

**Requires:** 1.1.2-pl2 · **Migrations:** none · **Code changes:** none (version consolidation)

1.2.0 is the production baseline. It contains exactly the code of 1.1.2-pl2; only `VERSION`, `CHANGELOG.md`, these notes and the version-sequence test change.

## What 1.2.0 contains
- **Shipments:** CMR and pallet labels (PDF), corrections, reprint, cancel, loading confirmation, history (append-only, protected by triggers), CSV exports with formula-injection protection.
- **Master data:** customers, carriers, settings, CMR field calibration, label templates.
- **Users and access:** roles and a permission matrix, per-user overrides, anonymised deletion, session revocation and maintenance mode, login throttling with trusted-proxy client IP.
- **2FA (optional):** TOTP (RFC 6238) with an encrypted secret (`storage/secrets/totp.key`), 30-day trusted computers, and a CLI-only reset (`bin/fncontrol-2fa-reset.php`).
- **Security headers:**
  - strict CSP (`script-src 'self'`, no inline scripts; `csp_enforce` in `config.php`, default `true`);
  - `__Host-fnc` session cookie (Secure, HttpOnly, SameSite=Lax);
  - Permissions-Policy, COOP, X-Robots-Tag, HSTS (Cloudflare).
- **Operations:**
  - updater with manifest, SHA-256 verification, database backup before migrations, and an integrity view (app/public/lang/bin);
  - daily backup to OneDrive with 30-day retention, restore tested;
  - UptimeRobot monitoring;
  - unattended security upgrades on the VM.

## Migrations present
001–015. The last one is `015_totp_2fa.sql`; the next migration must be **016**.
