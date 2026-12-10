# fnCtrl — administrator guide

For the people who run an fnCtrl installation: user management, settings, licence, integrations, monitoring and
routine maintenance. Installation is in `FNCTRL_INSTALLATION_GUIDE.md`; backups in `FNCTRL_BACKUP_RESTORE_GUIDE.md`;
updates in `FNCTRL_UPGRADE_AND_ROLLBACK_GUIDE.md`. The functional rules behind each screen are in `docs/SPEC.md`.

## 1. Administration screens

| Screen | Route | Permission |
|---|---|---|
| Users (accounts, roles, permission matrix) | `?p=users` | `admin.users` |
| General Settings (Company, Reference format, System, Licence, Email, API, Updates, Database, Integrity, System health) | `?p=settings` and its tabs | `admin.settings` and the matching `admin.*` permission |
| Page setup (CMR and label positions, printers) | `?p=page-setup` | `admin.page_setup` |
| History (audit trail) | `?p=history` | `history.view` |
| What's new | `?p=changelog` | signed-in users |

## 2. Users, roles and permissions

### 2.1 Roles

| Role | Intended for | Default access |
|---|---|---|
| Admin | Administrators | Everything the licence allows. Always needs two-step verification when the server can store 2FA secrets. |
| Operator | Office and warehouse staff | Dashboard, shipments (create, print, correct, cancel), outbound loading and scanning (incl. manual entry), customers, carriers, history. |
| Viewer | Read-only screens | Dashboard only. Grant more per user or with a custom role. |

Custom roles can be created in the permission matrix. Each user can also have overrides. The full permission list with
dependencies and defaults is in `docs/SPEC.md` § 4.2. Rules that no permission can change:

- Cancelling a shipment that is already **Loaded** needs the Admin role.
- Customer review, merge and bulk verification need the Admin role.
- Downloading a database backup needs the Admin role and the password again.
- A user manager who is not Admin cannot give anyone a role that carries an `admin.*` permission.
- The licence can only remove permissions, also from administrators.

### 2.2 Accounts

- One account per person. Logins are unique and never reused, also after deletion, so the history never mixes two
  people. Screens show the display name.
- New account: either set a temporary password (the user must change it at first sign-in) or, with e-mail
  configured, send an invitation link (valid 72 hours).
- Password rules: at least 10 characters with letters and digits; common passwords are refused.
- Reset a password from the Users screen (temporary password). Changing a password signs out the user's other
  sessions.
- Two-step verification (TOTP) is per user; required for administrators by the System setting "Require 2FA for
  administrators". A user who lost the phone: `php bin/fncontrol-2fa-reset.php <login>` as the site user.
