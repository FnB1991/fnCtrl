<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * v1.9.0 Fase 2 (FNCTRL Analytics) -- behavioural + wiring tests for the required test matrix from
 * Felipe's "FNCTRL v1.9.0 -- IMPLEMENTACAO DA EVOLUCAO DO PRODUTO" authorization:
 *   - Analytics: shipment count, pallet count (shipments.pallets, never COUNT(*) on `pallets`), customer
 *     grouping, carrier grouping (loaded vs planned distinction), operational statuses (no double count),
 *     period comparison (incl. zero-previous-period, no division by zero), CSV export + formula-injection
 *     guard, per-user isolation of saved filters.
 *   - Permissions/license: all 6 combinations of Admin/Operator/Viewer x with/without the `analytics`
 *     license -- Operator and Viewer must never access the module, and no individual permission can
 *     bypass the licence being absent.
 *
 * HONESTY ABOUT WHAT THIS FILE DOES AND DOES NOT PROVE (same posture as
 * tests/v180_shipment_create_idempotency_test.php): report_period_summary()/report_compare()/the saved-
 * filter functions run as the real, unmodified functions from app/core/reports.php against a real
 * (SQLite, in-process) database -- the SQL itself (COALESCE/SUM/CASE/NULLIF/GROUP BY) is plain ANSI SQL
 * with no MariaDB-only syntax, so no translation shim is needed for reports.php's own queries. Only
 * UTC_TIMESTAMP() (used by report_saved_filter_save()) needs the shim's translation. This is not a test
 * against a real MariaDB server; it does not exercise the new indexes (025) or the migration runner
 * itself (024/025/026 are checked structurally below, not executed). The permission/licence matrix
 * exercises the real can()/license_perm_allowed() functions from app/core/auth.php and app/core/
 * license.php, with license_state() short-circuited via its own existing per-request cache global
 * (the same injection point tests/v170_license_fail_closed_test.php's sibling tests rely on) rather than
 * a fabricated signed licence payload.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP v190_analytics_reports (pdo_sqlite not available)\n";
    exit(0);
}

require "$root/tests/_fn_shipment_sqlite_shim.php"; // reuses FnShipmentSqlitePdo's UTC_TIMESTAMP()/etc translation

function db(): PDO
{
    return $GLOBALS['fn_reports_test_pdo'];
}
$T = require "$root/lang/en.php";
require "$root/app/core/helpers.php";
require "$root/app/core/reports.php";

