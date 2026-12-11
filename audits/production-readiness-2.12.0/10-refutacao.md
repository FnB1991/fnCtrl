# 10 — Refutation of every "OK"

Rule applied: for each item marked OK/VERIFIED in files 00–09, write the attack or failure scenario that would break
it, then say what was done to try it. Result values:

- **HOLDS** — the scenario was tried (live or by reading the exact code path) and failed.
- **HOLDS (cond.)** — holds on the harness/code, but depends on a production setting that was NOT VERIFIED; the condition goes to the verdict.
- **DOWNGRADED** — the scenario succeeds fully or partly; new rating given.

Extra evidence produced for this item: `evidence/10-refutation-probes.txt`, `evidence/10-gitleaks-all-branches.txt`.

## 0/1 — Base

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R0.1 | Full ZIP = `git archive 1382fd7` (`00-base.txt`) | A different file is signed in fnAdmin than the one audited (stale download, older build in the same folder). | SHA256SUMS checked (`08-packages.txt`). The signing step is outside this audit. | HOLDS (cond.): Felipe compares the SHA-256 of the file he signs with `SHA256SUMS.txt`. |
| R0.2 | `display_errors=0` forced at bootstrap | (a) `app.debug=true` left in prod `config.php`; (b) an entry script that skips bootstrap; (c) a parse error in `config.php` before `ini_set` runs → php.ini decides. | (b) all 9 `public/*.php` load bootstrap or set `display_errors` themselves (grep count ≥1 each, `10-refutation-probes.txt` R-4); (a)(c) need prod config / php.ini. | HOLDS (cond.): prod `config.php` has no `app.debug`, prod php.ini `display_errors=Off`. |

## 2 — Tools

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R2.1 | PHPStan level max: 0 errors | Errors hidden by a baseline or ignores. | `phpstan.neon:5` level 10, no baseline; 1 `ignoreErrors` (false positive, `app/core/sql_statements.php`), 1 inline `@phpstan-ignore` (`app/core/totp.php:149`); `app/Lib` excluded. PHPStan proves types, not security. | HOLDS (limited meaning: type safety only; bundled libs excluded). |
| R2.2 | semgrep: 0 security findings in app code | Rule set too small to find anything. | Registry rulesets (p/php, p/owasp-top-ten) were **blocked** (403); only 3 repo rules + custom rules ran. | **DOWNGRADED** to *weak evidence*: "no semgrep findings" carries little weight; manual review (05) is the real basis. |
| R2.3 | gitleaks: no real secret in history | Secrets only on non-main branches; scanner allow-list hides a real secret. | Re-ran over all 43 remote heads (`git log --remotes`) with repo config and with default rules without allow-list: 0 / 10, all 10 = the test fixture `Integration-Test-Pass-1` in `tests/*mariadb*_test.php` (`10-gitleaks-all-branches.txt`). | HOLDS. Deleted branches / forks / other repos (fnAdmin, installer) not scanned. |
| R2.4 | No eval/unserialize/extract/preg /e; variable includes allow-listed | Language code from cookie/session reaches `require`. | `lang/<x>.php` only after allow-list en/pt/nl (`app/core/helpers.php:312-330`, `app/core/lang_links.php:14-20`); route include only for known routes (`app/core/routes.php:72-90`). | HOLDS. |
| R2.5 | composer/npm audit clean | Runtime third-party code not covered by either tool. | True: FPDF, PHP QR Code, jsQR are vendored, not in Composer/npm → covered in 09 only. | HOLDS for what the tools cover; bundled libs handled in R9.2. |

## 3 — Authorization

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R3.1 | All 115 route/action probes enforced server-side | Route-name confusion: case, array, null byte, trailing slash, leading space; HTTP method confusion (HEAD/PUT). | `p=USERS`, `Users`, `users%00`, `users/`, `%20users` → 404; `p[]=users` → 200 but renders the default dashboard (title "Warehouse overview"), not users; HEAD/PUT `p=users` as viewer → 403 (`10-refutation-probes.txt` R-2, R-3). | HOLDS. |
| R3.2 | No front-end-only hiding | A capability hidden in the UI but accepted when posted directly ("Loaded by"/responsible user picker). | `resolve_shipment_responsible()` (`app/core/helpers.php:74-90`) ignores the requested user without the permission — code only, not posted live. | HOLDS (code), live NOT VERIFIED. |
| R3.3 | Admin boundary holds for a non-admin user manager | Self-elevation, granting admin.*, editing an admin, role matrix. | `evidence/03-escalation-probe.txt`: all refused. | HOLDS for the admin boundary — but see A-01 (MEDIUM) for everything below admin; already rated. |
| R3.4 | Null-permission routes checked in page/view | Refactor stops loading the page file → open to every user. | Single layer confirmed (`app/core/routes.php:18,19,38,44,45`). | Kept at LOW (already rated). |
| R3.5 | API token isolation (`shipments:own`) | Token B reads/cancels A's order by id/SH; read-all token writes. | Live: B → 404, read-all can read not cancel (`03-api-token-isolation.txt`). Revoked/expired-token refusal not re-probed (raw tokens not kept). | HOLDS; revoked/expired token refusal NOT VERIFIED live. |
| R3.6 | POD link needs HMAC token | Token guessing / reuse after delivery. | `app/core/pod.php:59-66` HMAC with `pod_secret()`; rate limit `pod_rate_limited` (`:50`). Token is stable per SH and appears in access logs (LOG-03). | HOLDS (crypto); exposure through logs already rated LOW. |
| R3.7 | Licence gates (A-03) | — | Not exercised (trial enables all modules). | Stays NOT VERIFIED. |

