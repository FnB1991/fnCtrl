# 05 — Input and output (fnCtrl 2.12.0, commit 1382fd72c8dfc311bce74d32a9eb91291c5484f5)

Scope: app/, public/ (bin/ only where reachable). app/Lib (FPDF, PHP QR Code) and tests/ excluded unless stated.
Every OK below is challenged in 10-refutacao.md.

## 1. SQL

**Does every query use a prepared statement?** No query passes request data as SQL text — VERIFIED by a full token scan
plus manual tracing of each hit. Method: `evidence/sql_concat_scan.php.txt` lists every `->prepare()`, `->query()`,
`->exec()` and `pdo_query()` whose SQL argument is **not one constant string literal** → **94 hits**
(`evidence/05-sql-nonliteral.tsv`), of which 3 are the deliberately vulnerable Semgrep fixture `.semgrep/fnctrl.php`
(not under app/ or public/, not included by any file). The other **91** are listed below, each with the origin of the
concatenated part. Values coming from the request are always bound with `?` in these statements.

| Category | Concatenated part | Origin | Locations (file:line) |
|---|---|---|---|
| A. Column lists / SET lists | `implode(',', $cols)`, `$c.'=?'`, `$set`, `$columns` | constant arrays in code; in app/actions/customers.php:446 the column names are the keys of a server-built diff kept in the session, each accepted only if `db_column_exists('customers',$field)` (regex `[A-Za-z0-9_]+` + information_schema, app/core/helpers.php:25-41) | app/actions/carriers.php:43, :48; app/actions/customers.php:166, :175, :246, :416, :446; app/core/customer_quality.php:562, :659, :782, :949, :1015; app/core/helpers.php:1111; app/core/shipments.php:218, :293, :611, :629, :663, :727, :1001, :1126; app/pages/customers.php:48; app/pages/carriers.php:26; app/views/user-dialog.php:25; app/views/users.php:12; app/views/loading-scan.php:20, :33; app/core/planned_transport.php:74; app/core/shipment_files.php:189; app/core/api.php:640 (clause); app/actions/users.php:160 |
| B. WHERE fragments with placeholders | `$where`, `$sql .= ' AND x=?'`, `IN ($placeholders)`, `$carrierExpr`, `$dateColumn`, `$field`, `$types` | code literals only; `$carrierExpr` = report_carrier_expr() 2 fixed strings (app/core/reports.php:40-45); `$dateColumn`/`$col` = `match` allow-lists (app/views/shipments.php:70-72, app/core/reports.php:24-29); `$field` ternary of 2 literals (app/core/password_links.php:112); placeholders = `implode(',', array_fill(…,'?'))` | app/core/auth.php:330, :337; app/core/reports.php:136, :139, :154, :162, :186; app/views/search.php:34, :37, :44, :47, :54, :57; app/views/customers.php:53; app/views/history.php:56, :63; app/views/shipments.php:95, :110; app/views/dashboard.php:14; app/views/customers-review.php:26; app/core/planned_transport.php:62; app/core/password_links.php:113; app/core/customer_quality.php:337, :339; app/core/scanning.php:245, :330; app/core/api.php:660, :666 |
| C. Integers / constants in LIMIT, OFFSET, INTERVAL | `LIMIT $perPage OFFSET $offset`, `INTERVAL n DAY`, `$limit` | `to_int()`/`(int)`/`max/min` of request values or PHP constants | app/views/customers.php:68; app/views/history.php:73; app/core/api.php:76 (`$expiresDays` = to_int, only when > 0), :640, :867, :869, :894; app/core/password_links.php:38; app/core/pod.php:323, :332; app/core/shipment_files.php:368; app/core/shipment_templates.php:44; app/core/totp.php:271; app/core/customer_quality.php:446, :607 (`$days`=(int)setting, `$limit` clamped 1-50) |
| D. Lock names | `GET_LOCK('<name>', n)` | constants; validated `^[A-Za-z0-9_.:-]{1,64}$` before use (app/core/locks.php:124, db_lock_name()) | app/core/locks.php:136, :143, :173 |
| E. Identifiers from the database schema | `backup_ident($table)` (backticks doubled, app/core/backup.php:64-67), `` '`'.$safe.'`' `` | `SHOW TABLES`/information_schema, never the request | app/core/backup.php:136, :150, :170; app/core/restore.php:197, :219; app/pages/update-database.php:15 |
| F. Whole statements from trusted files | `$st`, `$statement->sql`, `$stmt` | sql/schema.sql and sql/migrations/*.sql shipped in the (signed) package; backup dumps restored by the **CLI only** (bin/fncontrol-restore.php; app/core/restore.php is required only by bin/ scripts); restore.php:385 table name matched by `[A-Za-z0-9_$]+` (restore.php:312) | app/core/install.php:348, :357; app/core/migrations.php:78; app/core/restore.php:276, :308, :320, :358, :385; app/core/typed.php:17 (the pdo_query() wrapper itself) |

Additional observation (INFO): some LIKE searches do not escape `%`/`_` typed by the user
(app/core/planned_transport.php:55 `'%'.$q.'%'`); this changes matching only, not the SQL structure. The customer
autocomplete escapes them (app/core/endpoints.php:581 `sql_like_contains`, `ESCAPE '!'`).

PDO configuration: `PDO::ATTR_EMULATE_PREPARES => false` (real server-side prepares, app/core/db.php:34), charset utf8mb4 in the DSN (db.php:25-29).

## 2. XSS (output escaping)

* `evidence/echo_scan.php.txt` lists **every** `echo`, `print` and `<?=` in app/ and public/ (2,339 statements,
  `evidence/05-output-statements.tsv`). 2,015 are a single escaping call (`h()` = htmlspecialchars ENT_QUOTES UTF-8),
  an int cast, `json_encode` or a literal. 324 needed review; `evidence/echo_triage.py` removed those whose only
  variables sit inside `h()`/int casts → **255** left (`evidence/05-output-review.tsv`), all read by hand:
  * ~240 are ternaries choosing between two literals (`$x ? 'selected' : ''`), loop counters, page numbers, SVG
    coordinates and counts computed as integers (dashboard.php:70-90, history.php:131, shipments.php:159, …).
  * HTML fragments pre-built with `h()` and then echoed: `$returnHidden` (app/pages/customers.php:21,
    app/pages/carriers.php:18), `$row`/`$pill` (app/views/license.php:20-23), `$a` (app/core/render.php:183-186),
    render.php:59-90 navigation.
  * **Unescaped values that come from the database or a file** (all low impact, listed for completeness):
    | file:line | value | why it is not exploitable today |
    |---|---|---|
    | app/views/integrity.php:65-66 | `$version` (content of the VERSION file) printed raw inside `$summary` when files differ | file is part of the code tree; admin.integrity page |
    | app/views/new.php:43 | `$tc['id']` (shipment_templates.id) | INT UNSIGNED AUTO_INCREMENT column |
    | app/views/shipment-templates.php:18 | `$tpl['id']` | same INT column |
    | app/views/shipments.php:147 | `strtolower($r['cmr_status'])`, `strtolower($r['loading_status'])` in a class attribute | `cmr_status` is `ENUM('Printed','Cancelled')` (sql/schema.sql:20); loading_status set only by code |
    | app/core/error_handling.php:51 | `$message` incl. exception text when app.debug=true | sent as `text/plain` or JSON |
* JSON endpoints return raw values (`loading-data`, `api-customers`) with `Content-Type: application/json` and
  `X-Content-Type-Options: nosniff`; the browser code inserts them with `textContent`/DOM APIs or `fnEscapeHtml`
  (public/assets/app.js:261-330, :1343-1411; admin-users.js:184-196). `user-dialog` HTML is server-escaped and
  inserted with innerHTML (admin-users.js:27).
* **Live probe** (`evidence/05-xss-probe.txt`): payload `"><img src=x onerror=alert(1)>` stored in customer, shipment
  (company, instructions, planned carrier), carrier, user display name and history rows, and sent in 7 reflected GET
  parameters (`q`, `sh`, `from`, route name, `next`). 27 pages fetched as admin: **raw payload found 0 times in HTML**
  (escaped copies found), raw only inside the two JSON responses.
* Defence in depth: CSP `script-src 'self'` without `unsafe-inline` (app/core/bootstrap.php:31; header verified in
  00-base.txt) blocks inline event handlers even if an escape is missed.
* CSV/formula injection on exports: `csv_safe_cell()` app/core/helpers.php:1060-1064 prefixes `'` to cells starting with
  `= + @ -` after control/space characters (`evidence/05-csv-formula.txt`, 8 vectors incl. TAB and CR).

## 3. Upload

| Upload | Server-side type check | Name | Storage / execution | Evidence |
|---|---|---|---|---|
| Loading / delivery photos, POD documents | `finfo` MIME → allow-list per kind (app/core/shipment_files.php:62-65); size ≤ 8 MB and count limits (:58, :68) | generated: `<SH sanitized>-<kind>-<16 hex>.<ext from MIME>` (:108) | storage/shipment-files/YYYY/MM (outside public/), 0640; served only via authenticated endpoint with stored MIME, `nosniff` (:219-227) | live: PHP source as .png → refused; GIF+PHP as .php → refused; real PNG with appended PHP named x.php → **accepted and stored as .png** (harmless: never executed, outside docroot) — evidence/05-upload-probe.txt |
| POD signature (public page) | `data:image/(jpeg|png);base64`, size limit, `getimagesizefromstring` (app/core/pod.php:97-108) | generated (:114) | storage/shipment-files, 0640 | code only |
| System logo / CMR background / label logo | finfo MIME png/jpeg + getimagesize (app/pages/settings.php:15-21; app/pages/page-setup.php:20-24) ≤ 2 MB | generated `<prefix>-<16 hex>.<ext>` | storage/uploads (outside public/), served by public/image.php (basename + regex + MIME re-check, SVG sandbox CSP) | code only |
| Update package (ZIP) | moved to storage/updates/incoming/<random>.zip; manifest **Ed25519 signature required** with the fixed key (app/core/product.php:33-38, app/core/system_updates.php:65-124, :149); every path passes update_safe_path() (no `..`, no absolute, no storage/, config.php) :46-62 | random | storage/updates | live: non-ZIP upload refused (evidence/05-upload-probe.txt) |
| Customer / carrier CSV import | parsed with fgetcsv from the PHP temp file, ≤ 5 MB (app/actions/customers.php:262-266; carriers.php:73-74); never stored | — | not stored | code only |
| Licence file | read as text, signature verified (app/actions/license.php:16-17, app/core/license.php) | — | DB | code only |

### INP-01 (MEDIUM, VERIFIED) — loading photos are stored for a shipment that does not exist
`add_loading_photos` (app/actions/detail.php:27-34) calls `shipment_file_store()` (app/core/shipment_files.php:170-182)
→ `shipment_file_commit()` (:127-149) **without checking that the SH exists or is not cancelled** (contrast:
pod_record() checks at app/core/pod.php:133-135). Live (evidence/05-upload-probe.txt): op1 (loading.confirm) stored
files and History rows for SH `''` and for the **not-yet-existing** `NL2612-0099` (rows id 2 and 3, history ids 69 and
72). Consequences: (a) photos and History can be pre-attached to a future SH number (numbers are sequential and
predictable: `NL2612-0001…0004`), so a later real shipment shows foreign photos; (b) unlimited orphan rows/files
(8 MB × LOADING_PHOTOS_MAX per invented SH) can fill the disk; the orphan clean-up does not remove them because a DB row
refers to them. Requires an authenticated user with loading.confirm and the loading-photo feature on.

## 4. Path traversal and SSRF

| Input | Normalisation / check | Evidence |
|---|---|---|
| `image.php?name=` | `basename()` + `^[A-Za-z0-9._-]+$` + is_file under storage/uploads + MIME allow-list (public/image.php:11-21) | live 404 for unknown |
| `download-backup` `file` | `basename()` + `FN_BACKUP_SET_FILE_RE` + is_file (app/core/endpoints.php:551-557) | live 404 (03 matrix) |
| `shipment-file` / `pod-signature` | path from DB, `..` refused (app/core/shipment_files.php:209-211, app/core/endpoints.php:471) | live 404 for unknown id |
| route `p` → file include | `^[a-z0-9-]+$` + must be a known route (app/core/routes.php:72-90, public/index.php:60-63) | live 404 for `does-not-exist"><img…` |
| language → `require lang/<x>.php` | allow-list en/pt/nl (app/core/helpers.php:312-330, app/core/lang_links.php:14-20) | 02f grep |
| update ZIP entries | update_safe_path() app/core/system_updates.php:46-62 | code |
| restore archive entries (CLI) | regex allow-list app/core/restore.php:459 | code |
| **SSRF** webhook URL (admin) | https only, literal private IP refused at save (app/core/api.php:142-160); at delivery the host is resolved once, every address must be public (webhook_ip_is_public :914-953), connection pinned with CURLOPT_RESOLVE, no redirects, HTTPS protocol only, no proxy (:1021-1030) | `evidence/05-ssrf-ip-filter.txt`: 18 vectors incl. `::ffff:127.0.0.1`, `64:ff9b::7f00:1`, `100.64.0.0/10`, `169.254.169.254`, `2002:7f00:1::1` → all blocked; 8.8.8.8 / 2606:4700::1111 allowed |
| Other outbound HTTP | fixed hosts: licence (app/core/product.php:40-), update download, OpenStreetMap/VIES (app/core/customer_verification.php:35-36, no redirects) | code |
| SMTP host:port (admin, Settings › E-mail) | any host the admin types (app/core/mailer.php) | code; admin-only, INFO |

## 5. CSRF

* **Every POST to `index.php`** passes the central check `csrf_check()` at public/index.php:36-42 before any endpoint,
  action or view runs; anonymous POSTs are rejected earlier (`reject_post_without_session()`). Handlers check again.
* Other POST entry points: login.php:56-57, logout.php:5-6, password-link.php:38-39, pod.php:39-40 — all call
  `csrf_check()`. The REST API (public/api.php) uses bearer tokens only and never reads cookies (no session:
  public/api.php:9) → not CSRF-exposed.
* **Live** (`evidence/05-csrf-probe.txt`): 8 admin write routes × {no token, wrong token} → **419** each; anonymous
  POST to login.php without token → 419; logout without token → 419 (04).
* **GET does not write** (live, `evidence/05-get-does-not-write.txt`): CHECKSUM TABLE of all tables before/after a GET
  crawl of every route as admin: only `user_sessions` (last_seen_at heartbeat) changed.
* **Write routes without a token: none found.**

## NOT VERIFIED / not covered
* Second-order SQL injection through values that later become identifiers: none found by tracing, but not fuzzed.
* Every file format accepted by finfo on the production server (libmagic version differs).
* SMTP header injection (CRLF in subject/recipient) — fixed in 2.8.1 per project notes; not re-tested.
* The REST API body parser fuzzing (only the isolation tests in 03 were run).