function fn_reports_build_db(): PDO
{
    $pdo = new FnShipmentSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE customers(id INTEGER PRIMARY KEY AUTOINCREMENT, company TEXT, active INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE carriers(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, active INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE shipments(sh TEXT PRIMARY KEY, cmr_status TEXT, loading_status TEXT, customer_id INTEGER, company TEXT, pallets INTEGER, cmr_date TEXT, printed_at TEXT, loaded_at TEXT, loaded_carrier TEXT, planned_carrier TEXT)');
    // The scan-state `pallets` table (per-pallet rows) is DELIBERATELY different in shape and row count
    // from shipments.pallets (the declared/planned total) -- this is the whole point of the pallet-volume
    // test below: report_period_summary() must use SUM(shipments.pallets), never COUNT(*) on this table.
    $pdo->exec('CREATE TABLE pallets(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT, pallet_no INTEGER, status TEXT)');
    $pdo->exec('CREATE TABLE saved_filters(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, name TEXT, filters TEXT, created_at TEXT)');
    return $pdo;
}
$GLOBALS['fn_reports_test_pdo'] = fn_reports_build_db();
$pdo = $GLOBALS['fn_reports_test_pdo'];

// ---------------------------------------------------------------------------------------------------
// Fixture: two customers, two carriers, shipments spread across statuses/dates, with a pallets-scan
// table that intentionally disagrees with shipments.pallets (fewer/more rows than the declared total).
// ---------------------------------------------------------------------------------------------------
$pdo->exec("INSERT INTO customers(id,company,active) VALUES (1,'Acme BV',1),(2,'Globex NV',1)");
$pdo->exec("INSERT INTO carriers(id,name,active) VALUES (1,'DHL',1),(2,'PostNL',1)");
$ship = $pdo->prepare('INSERT INTO shipments(sh,cmr_status,loading_status,customer_id,company,pallets,cmr_date,printed_at,loaded_at,loaded_carrier,planned_carrier) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
// Current period: 2026-11-01..2026-11-10 (10 days)
$ship->execute(['SH1','Printed','Loaded',1,'Acme BV',5,'2026-11-02','2026-11-02 08:00:00','2026-11-03 10:00:00','DHL','DHL']);
$ship->execute(['SH2','Printed','Loaded',1,'Acme BV',3,'2026-11-03','2026-11-03 08:00:00','2026-11-04 10:00:00','PostNL','DHL']); // loaded_carrier differs from planned_carrier
$ship->execute(['SH3','Printed','Pending',2,'Globex NV',7,'2026-11-05','2026-11-05 08:00:00',null,null,'PostNL']);
$ship->execute(['SH4','Printed','Partial',2,'Globex NV',2,'2026-11-06','2026-11-06 08:00:00',null,null,'DHL']);
$ship->execute(['SH5','Cancelled','Pending',1,'Acme BV',4,'2026-11-07','2026-11-07 08:00:00',null,null,'DHL']); // cancel_shipment() never resets loading_status (see app/core/shipments.php)
// Previous period: 2026-10-22..2026-10-31 (10 days immediately before)
$ship->execute(['SH6','Printed','Loaded',1,'Acme BV',10,'2026-10-25','2026-10-25 08:00:00','2026-10-26 10:00:00','DHL','DHL']);
// A pallets-scan table with a DIFFERENT row count than SUM(shipments.pallets) for the current period,
// so a wrongly-implemented COUNT(*)-based metric would visibly diverge from the SUM(pallets)-based one.
for ($i = 1; $i <= 99; $i++) {
    $pdo->exec("INSERT INTO pallets(sh,pallet_no,status) VALUES ('SH1',$i,'active')");
}

$f = report_filters_normalize(['date_field' => 'cmr', 'from' => '2026-11-01', 'to' => '2026-11-10']);

// --- Filter normalization -------------------------------------------------------------------------
check('report_filters_normalize: invalid date_field falls back to cmr', report_filters_normalize(['date_field' => 'bogus'])['date_field'] === 'cmr');
check('report_filters_normalize: invalid group_by falls back to none', report_filters_normalize(['group_by' => 'bogus'])['group_by'] === '');
check('report_filters_normalize: invalid status is rejected (empty = all)', report_filters_normalize(['status' => 'Bogus'])['status'] === '');
check('report_filters_normalize: invalid carrier_field falls back to loaded', report_filters_normalize(['carrier_field' => 'bogus'])['carrier_field'] === 'loaded');
check('report_filters_normalize: malformed dates fall back to a default 30-day window instead of erroring', (function () {
    $x = report_filters_normalize(['from' => 'not-a-date', 'to' => 'nope']);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $x['from']) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $x['to']) === 1;
})());
check('report_filters_normalize: from>to is swapped rather than producing an empty/inverted range', (function () {
    $x = report_filters_normalize(['from' => '2026-11-10', 'to' => '2026-11-01']);
    return $x['from'] === '2026-11-01' && $x['to'] === '2026-11-10';
})());
check('report_filters_normalize: non-numeric customer_id is dropped, not cast to a garbage int', report_filters_normalize(['customer_id' => 'abc'])['customer_id'] === null);
check('report_filters_normalize: an overlong carrier string is dropped rather than bound as-is', report_filters_normalize(['carrier' => str_repeat('x', 200)])['carrier'] === null);

// --- Shipment count / pallet count (the core anti-double-counting requirement) --------------------
$summary = report_period_summary($f, $f['from'], $f['to']);
check('report_period_summary: shipment count for the period (5 shipments, cmr_date-filtered)', $summary['shipments'] === 5);
check('report_period_summary: pallet volume uses SUM(shipments.pallets) = 5+3+7+2+4=21, NOT COUNT(*) on the pallets scan table (99 rows)', $summary['pallets'] === 21);
check('report_period_summary: "Printed" bucket is the rollup of Pending+Partial+Loaded (2+1+1=... ) matching non-cancelled rows, not a sibling status', $summary['by_status']['Printed'] === $summary['by_status']['Pending'] + $summary['by_status']['Partial'] + $summary['by_status']['Loaded']);
check('report_period_summary: status breakdown has no double counting (Loaded=2, Pending=1, Partial=1, Cancelled=1, total=5)', $summary['by_status'] === ['Printed' => 4, 'Cancelled' => 1, 'Pending' => 1, 'Partial' => 1, 'Loaded' => 2]);

// --- Customer grouping -----------------------------------------------------------------------------
$fGroupCustomer = $f;
$fGroupCustomer['group_by'] = 'customer';
$byCustomer = report_period_summary($fGroupCustomer, $f['from'], $f['to']);
$acme = current(array_filter($byCustomer['groups'], fn ($g) => $g['label'] === 'Acme BV'));
$globex = current(array_filter($byCustomer['groups'], fn ($g) => $g['label'] === 'Globex NV'));
check('report_period_summary: customer grouping counts shipments correctly (Acme=3: SH1,SH2,SH5)', $acme && (int)$acme['n'] === 3);
check('report_period_summary: customer grouping sums pallets correctly (Acme=5+3+4=12)', $acme && (int)$acme['pallets'] === 12);
check('report_period_summary: customer grouping share_pct is of total shipments in period (3/5=60.0%)', $acme && abs((float)$acme['share_pct'] - 60.0) < 0.01);
check('report_period_summary: second customer present with correct count (Globex=2)', $globex && (int)$globex['n'] === 2);

// --- Carrier grouping: loaded vs planned must give genuinely different results ---------------------
$fCarrierLoaded = $f;
$fCarrierLoaded['group_by'] = 'carrier';
$fCarrierLoaded['carrier_field'] = 'loaded';
$byCarrierLoaded = report_period_summary($fCarrierLoaded, $f['from'], $f['to']);
$fCarrierPlanned = $f;
$fCarrierPlanned['group_by'] = 'carrier';
$fCarrierPlanned['carrier_field'] = 'planned';
$byCarrierPlanned = report_period_summary($fCarrierPlanned, $f['from'], $f['to']);
$loadedDhl = current(array_filter($byCarrierLoaded['groups'], fn ($g) => $g['label'] === 'DHL'));
$plannedDhl = current(array_filter($byCarrierPlanned['groups'], fn ($g) => $g['label'] === 'DHL'));
check('report_period_summary: "loaded" carrier field counts only shipments actually Loaded by that carrier (SH1 by DHL; SH4/SH5 are not Loaded, so their planned_carrier=DHL does not leak in) -> DHL=1', $loadedDhl && (int)$loadedDhl['n'] === 1);
check('report_period_summary: "planned" carrier field uses planned_carrier regardless of loading_status -> DHL planned = SH1,SH2,SH4,SH5 = 4', $plannedDhl && (int)$plannedDhl['n'] === 4);
check('report_period_summary: loaded vs planned carrier groupings are genuinely distinct, not the same query twice', $loadedDhl['n'] !== $plannedDhl['n']);

// --- Status filter: cancelled must not be double-counted into Pending/Partial/Loaded via the explicit filter path ---
$fPendingOnly = $f;
$fPendingOnly['status'] = 'Pending';
$pendingOnly = report_period_summary($fPendingOnly, $f['from'], $f['to']);
check('report_where: an explicit status=Pending filter excludes the cancelled-but-still-flagged-Pending SH5 (design choice vs. shipments.php, documented)', $pendingOnly['shipments'] === 1);

// --- Period comparison: normal case, zero-previous-period, both-zero case --------------------------
$fCompare = report_filters_normalize(['date_field' => 'cmr', 'from' => '2026-11-01', 'to' => '2026-11-10']);
$cmp = report_compare($fCompare);
check('report_compare: period length is computed inclusively (10 days)', $cmp['period']['days'] === 10);
check('report_compare: previous period is the immediately-preceding 10-day block (2026-10-22..2026-10-31)', $cmp['previous_period']['from'] === '2026-10-22' && $cmp['previous_period']['to'] === '2026-10-31');
check('report_compare: current shipments=5, previous=1 (SH6)', $cmp['shipments']['current'] === 5 && $cmp['shipments']['previous'] === 1);
check('report_compare: percentage variation computed normally when previous>0 ((5-1)/1*100=400.0%)', abs((float)$cmp['shipments']['pct'] - 400.0) < 0.01);
$fNoPast = report_filters_normalize(['date_field' => 'cmr', 'from' => '1999-01-01', 'to' => '1999-01-10']);
$cmpNoPast = report_compare($fNoPast);
check('report_compare: current=0 and previous=0 gives pct=0.0, never a division-by-zero/NAN/Inf', $cmpNoPast['shipments']['pct'] === 0.0 && $cmpNoPast['shipments']['current'] === 0);
// 1-day window on 2026-11-02 (SH1 exists); the preceding day, 2026-11-01, has no shipments at all.
$fNewOnlyNorm = report_filters_normalize(['date_field' => 'cmr', 'from' => '2026-11-02', 'to' => '2026-11-02']);
$cmpNewOnly = report_compare($fNewOnlyNorm);
check('report_compare: current>0 but previous=0 gives pct=null ("new"), never a division by zero', $cmpNewOnly['shipments']['current'] > 0 && $cmpNewOnly['shipments']['pct'] === null);

// --- Saved filters: per-user isolation, validation, save/apply/delete ------------------------------
report_saved_filter_save(1, 'My Q4 view', ['group_by' => 'customer']);
report_saved_filter_save(2, 'Other user view', ['group_by' => 'carrier']);
$user1Filters = report_saved_filters(1);
check('report_saved_filters: a user only sees their own saved filters, never another user\'s', count($user1Filters) === 1 && $user1Filters[0]['name'] === 'My Q4 view');
$u1Id = (int)$user1Filters[0]['id'];
check('report_saved_filter_get: a user cannot load another user\'s filter by guessing its id (cross-user access denied)', report_saved_filter_get(2, $u1Id) === null);
check('report_saved_filter_get: the owning user CAN load their own filter by id', report_saved_filter_get(1, $u1Id) !== null);
$threw = false;
try {
    report_saved_filter_save(1, '', ['group_by' => '']);
} catch (RuntimeException $e) {
    $threw = true;
}
check('report_saved_filter_save: an empty filter name is rejected', $threw);
$threw = false;
try {
    report_saved_filter_save(1, str_repeat('x', 81), []);
} catch (RuntimeException $e) {
    $threw = true;
}
check('report_saved_filter_save: a name over 80 chars is rejected', $threw);
report_saved_filter_save(1, 'My Q4 view', ['group_by' => 'carrier']); // same user, same name -> update, not a duplicate row
check('report_saved_filter_save: saving again with the same name for the same user updates in place rather than creating a duplicate', count(report_saved_filters(1)) === 1);
report_saved_filter_delete(2, (int)report_saved_filters(2)[0]['id']);
check('report_saved_filter_delete: deletes the filter', count(report_saved_filters(2)) === 0);
report_saved_filter_delete(1, 999999);
check('report_saved_filter_delete: deleting a non-existent / not-owned id is a silent no-op, not an error', count(report_saved_filters(1)) === 1);

// --- CSV export: formula-injection guard + content reflects exactly what's shown, aggregated only ---
// report_csv_export() ends with exit(), by design (same pattern as shipments.php's own CSV export) --
// calling it in-process would silently kill the rest of this test file's checks (and every check still
// written below) while still exiting 0, which is exactly the kind of false-pass bin/run-tests.php exists
// to catch. It is exercised in an isolated subprocess instead, with its own minimal fixture.
function fn_run_csv_export_subprocess(string $companyValue): string
{
    global $root;
    $script = <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1] . '/tests/_fn_shipment_sqlite_shim.php';
function db(): PDO { return $GLOBALS['pdo']; }
$T = require $argv[1] . '/lang/en.php';
require $argv[1] . '/app/core/helpers.php';
require $argv[1] . '/app/core/reports.php';
$pdo = new FnShipmentSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['pdo'] = $pdo;
$pdo->exec('CREATE TABLE shipments(sh TEXT PRIMARY KEY, cmr_status TEXT, loading_status TEXT, customer_id INTEGER, company TEXT, pallets INTEGER, cmr_date TEXT, printed_at TEXT, loaded_at TEXT, loaded_carrier TEXT, planned_carrier TEXT)');
$pdo->exec("INSERT INTO shipments(sh,cmr_status,loading_status,customer_id,company,pallets,cmr_date,printed_at,loaded_at,loaded_carrier,planned_carrier) VALUES ('SH1','Printed','Loaded',1," . $pdo->quote($argv[2]) . ",5,'2026-11-02','2026-11-02 08:00:00','2026-11-03 10:00:00','DHL','DHL')");
$f = report_filters_normalize(['date_field' => 'cmr', 'from' => '2026-11-01', 'to' => '2026-11-10', 'group_by' => 'customer']);
$cmp = report_compare($f);
report_csv_export($f, $cmp);
PHP;
    $tmp = tempnam(sys_get_temp_dir(), 'fnreports_csv_');
    file_put_contents($tmp, $script);
    $cmd = escapeshellarg(PHP_BINARY ?: 'php') . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($companyValue) . ' 2>/dev/null';
    $out = shell_exec($cmd) ?? '';
    @unlink($tmp);
    return $out;
}
$csv = fn_run_csv_export_subprocess('Acme BV');
check('report_csv_export: exports aggregated totals (period/previous/current shipments+pallets), not raw shipment rows', src_has($csv, '2026-11-01 - 2026-11-10') && src_has($csv, 'Total shipments') && !str_contains($csv, 'SH1'));
$csvMal = fn_run_csv_export_subprocess('=cmd|/c calc');
check('report_csv_export: a formula-like customer/company value ("=cmd|...") is neutralized with a leading quote, same guard as shipments.php/customers.php', src_has($csvMal, "'=cmd"));