- Protected accounts (for example the owner's admin account) cannot be changed or deleted from the interface by other
  users; manage the list with `php bin/fncontrol-protect-user.php --list | <login> | --remove <login>`.
- The number of active users is limited by the licence (3 in the trial). The fourth account is refused with a clear
  message.

## 3. Settings you should review

| Setting | Recommendation |
|---|---|
| Session idle minutes / maximum hours | Defaults 60 min / 12 h. Shorter for shared PCs. |
| Require 2FA for administrators | Keep on. |
| Trusted proxies | Only your own reverse proxies. The default `127.0.0.1,::1,10.97.0.1` fits a single server with a local proxy; check it against your network. CIDR ranges are accepted (`SECURITY.md`). |
| Behind Cloudflare | Tick only when the site is served through Cloudflare. |
| Backup public key, retention, include shipment files | Set the key (encrypted backups). Retention default 30 days. |
| Loading photos / Proof of delivery | Off by default. When on: photos are kept 365 days, POD records 2 years. |
| Install as app (PWA) | Off by default. Lets phones add fnCtrl to the home screen. |
| Verify customers online | On by default. Sends company addresses to OpenStreetMap Nominatim and VAT numbers to EU VIES. Switch off if your privacy policy does not cover it. |
| Data protection authority | Shown on the privacy page. |
| CSV separator, overdue days, reprint window | Local preferences. |

## 4. Licence

General Settings › Licence shows the installation code, domain, licence number, plan, modules, user limit, expiry
date, the last online check, the customer data in the licence and the supplier's contact. Activation is described in
`FNCTRL_INSTALLATION_GUIDE.md` § 7.

| Situation | What to do |
|---|---|
| Banner "licence expires in N days" | Ask the supplier for a renewal. A renewed licence is applied automatically by the online check (no new file needed) or by installing the new text. |
| More users or another module needed | Ask the supplier. The changed licence is picked up by the online check within a minute. |
| Banner "licence server not reached" | See `INSTALL.md` § 9: check the cron job, outbound HTTPS and the server clock. Block after 7 days without contact. |
| New domain or new server | Ask the supplier for a licence for the new domain or installation code before you move. |
| Licence blocked (revoked or suspended) | Only the licence page works; the API answers 403. Contact the supplier. |

## 5. E-mail (optional)

General Settings › Email: SMTP host, port, encryption (STARTTLS or SSL/TLS; "none" only for a relay without
sign-in), user, password (stored encrypted), sender address. Send a test e-mail. Then switch on each feature you
want: "Forgot password?", invitations, Email CMR. E-mails are in English. Administrators also receive licence warning
e-mails (offline day 3 and day 6) when e-mail is configured.

## 6. Integration API and webhooks (optional, licensed module `api`)

General Settings › API. Full technical reference: `docs/API.md`.

- Switch the API on. Create one token per connected system. The token is shown **once**; store it in the other
  system's secret store.
- Scopes: `shipments:write` (send orders, cancel own orders), `shipments:read` (read own orders),
  `shipments:read-all` (read every token's orders). The form pre-ticks write and read: **untick write for a
  read-only integration.** Give an expiry date where possible and revoke tokens that are no longer used.
- Orders received through the API wait in **Incoming orders** until an operator checks and prints them.
- Webhook: a public HTTPS address of the receiving system. Private, loopback and plain-HTTP addresses are refused.
  Each delivery is signed with HMAC-SHA256 using the secret shown on the page. A failed delivery is retried up to 8
  times over about a day (1 min, 5 min, 15 min, 1 h, 3 h, 6 h, 12 h), then marked failed. System health shows failed
  deliveries of the last 7 days. Install the `--webhooks` cron job for timely retries.
- The API follows the licence: read-only licence → writes refused (403 `licence_read_only`); blocked → every call
  refused (403 `licence_blocked`).

## 7. Monitoring

### 7.1 Built-in

| Where | What it shows |
|---|---|
| `https://<site>/health.php` | `{"status":"ok"}` when PHP and the database answer. For uptime monitors (no login, no details). |
| General Settings › System health | PHP version and extensions, database, storage permissions, last run of each cron job, history triggers, pending migrations, backup size and encryption, missing shipment files, disk space, recent errors, e-mail sign-in security, **licence state, failed webhook deliveries and integrity baseline (since 2.11.2)**. |
| General Settings › Integrity | Installed files compared with the baseline written at installation (since 2.11.2) and after every signed update; client IP detection. |
| Licence page | Licence state and last online check. |
| Cron exit codes | 0 OK, 1 error, 2 backup without files archive, 3 no `config.php`, 4 skipped during maintenance (`INSTALL.md` § 7). |
| PHP error log | Uncaught errors (users only see a generic 503). Security events such as "admin 2FA cannot be enforced" are logged here. |

fnCtrl does not send alerts by itself, except the licence e-mails. Use your hosting panel or an uptime monitor for
`health.php`, and have cron e-mail you on a non-zero exit code if your platform supports it.

### 7.2 Operational checklist

| When | Check |
|---|---|
| Daily | System health has no red line; last backup is from the last night. |
| Weekly | Failed webhook deliveries (System health) are 0, or the receiving system was informed. Users screen: no accounts of people who left. |
| Monthly | Copy one backup off the server and run the rehearsal restore (`FNCTRL_BACKUP_RESTORE_GUIDE.md` § 5). Integrity shows all files matching. Disk space. Licence expiry date. |
| Each update | Follow `FNCTRL_UPGRADE_AND_ROLLBACK_GUIDE.md`; afterwards Integrity and System health. |
| Twice a year | Review roles and per-user overrides; revoke unused API tokens; check that every administrator still has 2FA. |

## 8. Data retention (automatic, housekeeping job)

| Data | Kept |
|---|---|
| Sign-in attempts | 30 days |
| Remembered computers (2FA) | until expiry (30 days) |
| History (audit trail) | as long as the installation is used; append-only, IP addresses stored truncated |
| Loading photos | 365 days |
| Proof of delivery (name, signature, photos, truncated IP) | 2 years |
| Database backups in `storage/backups` | retention setting (default 30 days, the newest always kept) |
| Shipment files archives in backups | 14 days |
| Shipments, customers, carriers | as long as the installation is used |

These periods are product decisions; changing them needs a new release. Shipments are cancelled, never deleted.
Requests from individuals to see or delete their data are handled by the operating company (see the privacy page);
there is no self-service tool.

## 9. Command-line tools (run as the site user)

| Tool | Purpose |
|---|---|
| `fncontrol-install.php` | Installation and `--check`. |
| `fncontrol-license-check.php` | Online licence check (cron). |
| `fncontrol-housekeeping.php` | Retention (cron); `--webhooks` retries; `--check-files` read-only file check. |
| `fncontrol-backup.php` | Backup (cron); `--verify <file>`. |
| `fncontrol-backup-key.php` | Create the backup key pair (on an admin computer). |
| `fncontrol-backup-decrypt.php` | Decrypt a backup (on the computer with the private key). |
| `fncontrol-restore.php` | Verify or restore a backup. |
| `fncontrol-2fa-reset.php` | Reset a user's two-step verification. |
| `fncontrol-protect-user.php` | List, add or remove protected accounts. |
| `fncontrol-verify-customers.php` | Background customer verification. |
| `fncontrol-country-check.php` | Report customers with an unrecognised country. |

The supplier-side tools (`fncontrol-build-update.php`, `fncontrol-update-sign.php`) are not needed on a customer
server.