## 4 — Session

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R4.1 | Strict mode + regenerate at login (no fixation) | Attacker plants an unknown id, or a valid anonymous id, then the victim logs in. | Both live (`04-session-probe.txt`): unknown id refused, valid anonymous id replaced at login. | HOLDS. |
| R4.2 | Logout destroys server session | Replay of the old cookie after logout. | Live → 302 to login. | HOLDS. |
| R4.3 | Cookie `__Host-` Secure HttpOnly | Cookie sent over HTTP / read by JS / set by a sibling subdomain (`*.fnsolutions.online` runs other apps). | `__Host-` prefix forbids `Domain=` and requires Secure → a sibling subdomain cannot overwrite it; HSTS 1 year (`nginx-example.conf:31`). | HOLDS. Cloudflare behaviour NOT VERIFIED. |
| R4.4 | Revocation on deactivation / password change | Stolen session continues after the admin disables the user. | Live (S-10 in 04). Admin sessions exempt from global version revocation (SES-01). | HOLDS (SES-01 LOW stays). |
| R4.5 | Idle timeout | Session kept alive by background polling. | Heartbeat updates `user_sessions.last_seen_at` on GET (seen in 05 GET crawl). Whether automatic polling (dashboard refresh, scan page) counts as activity and defeats the idle limit was **not tested**. | HOLDS for an idle browser; NOT VERIFIED for an open page that polls. |

## 5 — Input and output

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R5.1 | 91 non-literal SQL strings all safe | ORDER BY / column name / LIMIT from request; second-order (stored value used as identifier); emulated prepares. | Each classified (`05-sql-nonliteral.tsv`); `ATTR_EMULATE_PREPARES=false` (`app/core/db.php:34`); `auth.php:330,337` `$where` built from constants. Not fuzzed. | HOLDS (review), fuzzing NOT VERIFIED. |
| R5.2 | XSS: 0 raw payloads in 27 pages | Non-HTML contexts: `href`/`src` with user URLs (`javascript:`), JS strings, unquoted attributes, JSON inserted with innerHTML. | grep of `href/src/action="<?= h(` : only app-built URLs (`app/views/print-docs.php:33,37`, form actions, image.php); JSON consumers use textContent / `fnEscapeHtml`; CSP `script-src 'self'` blocks inline handlers. | HOLDS. |
| R5.3 | Upload type check | Polyglot PNG+PHP named `x.php`. | Live: **accepted, stored as `.png`** (`05-upload-probe.txt`); stored outside docroot, served with stored MIME + nosniff, never included. | HOLDS (file is inert). |
| R5.4 | Upload bound to an existing shipment | Upload for a non-existent SH. | Live: succeeded → INP-01 MEDIUM (already rated). | Already DOWNGRADED in 05 (INP-01). |
| R5.5 | SSRF webhook filter | DNS rebinding between check and connect; redirect to internal host; IPv4-mapped IPv6, NAT64, 6to4, CGNAT, metadata IP. | 18 vectors blocked (`05-ssrf-ip-filter.txt`); connection pinned with `CURLOPT_RESOLVE`, no redirects (`app/core/api.php:1021-1030`). | HOLDS. SMTP host (admin-typed) is an accepted admin capability (INFO). |
| R5.6 | CSRF everywhere | Login CSRF; logout CSRF; JSON POST without form token; SameSite bypass via top-level GET. | Login/logout require token (419 live); central check `public/index.php:36-42`; GET writes nothing (CHECKSUM before/after, `05-get-does-not-write.txt`). | HOLDS. |
| R5.7 | CSV formula guard | Leading TAB/CR/space before `=`. | 8 vectors incl. TAB and CR prefixed (`05-csv-formula.txt`). | HOLDS. |
| R5.8 | Path traversal (image, backup download, shipment files) | `..`, encoded `%2e%2e`, absolute paths, NUL. | `basename()` + strict regex (`public/image.php:11-21`, `app/core/endpoints.php:551-557`); DB paths with `..` refused (`app/core/shipment_files.php:209-211`); HTTP `/%2e%2e/config.php` → 400. | HOLDS. |