// ---------------------------------------------------------------------------------------------------
// Permissions / licence matrix: 6 combinations (Admin/Operator/Viewer x with/without `analytics`).
// Exercises the REAL can()/license_perm_allowed() from app/core/auth.php + app/core/license.php,
// injecting the licence state via its own existing per-request cache global (same mechanism
// tests/v170_license_fail_closed_test.php's siblings use), since fabricating a genuinely signed licence
// payload needs the private Ed25519 key, which this test suite does not have. Run in an isolated
// subprocess: auth.php declares current_user() unconditionally (no function_exists guard like
// license_feature()/license_writable() have), so it cannot be stubbed and then loaded in this same
// process without a fatal redeclaration error.
// ---------------------------------------------------------------------------------------------------
function fn_relay_subprocess_checks(string $output): void
{
    foreach (explode("\n", trim($output)) as $line) {
        if (str_starts_with($line, 'PASS ')) {
            check(substr($line, 5), true);
        } elseif (str_starts_with($line, 'FAIL ')) {
            check(substr($line, 5), false);
        }
    }
}
$permScript = <<<'PHP'
<?php
declare(strict_types=1);
function check(string $name, bool $ok): void { echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; }
function t(string $k, array $v = []): string { return $k; }
$GLOBALS['FN_TEST_ACTOR'] = null;
function current_user(): ?array { return $GLOBALS['FN_TEST_ACTOR']; }
function db(): PDO { return $GLOBALS['pdo']; }
require $argv[1] . '/app/core/license.php';
require $argv[1] . '/app/core/auth.php';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['pdo'] = $pdo;
$pdo->exec('CREATE TABLE role_permissions(role_key TEXT, perm TEXT, allowed INTEGER)');
$pdo->exec('CREATE TABLE user_permissions(user_id INTEGER, perm TEXT, allowed INTEGER)');

