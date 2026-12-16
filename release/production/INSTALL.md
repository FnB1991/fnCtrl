# fnCtrl — fresh installation

Applies to the current release (the version is in the `VERSION` file of the package; 2.13.1 at the time of writing).

This document is for a **new** installation only. To update an installation that already runs fnControl, use
`UPGRADE.md`. The installer refuses to run over an existing installation (it stops if `config.php` exists or if the
database already has tables), so a mistake here cannot overwrite live data.

Read `SECURITY.md` for the configuration checklist and the known risks.

## 1. Requirements

| Item | Requirement |
|---|---|
| PHP | 8.3 or newer (installer minimum: 8.3.0) |
| PHP extensions | `pdo_mysql`, `sodium`, `mbstring`, `gd`, `zlib`, `json`, `posix`, `zip`, `fileinfo` |
| Database | **MariaDB 11.8** (the version CI tests) or **MariaDB 10.11 LTS** (used for the 2.11.1 clean-installation validation). MySQL is not supported: the migrations use MariaDB-only syntax. |
| Shared database server | Several installations may share one MariaDB server, each with its own database: since 2.6.0 their write locks carry the database name and do not block each other. |
| Web server | Nginx (or Apache) with PHP-FPM. The document root must be the project's `public/` folder. See `nginx-example.conf`. |
| TLS | HTTPS only. Users log in with passwords and TOTP codes; the session cookie is `Secure`. |
| Outbound network | HTTPS to `licence.fnsolutions.online` (licence check, every minute). See `SECURITY.md`. |
| Operating system user | A dedicated site user (not root, not the web server user). The installer refuses to run as root. The web server user must be able to enter the site folder and read `public/` (see §4). |

Check PHP's extensions before you begin:

    php -m | grep -Ei 'pdo_mysql|sodium|mbstring|gd|zlib|json|posix|zip|fileinfo'

## 2. Create the database

Run this as a database administrator. Choose your own names and a long random password. Do not commit the password
to any file.

    CREATE DATABASE fncontrol CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER 'fncontrol'@'localhost' IDENTIFIED BY '<long random password>';
    GRANT ALL PRIVILEGES ON fncontrol.* TO 'fncontrol'@'localhost';
    FLUSH PRIVILEGES;

The grant needs the TRIGGER privilege, which `ALL PRIVILEGES` includes. The schema creates triggers.

Make sure the database server runs with `sql_mode` that does not include `ORACLE` or `MSSQL`; the migration runner
refuses those modes.

## 3. Put the files on the server

Upload the release ZIP and extract it into the site folder, for example `/home/<site-user>/htdocs/<site>/`.
The folder should look like this:

    <site>/
      app/  bin/  data/  lang/  sql/  public/  storage/  docs/
      composer.json  config.sample.php  VERSION  README.md  CHANGELOG.md  LICENSES.md
      release/production/ (this documentation)

There is no `config.php` in the package. The installer writes it. The package contains no secrets and no database
dumps. It does contain the automated tests (`tests/`) and the developer configuration files (`.github/`, `.semgrep/`,
`phpstan.neon`, …): they are outside the document root, are never executed by the web server, and are kept so that
every installation has exactly the files that signed updates compare against.

## 4. Permissions

Run these as root, replacing the names. `<php-user>` is the user PHP-FPM runs as (for CloudPanel it is the site user).
The model: everything belongs to the site user and is private to it, except `public/`, which the web server must read
to serve the CSS, JavaScript and images, and the site folder itself, which the web server may enter but not list.

    SITE=/home/<site-user>/htdocs/<site>
    chown -R <site-user>:<site-user> "$SITE"
    find "$SITE" -type d -exec chmod 750 {} \;
    find "$SITE" -type f -exec chmod 640 {} \;
    find "$SITE/public" -type d -exec chmod 755 {} \;
    find "$SITE/public" -type f -exec chmod 644 {} \;
    chmod 751 "$SITE"                      # the web server may enter, not list
    chmod 700 "$SITE/storage/secrets"

