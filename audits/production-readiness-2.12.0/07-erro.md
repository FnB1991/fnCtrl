# 07 — Errors and logging

Audited build `1382fd7` (2.12.0) on the harness. Production logs and production php.ini were NOT accessed.

Evidence: `evidence/07-db-down.txt`, `evidence/07-log-content.txt`, `evidence/07-partial-write.txt`, `evidence/07-08-test-suite.txt`.

## 7.1 Errors on screen in production mode

| Check | Result | Status | Reference |
|---|---|---|---|
| `display_errors` default | Forced to `0` and `log_errors` to `1` at bootstrap, independent of php.ini. | VERIFIED (code + harness) | `app/core/bootstrap.php:8-9`; `public/image.php:7`, `public/health.php:9` repeat it for entry points that skip bootstrap |
| Debug switch | `config.php` `app.debug = true` turns `display_errors` back on. Not set in the harness; production value NOT VERIFIED. | VERIFIED (code) / NOT VERIFIED (prod) | `app/core/bootstrap.php:80-82`; `00-base.txt` debug flag table |
| Uncaught exception / fatal | Global handler → plain `503 "fnCtrl is temporarily unavailable…"`, output buffers discarded, details only in the log. | VERIFIED (live, DB stopped) | `app/core/error_handling.php:16-49, 55-66`; `07-db-down.txt` (dashboard, login, loading-data, pod, POST login all 503 generic text) |
| Internal error inside an action | User sees "could not … (reference xxxxxxxxxxxx)"; full class/message/file:line goes to the log under the same reference. Domain `RuntimeException` text (translated) is shown as-is. | VERIFIED (live) | `app/core/helpers.php:340-347`; `07-partial-write.txt` (ref `e2988940e0b0`, log line `PDOException … audit fault injection @ helpers.php:841`) |
| `zend.exception_ignore_args` | On in harness (arguments not in traces). Production NOT VERIFIED. | VERIFIED (harness) | `00-base.txt` |
| Health endpoint during outage | `{"status":"unavailable"}` 503, no detail. | VERIFIED | `07-db-down.txt` |
| **ERR-01 LOW** API during DB outage | `/api/v1/ping` answers `503 not_installed: "The integration API needs database update 030…"` — wrong diagnosis: `api_ready()` returns false when the DB is unreachable. Misleads integrators/operators, no data leak. | VERIFIED | `app/core/api.php:287-289`; `07-db-down.txt` |

## 7.2 What is logged

Destinations: PHP `error_log()` → PHP-FPM stderr → nginx `error.log` (harness); nginx `access.log`; DB tables `history`
(append-only, triggers `history_no_update`/`history_no_delete`), `login_attempts`, `api_requests`, `webhook_deliveries`;
`storage/logs/*.json` (restore/update reports); scrubbed error summary sent to fnAdmin with the licence check.

| Check | Result | Status | Reference |
|---|---|---|---|
| Passwords / tokens / CSRF in server logs after all probes (authz crawl, logins, API calls with bearer tokens) | 0 hits for the audit password, DB password, `fnc_live_`, `_csrf=`, `password=`, `Bearer`, test e-mails. | VERIFIED (harness) | `07-log-content.txt` |
| Exception messages logged | `error_log('[fnControl][ctx] Class: message')` at every catch site (`grep -rn "error_log(" app public`). PDO messages can contain row values (e.g. `Duplicate entry '<value>'`). **LOG-01 INFO**: possible customer data in error log. | VERIFIED (code) | grep list in this audit (`app/core/helpers.php:347`, `app/core/error_handling.php:21`, …) |
| Full exception objects logged (`'…'.$e` = message + stack trace) | `app/views/password.php:26` (`[totp-qr]`), `public/login.php:84` (`[totp-login]`). With `exception_ignore_args=On` traces carry no argument values; if a server has it Off, the TOTP secret/code could appear in the trace. **LOG-02 LOW**. | VERIFIED (code) | lines cited |
| Error summary to fnAdmin | Scrubbed: paths → `<path>`, quoted values → `<value>`, e-mails → `<email>`, ≥5-digit numbers → `<n>`, length-capped. | VERIFIED (code) | `app/core/error_report.php:28-38` |
| Access log | Query strings logged (search terms, SH numbers, POD links `pod.php?sh=…&t=<token>`). Anyone with log access can replay a POD link until it expires. **LOG-03 LOW**. Static assets: `access_log off` (`nginx-example.conf:69`). | VERIFIED (harness) | `07-log-content.txt` |
| IP addresses | Stored in `history.ip_address`, `login_attempts`, `shipment_pod.ip`, `api_requests`. Retention for `history` = forever (append-only). Privacy notice coverage NOT VERIFIED (legal pack is an open owner item D6). INFO. | VERIFIED (schema) | `SHOW COLUMNS FROM history` output above |
| **ERR-02 LOW (bug)** | `PHP Warning: Undefined array key "reason"` when `action=revert` is posted without `reason`: `to_str($_POST['reason'])` without `?? ''`. Request then fails with the domain message; only a log warning. | VERIFIED (live) | `app/actions/shipments.php:43`; `07-log-content.txt` |

