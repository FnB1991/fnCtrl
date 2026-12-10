# fnCtrl — first-run checklist

Work through this list once, after `INSTALL.md` and before the first real shipment. Tick every line. The person who
does it needs the temporary admin password printed by the installer and a phone with an authenticator app.

## A. Server (technical administrator)

- [ ] The site opens on `https://<your-domain>/` with a valid certificate and redirects to the login page.
- [ ] `curl -sI https://<your-domain>/login.php` shows `Content-Security-Policy`, `Strict-Transport-Security`,
      `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- [ ] `https://<your-domain>/health.php` answers `{"status":"ok"}` (add it to your uptime monitor).
- [ ] `config.php` is mode `0640`; `storage/secrets/` is `0700`; `storage/secrets/totp.key` is `0600`.
- [ ] `https://<your-domain>/../config.php`, `/config.php` and `/storage/` are not reachable (404).
- [ ] The two required cron jobs are installed (licence check every minute, housekeeping daily). Add the backup job
      and, if you will use webhooks, the `--webhooks` job (`INSTALL.md` § 7).
- [ ] PHP `display_errors` is Off and `app.debug` is not set.
- [ ] The database user has rights on its own database only.
- [ ] Outbound HTTPS to `licence.fnsolutions.online` works: `php bin/fncontrol-license-check.php` as the site user
      prints `ok:…` (or `skipped` when a check ran in the last seconds).

## B. First administrator

- [ ] Sign in with the temporary password and choose a new password (16+ characters from a password manager).
- [ ] Set up two-step verification (TOTP) with the authenticator app. Store the manual key in your password manager.
- [ ] Complete the four-step setup wizard: company (sender, SH prefix), reference format, place of issue and CMR
      printer calibration, label printer and test label.
- [ ] General Settings › Licence: send the installation code and domain to the supplier and install the licence
      (`FNCTRL_INSTALLATION_GUIDE.md` § 7). The page shows "Active".
- [ ] General Settings › System: set the session timeouts your policy requires; tick "Behind Cloudflare" only if the
      site really is behind Cloudflare; check that trusted proxies lists only your own reverse proxies.
- [ ] General Settings › System: enter the data protection authority for the privacy page (`privacy.php`).

## C. Backups (do not skip)

- [ ] On an administrator's computer (not the server), create the backup key pair with
      `php bin/fncontrol-backup-key.php <private-key-file>` and keep two offline copies of the private key.
- [ ] Paste the public key into General Settings › System › backup public key.
- [ ] Run `php bin/fncontrol-backup.php` once as the site user; it prints a `.sql.gz.fncb` file name.
- [ ] Copy that backup off the server, decrypt it with the private key and run the rehearsal restore
      (`FNCTRL_BACKUP_RESTORE_GUIDE.md` § 5). Write down the date of this first successful test.
- [ ] Your hosting panel's own daily backup is also on.
- [ ] Back up `storage/secrets/totp.key` separately from the database dumps.

## D. Master data

- [ ] Customers: add or import (CSV) your consignees. Check the review queue for incomplete addresses.
- [ ] Carriers: add or import the carriers you use.
- [ ] Page setup › CMR: print one CMR on the pre-printed form and adjust the positions if needed.
- [ ] Page setup › Label: print one pallet label and check that the QR code scans with the device you will use.

## E. Users and permissions

- [ ] Create one account per person (never shared accounts). The trial allows 3 users; the licence sets the limit.
- [ ] Give each person the lowest role that fits: Operator for warehouse/office staff, Viewer for read-only
      dashboards, Admin only for administrators. Review the permission matrix (`docs/SPEC.md` § 4.2).
- [ ] Ask every administrator to set up two-step verification; recommend it for everyone.
- [ ] If e-mail is configured, test "Forgot password?" with one account.

## F. Optional features (switch on only what you will use)

- [ ] Email (SMTP): send a test e-mail; use STARTTLS or SSL/TLS.
- [ ] Integration API: create one token per connected system with the narrowest scopes (untick
      `shipments:write` for a read-only system); store the token once shown; set the webhook address (public
      HTTPS only) and give the receiver the signing secret (`docs/API.md`).
- [ ] Loading photos and proof of delivery: switch on in General Settings › System, then test once.
- [ ] Customer verification (OpenStreetMap / VIES): note it on your privacy page if you use it.

## G. Dry run (test data only)

- [ ] Create a test shipment, print the CMR and labels, scan the pallets on the Outbound scan page, confirm loading,
      then revert the loading and cancel the shipment with a reason. Check that History shows every step.
- [ ] Open General Settings › System health: every line is green or explained.
- [ ] Note the fnCtrl version (page footer) and the date in your operations log.