Every folder above the site folder must also let the web server user enter (`x` for others), for example
`chmod 751 /home/<site-user> /home/<site-user>/htdocs`. CloudPanel sets this up for its sites; on a plain server the
home folder is often `750`, and Nginx then answers **404 for every page** (it cannot see `public/`). Check with
`sudo -u www-data ls <site>/public` (use your web server user): it must list the files.

`storage/` must be writable by the PHP user and must **not** be inside the document root. The installer creates
`storage/backups` and the other runtime folders, and the TOTP key `storage/secrets/totp.key` with mode 0600.

## 5. Run the installer (command line, as the site user)

First the checks only. This changes nothing. Give the same options as for the installation (below); without them
`--check` also reports the missing answers (database name, user, address, admin) as failed:

    cd /home/<site-user>/htdocs/<site>
    sudo -u <site-user> -H env FNCONTROL_DB_PASS='<database password>' php bin/fncontrol-install.php --check \
      --db-host=127.0.0.1 --db-port=3306 --db-name=fncontrol --db-user=fncontrol \
      --base-url=https://<your-domain> --admin-login=<admin-login> --admin-name="<Admin Name>" --admin-email=<admin@your-company.com>

Then the installation. Without options it asks everything:

    sudo -u <site-user> -H php bin/fncontrol-install.php

Non-interactive form (the database password is read from the environment, never from the command line):

    export FNCONTROL_DB_PASS='<database password>'
    sudo -u <site-user> -H env FNCONTROL_DB_PASS="$FNCONTROL_DB_PASS" php bin/fncontrol-install.php \
      --lang=en --db-host=127.0.0.1 --db-port=3306 --db-name=fncontrol --db-user=fncontrol \
      --base-url=https://<your-domain> --timezone=Europe/Amsterdam \
      --admin-login=<admin-login> --admin-name="<Admin Name>" --admin-email=<admin@your-company.com> --yes
    unset FNCONTROL_DB_PASS

Do **not** add `--demo` in production. It loads sample shipments.

Answers file (2.4.0, used by the fnCtrl Installer panel): every answer, including the database and admin passwords,
can come from a JSON file that belongs to the site user and has mode 0600. The installer deletes it as soon as it has
read it. `--json` prints machine-readable progress instead of text.

    sudo -u <site-user> -H php bin/fncontrol-install.php --answers=/home/<site-user>/answers.json --json

The format is described at `install_read_answers()` in `app/core/install.php`. A password chosen this way is never
printed. The panel normally does all of this for you, including the CloudPanel site, database, SSL and cron jobs.

The installer runs in this order: checks, storage folders, `schema.sql`, migrations 001 to 009 recorded as applied,
CMR field positions, migrations 010 and later, settings, the first admin account, the TOTP key, and finally
`config.php`. `config.php` is written last, so a failed run never leaves a half-configured system.

At the end it prints the first admin's **temporary password** once. Save it in your password manager. The first
login forces a password change, and admins must set up two-step verification (TOTP) before they can use the system.

## 6. Web server

Use `release/production/nginx-example.conf` as the starting point. Key points:
- `root` points to `<site>/public`, not to `<site>`.
- HTTPS only, with a redirect from port 80.
- `Strict-Transport-Security` is sent by the HTTPS vhost only.
- Deny direct access to `*.env`, `*.sql`, `*.log`, `*.md`, `*.csv`, `*.zip`, and to dot-files.
- No caching of `index.php`, `login.php`, PDF endpoints, or authenticated pages.

Reload the web server after changes.

## 7. Scheduled jobs (cron, as the site user)

    # Privacy housekeeping: login attempts and expired trusted-device cookies after 30 days. History IPs are
    # stored truncated at write time (since 1.7.1) rather than scrubbed later, so there is nothing for this job
    # to do to the history table itself.
    17 3 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-housekeeping.php >/dev/null 2>&1
    # Online licence check (required). Runs every minute; since 2.12.1 it waits a fixed 0-44 s per installation
    # first (run it by hand with --no-delay, or from a terminal, to skip the wait).
    # The offset comes from the installation path, so it spreads the load but is not unique: with more than about
    # 45 installations on one server, some share the same second. That is expected and harmless.
    * * * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-license-check.php >/dev/null 2>&1

    # Optional (2.3.0): daily fnCtrl database backup in storage/backups, encrypted when a backup public key is set
    # and pruned after the retention (shipment files archives: 14 days, the newest always kept; 2.10.1). Hosting
    # panel backups remain the main copy.
    40 2 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-backup.php >/dev/null 2>&1
    # Optional (2.8.0), when a webhook address is set (General Settings › API): webhook deliveries waiting for a retry.
    # Without it a retry waits for the daily housekeeping run or for the next page request.
    */5 * * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-housekeeping.php --webhooks >/dev/null 2>&1