## 7.3 DB failure in the middle of a write — half state?

Fault injection on the harness (no code change): a `BEFORE INSERT` trigger on `history` raised SQLSTATE 45000 for one
shipment, so `cancel_shipment()` failed **after** its `UPDATE shipments` and **during** the `add_history()` insert.

- Before: `NL2612-0003 Printed NULL NULL`, 2 history rows.
- POST cancel → 302, page shows "could not …" with reference.
- After: `NL2612-0003 Printed NULL NULL`, 2 history rows → **the UPDATE was rolled back. No half state.** VERIFIED (`07-partial-write.txt`).
- Control run on `NL2612-0004` (trigger creation failed on the first attempt): normal cancel wrote both rows. This is
  the reason NL2612-0004 is Cancelled in the harness.

Why it holds (code): every shipment state change runs inside `shipment_write_locked()` (`app/core/shipments.php:405-425`:
named lock + `beginTransaction` + `commit`/`rollBack`): create/correct `:471`, mark loaded `:961`, revert `:1112`,
cancel `:1140`, POD `app/core/pod.php:161`, file commit `app/core/shipment_files.php:177`, API cancel `app/core/api.php:707`.
Scanning uses its own transactions (`app/core/scanning.php:71,156,231`). Webhooks are emitted after commit
(`shipments.php:1129-1131, 1155-1157`).

Not transactional by nature (NOT a DB rollback):
- **TX-01 LOW** Files vs DB: loading photos / POD signature files are written to disk before the DB commit; on DB
  failure the file stays as an orphan. The code accounts for it (orphan sweep / quarantine, `app/core/shipment_files.php:381`).
  Not exercised live.
- Webhook delivery after commit can fail independently; it is queued in `webhook_deliveries` with retries (code reading only).
- DDL in migrations auto-commits in MariaDB; a migration that fails half way leaves partial DDL (see `08-deploy.md`).

Test suite (`07-08-test-suite.txt`): `lint 368/368 ok`, `tests 200/200 ok` with MariaDB 10.11 integration tests
required (`FN_REQUIRE_TOOLS=mariadb`). The PHPStan step of the runner failed only because the harness symlink to
`phpstan.phar` had no exec bit; PHPStan level max was run separately and is clean (`02c-phpstan-max.txt`).

## 7.4 Findings

| ID | Severity | Finding |
|---|---|---|
| ERR-01 | LOW | API reports "needs database update 030" when the DB is down (`app/core/api.php:287-289`). |
| ERR-02 | LOW | Undefined array key `reason` warning (`app/actions/shipments.php:43`). |
| LOG-02 | LOW | Full exception incl. stack trace logged in TOTP paths (`app/views/password.php:26`, `public/login.php:84`). |
| LOG-03 | LOW | POD tokens and search terms in nginx access log. |
| TX-01 | LOW | File writes are outside the DB transaction (orphans possible, sweep exists). |
| LOG-01 | INFO | DB error messages may contain row values in the error log. |

Every "OK" above is challenged in `10-refutacao.md` (section 7).