## 6 — Exposure

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R6.1 | `config.php`, `storage/`, backups not reachable over HTTP | **Production vhost docroot = app root instead of `public/`** (CloudPanel default site root is `htdocs/<domain>`). Then `storage/backups/*.sql.gz` (customer data) and `storage/logs/*` would be downloadable by URL guessing (backup names are timestamp-based: `cmr-scheduled-YYYYMMDD-HHMMSS`). | Harness only (docroot = public/, 42 paths 404/400/403). The nginx deny list (`nginx-example.conf:36-43`) would still block `.sql`/`.gz`/`.log`/dotfiles **if** the example config is used; CloudPanel generates its own vhost. Prod NOT VERIFIED. Production backups are encrypted (`.fncb`, project note), which limits but does not remove the impact (`.files.tar.gz` / manifest naming). | HOLDS (cond.) → **condition C-1** in the verdict. |
| R6.2 | No directory listing | Listing of `storage/` if docroot is wrong. | Same dependency as R6.1. | HOLDS (cond.) C-1. |
| R6.3 | No hard-coded secrets | Secret in an old commit on a feature branch. | R2.3 (all branches). | HOLDS. |
| R6.4 | No world-writable code | Group-writable code + shared group on CloudPanel. | 569 group-writable files in the harness (archive modes 664/775) — EXP-03 LOW; CloudPanel per-site user/group isolation NOT VERIFIED. | HOLDS for world; group already LOW. |

## 7 — Errors and logs

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R7.1 | DB outage → generic 503, no trace | Outage mid-request after output started (headers already sent). | `fn_unavailable_response` only writes when `!headers_sent()` (`app/core/error_handling.php:26`); otherwise the page is cut — no trace printed because `display_errors=0`. Not provoked live. | HOLDS (code). |
| R7.2 | No passwords/tokens in logs | **User types the password into the login field** (common on shared warehouse terminals). | Live: failed login with `login=Typed-Password-In-Login-9x` → stored in `login_attempts.login` (lower-cased) for 30 days (`app/core/auth.php:344`, purge `app/core/helpers.php:803`) and listed for 15 min on the Users page to every `admin.users` holder (`app/views/users.php:16`) — including the non-admin user manager of A-01 (`10-refutation-probes.txt` R-1). | **DOWNGRADED → LOG-04 LOW**: mistyped passwords are stored and shown. |
| R7.3 | Half state impossible on DB failure | Failure between UPDATE and history INSERT. | Live fault injection: full rollback (`07-partial-write.txt`). Files written before commit can orphan (TX-01). | HOLDS (DB); TX-01 LOW stays. |
| R7.4 | Error summary to fnAdmin scrubbed | Value not quoted (e.g. `Duplicate entry ab@c.de`), short numbers, names. | Scrubber masks quoted values, paths, e-mails, ≥5-digit numbers (`app/core/error_report.php:30-33`); an unquoted name/plate in an exception message would pass. | HOLDS for typical PDO messages; unquoted free text could pass → INFO (part of LOG-01). |

## 8 — Data and deploy

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R8.1 | DB backup before every update | Backup "succeeds" with an empty/partial dump (disk full, mysqldump-less PDO dump interrupted). | Every failure path throws (`app/core/backup.php:397` ff., `err_backup_db`, disk space check); harness backup verified (`--verify` OK) and restored with checksums equal (`08-backup-restore.txt`). | HOLDS on small data; large-data behaviour NOT VERIFIED. |
| R8.2 | Restore works | Encrypted `.fncb` production backup cannot be decrypted (key lost/wrong) → restore impossible exactly when needed. | Not tested (no key pair in harness; private key offline with Felipe). | **Stays NOT VERIFIED → DEP-04 MEDIUM** (already rated). |
| R8.3 | Migration 032 safe | Long write lock on a big `scan_events`. | 200k rows: 0.873 s COPY (`08-migration-032-algorithm.txt`), inside maintenance. | HOLDS. |
| R8.4 | Rollback = files only | Rollback fails half way / takes longer than the maintenance window. | Not run for this package (unsigned). | **Stays NOT VERIFIED → DEP-03 MEDIUM** (already rated). |

## 9 — Dependencies

| # | OK claimed | Attack / failure scenario | Tried | Result |
|---|---|---|---|---|
| R9.1 | Runtimes supported | Prod runs a different (EOL) MariaDB or old PHP patch level. | Prod versions NOT VERIFIED. | HOLDS (cond.) → condition C-3. |
| R9.2 | FPDF CVE-2025-65875 not applicable | App passes user-controlled font file to `AddFont`. | No `AddFont` call outside the library; 1.9 rejects `/` `\` (`app/Lib/FPDF/fpdf.php:455-456`) and loads JSON. | HOLDS. |
| R9.3 | PHP QR Code / jsQR without known CVE | Unknown/unindexed advisory. | OSV API blocked (403); web search only. | **DOWNGRADED to NOT VERIFIED** (DEPS-02/03 LOW). |

## Summary of downgrades from this item

| Item | From | To |
|---|---|---|
| R2.2 semgrep "0 findings" | OK | weak evidence (registry rules unavailable) |
| R7.2 "no credentials in logs" | OK | **LOG-04 LOW** (passwords typed in the login field stored 30 days and shown to user managers) |
| R9.3 bundled JS/QR libs "no CVE" | OK | NOT VERIFIED |
| R3.5 revoked/expired API token, R4.5 idle timeout with polling page | OK | NOT VERIFIED (partial) |

No refutation produced a HIGH or CRITICAL finding.