function fn_set_license_state(bool $hasAnalytics): void {
    $GLOBALS['_license_state'] = ['status' => 'licensed', 'licensed' => true, 'writable' => true,
        'features' => ['cmr' => true, 'labels' => true, 'dock' => true, 'verification' => true, 'analytics' => $hasAnalytics],
        'max_users' => 50, 'days_left' => 100, 'until' => '2099-01-01', 'data' => null, 'install_code' => 'FNC-TEST', 'error' => ''];
}
$matrix = [
    ['role' => 'admin',    'analytics' => true,  'expectView' => true,  'expectExport' => true],
    ['role' => 'admin',    'analytics' => false, 'expectView' => false, 'expectExport' => false],
    ['role' => 'operator', 'analytics' => true,  'expectView' => false, 'expectExport' => false],
    ['role' => 'operator', 'analytics' => false, 'expectView' => false, 'expectExport' => false],
    ['role' => 'viewer',   'analytics' => true,  'expectView' => false, 'expectExport' => false],
    ['role' => 'viewer',   'analytics' => false, 'expectView' => false, 'expectExport' => false],
];
foreach ($matrix as $case) {
    unset($GLOBALS['_license_state']);
    fn_set_license_state($case['analytics']);
    $GLOBALS['FN_TEST_ACTOR'] = ['id' => 1, 'role' => $case['role']];
    $label = $case['role'] . ' / analytics=' . ($case['analytics'] ? 'yes' : 'no');
    check("permission matrix ($label): reports.view = " . ($case['expectView'] ? 'allowed' : 'denied'), can('reports.view') === $case['expectView']);
    check("permission matrix ($label): reports.export = " . ($case['expectExport'] ? 'allowed' : 'denied'), can('reports.export') === $case['expectExport']);
}
// The explicit "no individual permission may bypass the licence" requirement: grant operator an
// explicit user_permissions override for reports.view while the licence lacks `analytics` -- must still
// be denied, because license_perm_allowed() runs before any role/user permission lookup in can().
unset($GLOBALS['_license_state']); fn_set_license_state(false);
$pdo->exec("INSERT INTO user_permissions(user_id,perm,allowed) VALUES (1,'reports.view',1)");
$GLOBALS['FN_TEST_ACTOR'] = ['id' => 1, 'role' => 'operator'];
check('permission matrix: an explicit per-user override cannot bypass a missing analytics licence', can('reports.view') === false);
// And conversely: with the licence present, the per-role DEFAULT still denies operator (defaults are
// Operator=none/Viewer=none unless an admin explicitly changes the role_permissions matrix).
unset($GLOBALS['_license_state']); fn_set_license_state(true);
$pdo->exec("DELETE FROM user_permissions WHERE user_id=1");
check('permission matrix: with the licence present, Operator still has no reports access by DEFAULT (no row in role_permissions)', can('reports.view') === false);
// An admin explicitly granting the role permission (not bypassing the licence, just changing the
// permission layer) does extend access -- the system's existing "any permission can be granted per
// role/user" mechanism, unaffected by this feature; access is still gated by having the licence too.
$pdo->exec("INSERT INTO role_permissions(role_key,perm,allowed) VALUES ('operator','reports.view',1)");
check('permission matrix: an admin-granted role_permissions row DOES extend Operator access when the licence allows it (expected: defaults can be changed, licence is the hard lock, not the role default)', can('reports.view') === true);