Install the first two. Since 2.11.2 the installer prints all four lines at the end. Without the licence check, the installation's licence state is not refreshed (and every page
then checks the licence server itself). General Settings → System health shows when each job last ran. Uptime
monitors can call `https://<site>/health.php`.

Exit codes of the scheduled jobs (2.10.1), for cron monitoring:

| Code | Meaning |
|---|---|
| 0 | Done. |
| 1 | Error (reason on stderr). |
| 2 | Backup only: the database dump was saved, the shipment files archive was not (reason on stderr). |
| 3 | `config.php` is missing: nothing ran. |
| 4 | Skipped because maintenance mode is on (an update is running); the reason is on stderr. |

During maintenance the backup and the licence check keep running (the backup then leaves retention for the next run).
Housekeeping does nothing during maintenance (no purges, no orphan sweep, no webhook delivery) and exits 4; only the
read-only `--check-files` still runs. Other command-line tools exit 4 during maintenance, except the admin recovery
tools `fncontrol-2fa-reset.php` and `fncontrol-protect-user.php`.

### Registration with the supplier (2.13.0)

Until a licence is installed, the licence-check cron registers the installation with the supplier's licence server
every minute (`https://licence.fnsolutions.online/api/register.php`, HTTPS outbound). It sends the installation code,
the installation's public key, the domain of the base URL, the fnCtrl/PHP/database versions, the number of active
users, the company name and the first administrator's e-mail address; never shipments, customers, addresses or user
names. When the supplier approves the installation, its licence is installed automatically within about a minute.
Without contact nothing is blocked: the local trial runs and the request is repeated. The Licence page shows the state
("Waiting for approval", "Approved", "Blocked") and the last error. A licence file can still be installed by hand.

## 8. Verify the installation

1. `php bin/fncontrol-install.php --check` with the same options reports the PHP and storage items OK (after the
   installation it also reports "config.php exists", which is expected).
