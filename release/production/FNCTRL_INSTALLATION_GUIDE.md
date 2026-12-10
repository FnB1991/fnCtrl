# fnCtrl — installation guide

This guide takes a company from "we bought fnCtrl" to a running, licensed installation. It explains what to prepare,
the order of the work, the configuration and the licence activation. The exact shell commands are in `INSTALL.md`;
this guide refers to its sections instead of repeating them.

It applies to the release in the `VERSION` file. The procedure was rehearsed end to end on a clean Ubuntu server with
Nginx, PHP-FPM 8.3 and MariaDB 10.11 for the 2.11.1 product validation; every manual step that was needed there is
written down below.

## 1. What fnCtrl is, and what it needs

fnCtrl is a self-hosted web application for warehouse outbound operations: CMR consignment notes, pallet labels with
signed QR codes, loading control with scanning, proof of delivery and an integration API. One installation serves one
company (single tenant), on its own domain, with its own database.

| Item | Requirement | Notes |
|---|---|---|
| Server | Linux VPS or dedicated server, 2 vCPU, 4 GB RAM, 40 GB+ SSD | Enough for a warehouse with up to about 10 users. Hosting panels such as CloudPanel work. |
| PHP | 8.3 or newer with `pdo_mysql`, `sodium`, `mbstring`, `gd`, `zlib`, `json`, `posix`, `zip`, `fileinfo` | Production installations run 8.3 and 8.5. |
| Database | MariaDB 11.8 or 10.11 LTS | MySQL is not supported. |
| Web server | Nginx (example in `nginx-example.conf`) or Apache, with PHP-FPM | Document root = `public/`. |
| Domain and TLS | A domain or subdomain with a valid HTTPS certificate | Required: users cannot sign in over HTTP. The licence is bound to this domain. |
| Outbound HTTPS | `licence.fnsolutions.online` | Licence check every minute. Optional: your SMTP server, your webhook receiver, OpenStreetMap Nominatim and EU VIES (customer verification). |
| Scheduled jobs | cron for the site user | Two jobs are required (§ 6). |
| Devices | Any current browser. Phones or rugged handhelds with a camera for scanning, or a keyboard-wedge barcode scanner. | Label printer for pallet labels, A4 printer for CMRs. |

Hardware scanners and label printers are used through the browser (camera or keyboard input, and the browser print
dialog). No driver or plug-in is installed by fnCtrl.

## 2. What you receive from the supplier

| Item | Purpose |
|---|---|
| Release ZIP `fnctrl-<version>-full.zip` and its SHA-256 checksum | The application files. Check the checksum before you extract it: `sha256sum fnctrl-<version>-full.zip`. |
| Licence file (after § 7) | A signed text that unlocks the plan, the modules and the number of users. |
| Signed update packages (later) | Delivered through the Licence/Updates screens or as files. See `FNCTRL_UPGRADE_AND_ROLLBACK_GUIDE.md`. |
| Support contact | Shown on the Licence page once a licence is installed. |

Without a licence fnCtrl runs as a **3-day trial** with every module and at most 3 users. After the trial it becomes
read-only until a licence is installed. Nothing is deleted.

## 3. Decisions to make before you start

Write these down; the installer asks for them and some cannot be changed later without support.

| Decision | Example | Can it change later? |
|---|---|---|
| Domain (base URL) | `https://cmr.example.com` | Only with a new licence (the licence is bound to the domain). |
| Database name, user and password | `fncontrol` / `fncontrol` / long random | Yes, by editing `config.php`. |
| Operating time zone | `Europe/Amsterdam` | Yes (`config.php`). |
| First administrator login and name | `jdoe` / `Jane Doe` | Name yes; logins are never reused. |
| SH reference format (prefix, year/month, counter) | `AW2612-0001` | In General Settings › Reference format, before the first shipment. |
| Who receives the backup private key | IT manager, offline | The private key never goes on the server. |

## 4. Installation steps

| Step | What | Where |
|---|---|---|
| 1 | Create a dedicated site user (not root) and the HTTPS site in your panel or web server. | Your hosting panel. |
| 2 | Create the database and a database user with rights on that database only. | `INSTALL.md` § 2 |
| 3 | Upload and extract the release ZIP into the site folder. | `INSTALL.md` § 3 |
| 4 | Set the permissions so the web server can enter the site folder and read `public/`, while `storage/` stays private. | `INSTALL.md` § 4 |
| 5 | Run the installer check, then the installer, as the site user. Save the temporary admin password it prints once. | `INSTALL.md` § 5 |
| 6 | Point the web server's document root to `public/` and reload it. | `INSTALL.md` § 6, `nginx-example.conf` |
| 7 | Install the cron jobs that the installer printed. | `INSTALL.md` § 7 and § 6 below |
| 8 | Verify the installation. | `INSTALL.md` § 8 |
| 9 | Sign in, change the password, set up two-step verification and finish the setup wizard. | `FNCTRL_FIRST_RUN_CHECKLIST.md` |
| 10 | Activate the licence. | § 7 below |

Manual interventions found in the clean-installation rehearsal, all now documented in `INSTALL.md`:

- The web server returned **404 for every page** until the site folder was made traversable (`751`) and `public/`
  readable (`755`/`644`). Check with `sudo -u www-data ls <site>/public` (use your web server's user).
- `storage/backups` does not exist before the installer runs; set its permissions after installing, not before.
- `--check` must be given the same options as the installation; without them it reports the missing answers.

The installer refuses to run as root, refuses a database that already has tables, never accepts the database
password as a command-line option, and writes `config.php` last. A failed run leaves no half-configured system: fix
the reported problem, empty the database and run it again.

## 5. Configuration reference

### 5.1 `config.php` (written by the installer, outside `public/`)

| Key | Meaning | Default |
|---|---|---|
| `db.host`, `db.port`, `db.name`, `db.user`, `db.pass`, `db.charset` | Database connection. | `127.0.0.1`, `3306`, —, —, —, `utf8mb4` |
| `app.base_url` | Canonical HTTPS address, used in links, e-mails, QR codes and the licence binding. | from the installer |
| `app.timezone` | Operating time zone. Timestamps are stored in UTC and shown in this zone. | `Europe/Amsterdam` |
| `app.installed` | Set by the installer. | `true` |
| `app.app_secret` | Optional. Signing secret for pallet-label QR tokens (at least 32 characters). When absent, one is generated and kept in the database. | generated |
| `app.debug` | Shows PHP errors in the page. Only while diagnosing; never in daily use. | absent (off) |
| `app.admin_2fa_fail_open` | Emergency only: lets admins sign in without 2FA while the server cannot read its 2FA key. Remove it again. | absent (off) |
| `csp_enforce` | `false` switches the Content-Security-Policy to report-only, for diagnosis. | `true` |
| `updates.public_key` | Optional extra update-signing key. The supplier's key is built in. | absent |

Keep `config.php` at mode `0640`, owned by the site user. It holds the database password.

### 5.2 Settings in the application (General Settings, Admin)

| Tab | Main settings |
|---|---|
| Company | Sender (box 1 of the CMR), place of issue, logo, default goods description. |
| Reference format | SH prefix and counter format, reference (CRN/PO) patterns. |
| System | Session idle minutes (5–480, default 60) and maximum hours (1–24, default 12), "Behind Cloudflare", trusted proxies, overdue days, reprint window, backup public key and retention, loading photos and proof of delivery switches, data protection authority shown on the privacy page. |
| Licence | Installation code, domain, licence state, install a licence, supplier contact. |
| Email | SMTP server, port, encryption, sender, and the features that use e-mail (password reset, invitations, Email CMR). |
| API | Integration API on/off, tokens and scopes, webhook address and secret. |
| Updates | Upload or download a signed update, validate, apply, roll back. |
| Database | Pending migrations, backups. |
| Integrity | Installed files compared with the release baseline; client IP detection. |
| System health | PHP, extensions, database, cron jobs, storage, backups, licence, webhook deliveries, integrity baseline. |

Page setup (CMR and label positions and printers) and Users are separate admin screens. See
`FNCTRL_ADMINISTRATOR_GUIDE.md`.

## 6. Scheduled jobs

| Job | Schedule | Required |
|---|---|---|
| `bin/fncontrol-license-check.php` | every minute | Yes |
| `bin/fncontrol-housekeeping.php` | daily (03:17) | Yes |
| `bin/fncontrol-backup.php` | daily (02:40) | Strongly recommended (see `FNCTRL_BACKUP_RESTORE_GUIDE.md`) |
| `bin/fncontrol-housekeeping.php --webhooks` | every 5 minutes | Only when a webhook address is set |

Since 2.11.2 the installer prints all four lines. Run them as the site user. System health shows when each job last
ran; exit codes are listed in `INSTALL.md` § 7.

## 7. Licence activation

1. Sign in as an administrator and open General Settings › **Licence**.
2. Copy the **installation code** (`FNC-XXXX-XXXX-XXXX-XXXX`) and the domain shown there.
3. Send both to your supplier with the company name, VAT number, plan (`CMR` or `CMR + labels`), modules
   (`dock` loading control, `verification` customer verification, `analytics` reports, `pod` proof of delivery,
   `api` integration API) and the number of users.
4. The supplier sends a licence text. Open **Install a licence**, paste the text and save.
5. The page shows the licence number, plan, modules, user limit, expiry date and the supplier's contact. The online
   check confirms it within a minute (the cron job), or press **Check now**.

The licence is refused, with a clear message, when the text was changed, when it was issued for another domain, or
when it was issued for another installation code. A licence check result is cached; see `INSTALL.md` § 9 for what
happens when the licence server cannot be reached (warning after 3 days, block after 7 days, automatic recovery).

| Licence state | Effect |
|---|---|
| Trial (no licence, first 3 days) | Everything, 3 users. |
| Licensed | Plan, modules and user limit of the licence. |
| Expiring (30 days before the end date) | Warning to administrators. |
| Grace (14 days after the end date) | Warning; everything still works. |
| Read-only (after grace or after the trial) | Viewing, searching, reprinting and exporting work; nothing can be created, changed or scanned. The REST API refuses writes (403 `licence_read_only`). |
| Blocked (licence revoked, suspended or unconfirmed for more than 7 days) | Only the licence page is available to administrators. The REST API answers 403 `licence_blocked`. |

## 8. Troubleshooting

`INSTALL.md` § 9 lists the common errors (missing `config.php`, extension missing, database not empty, TOTP key
missing, licence server not reachable). Additional cases from the rehearsal:

| Symptom | Cause and fix |
|---|---|
| Every page returns 404 from Nginx | The web server user cannot enter the site folder. Apply `INSTALL.md` § 4. |
| After signing in you are sent back to the login page | The site is served over HTTP or behind a proxy that does not pass HTTPS. Use HTTPS end to end, or list the proxy in trusted proxies. |
| "Licence: issued for another domain" | `app.base_url` in `config.php` differs from the domain in the licence. Use the domain the licence was issued for, or ask the supplier for a new licence. |
| The API answers 403 `licence_blocked` | The licence is blocked. Fix the licence first (Licence page). |
| System health shows "No integrity baseline" | An installation made before 2.11.2 has no baseline until its first signed update. Nothing is wrong; the next update writes it. |