// --- reports.export depends on reports.view -------------------------------------------------------
$pdo->exec("DELETE FROM role_permissions"); $pdo->exec("INSERT INTO role_permissions(role_key,perm,allowed) VALUES ('operator','reports.export',1)");
check('permission_dependencies: reports.export without reports.view is denied even if export itself is granted', can('reports.export') === false);
$pdo->exec("INSERT INTO role_permissions(role_key,perm,allowed) VALUES ('operator','reports.view',1)");
check('permission_dependencies: reports.export is granted once reports.view is also granted', can('reports.export') === true);

check('auth.php: permission_catalog() includes reports.view and reports.export', in_array('reports.view', permission_catalog(), true) && in_array('reports.export', permission_catalog(), true));
check('auth.php: permission_default() denies reports.* by default for every non-admin role', permission_default('operator', 'reports.view') === false && permission_default('viewer', 'reports.view') === false);
check('license.php: FN_LICENSE_MODULES includes analytics as an independent module', in_array('analytics', FN_LICENSE_MODULES, true));
PHP;
$permTmp = tempnam(sys_get_temp_dir(), 'fnreports_perm_');
file_put_contents($permTmp, $permScript);
$permOut = shell_exec(escapeshellarg(PHP_BINARY ?: 'php') . ' ' . escapeshellarg($permTmp) . ' ' . escapeshellarg($root) . ' 2>&1') ?? '';
@unlink($permTmp);
fn_relay_subprocess_checks($permOut);