2. Open `https://<your-domain>/`. You are redirected to the login page with a valid certificate and no PHP error text.
3. Log in as the admin with the temporary password. You are asked to change it.
4. Set up two-step verification (TOTP) when asked.
5. Open the licence page (route `license`). It should show an active licence, or a clear state if the licence is trial or not included.
6. Open the update-database page (route `update-database`). It should show "no pending migrations".
7. Check the response headers (for example with `curl -sI https://<your-domain>/login.php`): `Content-Security-Policy`,
   `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, and `Strict-Transport-Security` (from Nginx).
8. Create one test shipment, print its CMR, and delete it only if your process allows deletion. (Shipments are
   cancelled, not deleted, in normal use.)
9. Confirm `storage/secrets/totp.key` exists with mode 0600, and back it up separately (see `SECURITY.md`).
10. Open Settings → Appearance and switch between Light, Dark, and Automatic. The choice is stored in the browser
    (`localStorage`, key `fnctrl-theme`), not in the database, so this step only confirms the UI responds — it does
    not need to be repeated per account.

## 9. Troubleshooting

| Symptom | Cause and fix |
|---|---|
| "fnControl is not configured" (503) | `config.php` is missing. Run the installer again on a fresh database, or restore `config.php` from backup. |
| Installer says "database already has tables" | You are pointing at an existing database. Use a new database name, or follow `UPGRADE.md`. |
| Installer says an extension is missing | Install the PHP package (for Debian/Ubuntu, `php8.3-zip`, `php8.3-gd`, and so on) and check with `php -m`. |
| "Database update already running in another session" | Another migration run is active. Wait and retry. If no run is active, the lock is held by a dead connection and will clear when MariaDB closes it. |
| TOTP error "key missing" | `storage/secrets/totp.key` is gone but 2FA secrets exist. Restore the key from backup. Do not create a new key. |
| Blank page or 500 | Read the PHP error log (`display_errors` is off in production by design). |
| Licence blocks the system | Check outbound HTTPS to `licence.fnsolutions.online` and the cron job. Contact the supplier. |

### Licence server not reachable (offline period)

The installation confirms its licence online. When no valid answer arrives:

| Days without a valid answer | What happens |
|---|---|
| 0–3 | Nothing visible; the last good answer is used. The licence check keeps trying every minute. |
| 3 | Administrators see a warning banner. Since 2.11.0, when e-mail is set up (General Settings › Email), every active administrator with an e-mail address gets one e-mail. |
| 6 | Since 2.11.0, a second and last e-mail to the same administrators. |
| 7 | The installation becomes read-only (licence block) until the licence server answers again; administrators can still open the licence page. |

What to do during an offline period:

1. Open General Settings › System health: the licence-check cron job must have run in the last minutes.
2. From the server, as the site user, run `php bin/fncontrol-license-check.php`. It prints `ok:active` when the
   connection works, or `error:<reason>` (`connection` = no network path; `http-<code>` = the server answered with an
   error; anything else = the answer was not valid, for example a wrong server clock).
3. Check outbound HTTPS to `licence.fnsolutions.online` (firewall, DNS, proxy) and the server clock (answers more than
   10 minutes off are refused).
4. If the connection cannot be restored before day 7, contact the supplier. As soon as one valid answer arrives, the
   warning and the block end by themselves; no restart is needed.

## 10. Server settings for performance

The defaults work for one installation. When several installations share one server, or one installation has many
users working at the same time, check these settings. The values are a starting point for a server with 4 vCPU and
8 GB RAM; measure before and after a change.

| Setting | Where | Recommended | Why |
|---|---|---|---|
| `opcache.enable` | PHP-FPM | `1` (also shown on General Settings › Integrity) | Without OPcache every request compiles all PHP files again. |
| `opcache.memory_consumption` | PHP-FPM | `128` for up to about 25 installations, `256` above that | Room for the compiled code of every installation on the server. Each installation is a separate copy of the code and takes about 4 MB; when the memory is full, PHP stops caching new files and those requests become much slower. |
| `max_connections` | MariaDB | more than the sum of `pm.max_children` of all sites, plus 20 | Every busy PHP worker holds one database connection. The default `151` is reached at about 30 installations with 5 workers each; above it, requests fail with "Too many connections". |
| `table_definition_cache` | MariaDB | `2000` | The default `400` is less than the tables of about 13 installations (about 30 tables each); above that the server keeps reopening table definitions. |
| `table_open_cache` | MariaDB | `4000` | Same reason, for open tables. |
| `innodb_buffer_pool_size` | MariaDB | 25–40 % of RAM on a shared server (for example `2G` with 8 GB) | The default `128M` keeps only the most recent data of a few installations in memory. |
| `innodb_flush_log_at_trx_commit` | MariaDB | `1` (default) — **do not change** | A lower value is faster but can lose the last second of scans and loadings if the server stops. |
| `pm` | PHP-FPM pool of each site | `ondemand` | Idle sites use no PHP worker. |
| `pm.max_children` | PHP-FPM pool of each site | `5`–`8` | Limits what one installation can take from the others, for example when many users sign in at the start of a shift (each sign-in hashes the password with Argon2id, which takes memory and CPU by design). |

Since 2.12.1 the application keeps two small cache files per installation in `storage/cache/` (database column checks
and the Dashboard's 90-day rankings, at most 5 minutes old). The folder is created when needed, is never part of a
backup, and can be deleted at any time.

Since 2.12.1 the licence-check job (section 7) waits a fixed 0–44 seconds before it starts. The wait is derived from
the installation folder, so installations on one server no longer all start in the same second of every minute. Keep
the cron line at `* * * * *`; do not add your own delay.