// ---------------------------------------------------------------------------------------------------
// Static/structural checks: migrations, routing, nav wiring, translations -- same convention as
// tests/v170_loading_batch_wiring_test.php for end-to-end wiring that isn't exercised by calling code.
// ---------------------------------------------------------------------------------------------------
check('migration 024_saved_filters.sql exists and defines the saved_filters table scoped by user_id', src_has((string)@file_get_contents("$root/sql/migrations/024_saved_filters.sql"), 'CREATE TABLE IF NOT EXISTS saved_filters') && src_has((string)@file_get_contents("$root/sql/migrations/024_saved_filters.sql"), 'user_id'));
check('migration 025_shipments_analytics_indexes.sql adds loaded_at and loaded_carrier indexes', (function () use ($root) {
    $s = (string)@file_get_contents("$root/sql/migrations/025_shipments_analytics_indexes.sql");
    return src_has($s, 'ADD INDEX IF NOT EXISTS idx_ship_loaded_at (loaded_at)') && src_has($s, 'ADD INDEX IF NOT EXISTS idx_ship_loaded_carrier (loaded_carrier)');
})());
check('migration 025_shipments_analytics_indexes.sql deliberately does NOT re-index customer_id (already indexed via the fk_ship_customer foreign key)', (function () use ($root) {
    $s = (string)@file_get_contents("$root/sql/migrations/025_shipments_analytics_indexes.sql");
    $sqlOnly = implode("\n", array_filter(explode("\n", $s), fn ($l) => !str_starts_with(ltrim($l), '--')));
    return !preg_match('/\(customer_id\)/', $sqlOnly);
})());
check('migration 026_reports_permissions.sql exists and seeds reports.view/export as 0 for non-admin roles', (function () use ($root) {
    $s = (string)@file_get_contents("$root/sql/migrations/026_reports_permissions.sql");
    return src_has($s, "reports.view") && src_has($s, "reports.export") && src_has($s, "WHERE `key` <> 'admin'");
})());
// 2.2.0: no longer pinned to 27 -- the splitter test's file count must simply match sql/migrations/ (028 onward add to it)
$migrationCount = count(glob("$root/sql/migrations/*.sql") ?: []);
check("tests/v161_migration_sql_splitter_test.php file-count assertion matches sql/migrations/ ($migrationCount files, incl. 1.9.0's 024-026)", $migrationCount >= 27 && src_has((string)file_get_contents("$root/tests/v161_migration_sql_splitter_test.php"), "'$migrationCount migration files found'"));

$idx = (string)file_get_contents("$root/public/index.php");
// TST-01: checked by request in tests/front_controller_behaviour_test.php (Analytics refused without the licence module before the permission check)
check('public/index.php: reports is in the route whitelist', src_has($idx, "'reports'"));
require_once $root.'/app/core/routes.php';
check('routes.php: reports page requires reports.view (index.php and the sidebar both read it)', fn_route_permission('reports') === 'reports.view');

$render = (string)file_get_contents("$root/app/core/render.php");
check('render.php: reports appears in the admin nav with the admin_reports label', src_has($render, "'reports'=>'admin_reports'"));
check('render.php: reports has a nav icon mapped (bar-chart)', src_has($render, "'reports'=>'bar-chart'"));
check('render.php: the sidebar takes each entry\'s permission from routes.php', src_has($render, 'fn_route_permission($p)'));
check('render.php: reports is reachable from the mobile "more" menu too', src_has($render, "'reports','admin_reports','reports.view','bar-chart'"));

$usersView = (string)file_get_contents("$root/app/views/users.php");
check('users.php: the role-permission matrix UI groups reports.view/reports.export together', src_has($usersView, "'reports'=>['reports.view','reports.export']"));

foreach (['en', 'pt', 'nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $need = ['admin_reports', 'perm_group_reports', 'perm_reports_view', 'perm_reports_export', 'license_module_analytics',
        'report_date_field', 'report_group_by', 'report_group_none', 'report_group_customer', 'report_group_carrier',
        'report_customer_all', 'report_carrier_all', 'report_carrier_field_loaded', 'report_carrier_field_planned',
        'report_period', 'report_previous_period', 'report_vs_previous_period', 'report_new', 'report_total_shipments',
        'report_total_pallets', 'report_status_breakdown', 'report_group_results', 'report_share', 'report_save_filter',
        'report_filter_name_placeholder', 'report_saved_filters', 'report_apply_filter', 'report_filter_saved',
        'report_filter_deleted', 'report_no_results', 'err_report_filter_name'];
    $miss = array_filter($need, fn ($k) => empty($L[$k]));
    check("$l.php has every Fase 2 Analytics translation key", !$miss);
}

check('app/views/reports.php exists', is_file("$root/app/views/reports.php"));
check('app/views/reports.php: requires reports.view (defence-in-depth; the route already gates it)', src_has((string)file_get_contents("$root/app/views/reports.php"), "require_perm('reports.view')"));
check('app/views/reports.php: export is behind its own require_perm(reports.export)', src_has((string)file_get_contents("$root/app/views/reports.php"), "require_perm('reports.export')"));
check('app/views/reports.php: does not duplicate aggregation logic -- calls into report_compare()/report_filters_normalize() from app/core/reports.php', src_has((string)file_get_contents("$root/app/views/reports.php"), 'report_compare($f)') && src_has((string)file_get_contents("$root/app/views/reports.php"), 'report_filters_normalize('));

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
