<?php
declare(strict_types=1);
// Stage 2 of the CRN/PO reference model: change classification, admin-only replacement/removal, archival, PO-only lines
// that stay valid when the setting is turned off, PO on a CRN line, Amazon PO requirement.
// Runs the real functions against SQLite (same harness as refs_po_model_test.php). Real MariaDB 11.8 behaviour (GET_LOCK,
// FOR UPDATE, UNIQUE 1062 mapping, the full save_shipment() transaction) is covered by tests/crn_po_stage2_mariadb_test.php.
// Run alone: php tests/crn_po_stage2_test.php   (never via bin/run-tests.php on real data)
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
if (!extension_loaded('pdo_sqlite')) { echo "SKIP crn_po stage 2 test (pdo_sqlite not available)\n"; exit(0); }

final class Stage2SqlitePdo extends PDO {
    public static function tr(string $q): string {
        $q = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $q);
        $q = str_replace(' FOR UPDATE', '', $q);
        $q = preg_replace('/ON DUPLICATE KEY UPDATE setting_value=VALUES\(setting_value\)/', 'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value', $q);
        return (string)$q;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare(self::tr($query), $options); }
    public function exec(string $statement): int|false { return parent::exec(self::tr($statement)); }
}
$pdo = new Stage2SqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn(): string => '2026-11-22 12:00:00', 0); // MariaDB function, shim
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT, description TEXT)');
$pdo->exec('CREATE TABLE history(event_id TEXT, ts TEXT, user_login TEXT, sh TEXT, event_type TEXT, previous_value TEXT, new_value TEXT, revision INT, source TEXT, details TEXT, ip_address TEXT)');
$pdo->exec('CREATE TABLE shipments(sh TEXT PRIMARY KEY, sh_mode TEXT NOT NULL DEFAULT "auto")');
$pdo->exec("CREATE TABLE shipment_refs(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT NOT NULL, position INT NOT NULL, crn TEXT NULL, crn_display TEXT NOT NULL DEFAULT '', po TEXT NOT NULL DEFAULT '', active INT NOT NULL DEFAULT 1, ref_type TEXT NOT NULL DEFAULT 'crn' CHECK(ref_type IN ('crn','other','po')), ref_value TEXT NOT NULL, crn_unique TEXT GENERATED ALWAYS AS (CASE WHEN ref_type='crn' THEN ref_value END) STORED, po_key TEXT GENERATED ALWAYS AS (CASE WHEN po<>'' THEN UPPER(TRIM(po)) END) STORED)");
$pdo->exec('CREATE UNIQUE INDEX uq_crn_new ON shipment_refs(crn_unique)');
$pdo->exec('CREATE UNIQUE INDEX uq_sh_position ON shipment_refs(sh, position)');
$pdo->exec('CREATE UNIQUE INDEX uq_po_key ON shipment_refs(po_key)');
// same columns as sql/migrations/024_shipment_refs_archive.sql (SQLite has no ENUM/INDEX clauses)
$pdo->exec("CREATE TABLE shipment_refs_archive(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT NOT NULL, rev INT NOT NULL, position INT NOT NULL, ref_type TEXT NOT NULL, crn TEXT NULL, crn_display TEXT NOT NULL DEFAULT '', ref_value TEXT NOT NULL, po TEXT NOT NULL DEFAULT '', archived_at TEXT NOT NULL, archived_by TEXT NOT NULL, archive_reason TEXT NOT NULL)");
function db(): PDO { return $GLOBALS['pdo']; }
function current_user(): ?array { return ['login' => 'joana', 'role' => 'operator']; }
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
require $root . '/app/core/sql_statements.php';

function form(string $company, array $crn, array $po, bool $manual = false): array {
    $d = ['company' => $company, 'pallets' => 1, 'ctn' => 1, 'gross_kg' => '10', 'sh_mode' => $manual ? 'manual' : 'auto', 'crn' => $crn, 'po' => $po];
    if ($manual) { $d['manual_reason'] = 'Stage 2 test manual'; $d['manual_sh_kind'] = 'sequence'; }
    return $d;
}
function store(PDO $pdo, string $sh, array $refs): void {
    $pdo->prepare('INSERT INTO shipments(sh) VALUES(?)')->execute([$sh]);
    foreach ($refs as $r) $pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,?,?,?,?,1,?,?)')
        ->execute([$sh, $r['position'], $r['crn'], $r['typed'] ?? '', $r['po'], $r['ref_type'], $r['ref_value']]);
}
/** The stored active lines in the shape save_shipment() reads them (shipment_active_refs / oldRefs). */
function stored(PDO $pdo, string $sh): array {
    $q = $pdo->prepare('SELECT position,crn,crn_display,po,ref_type,ref_value FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position');
    $q->execute([$sh]); return $q->fetchAll(PDO::FETCH_ASSOC);
}
function set_po_allowed(bool $on): void { $GLOBALS['_settings_cache']['allow_po_without_crn'] = $on ? '1' : '0'; }
function thrown(callable $fn): ?string { try { $fn(); return null; } catch (Throwable $e) { return $e->getMessage(); } }

$GLOBALS['_settings_cache'] = ['sh_prefix' => 'NL', 'allow_po_without_crn' => '1'];
$GLOBALS['_settings_cache']['ref_config'] = (string)json_encode(['mode' => 'sequential', 'segments' => [['t' => 'lit', 'v' => 'CRN'], ['t' => 'num', 'min' => 1, 'max' => null]], 'extra' => true, 'examples' => []]);

// --- 1) change classification (pure) ---
$line = static fn(int $p, string $type, string $value, string $po = ''): array => ['position' => $p, 'ref_type' => $type, 'ref_value' => $value, 'po' => $po, 'crn' => $type === 'po' ? null : $value, 'typed' => $value];
$base = [$line(1, 'crn', 'CRN1', 'PO1'), $line(2, 'po', 'PO-ONLY-2', 'PO-ONLY-2')];
$same = shipment_ref_changes($base, $base);
check('1. identical set: nothing added, nothing lost (PO-only line kept unchanged)', $same === ['added' => [], 'lost' => []]);
check('1. new third line: added, nothing lost', shipment_ref_changes($base, [...$base, $line(3, 'crn', 'CRN3')]) === ['added' => [3], 'lost' => []]);
check('1. PO added to an existing CRN line: correction only, not a loss', shipment_ref_changes([$line(1, 'crn', 'CRN1')], [$line(1, 'crn', 'CRN1', 'PO1')]) === ['added' => [1], 'lost' => []]);
check('1. CRN replaced by another CRN at the same position: lost', shipment_ref_changes([$line(1, 'crn', 'CRN1')], [$line(1, 'crn', 'CRN9')]) === ['added' => [], 'lost' => [1]]);
check('1. PO removed from a CRN line: lost', shipment_ref_changes([$line(1, 'crn', 'CRN1', 'PO1')], [$line(1, 'crn', 'CRN1')]) === ['added' => [], 'lost' => [1]]);
check('1. PO replaced by another PO: lost', shipment_ref_changes([$line(1, 'crn', 'CRN1', 'PO1')], [$line(1, 'crn', 'CRN1', 'PO2')]) === ['added' => [], 'lost' => [1]]);
check('1. line removed: lost', shipment_ref_changes($base, [$base[0]]) === ['added' => [], 'lost' => [2]]);
check('1. PO-only line changed to a CRN line: lost', shipment_ref_changes([$line(2, 'po', 'PO-ONLY-2', 'PO-ONLY-2')], [$line(2, 'crn', 'CRN2')]) === ['added' => [], 'lost' => [2]]);
check('1. a row deleted in the form shifts the next one: both positions are lost', shipment_ref_changes([$line(1, 'crn', 'A'), $line(2, 'crn', 'B')], [$line(1, 'crn', 'B')]) === ['added' => [], 'lost' => [1, 2]]);

// --- 2) validation with the stored references (PO-only line kept when the setting is off) ---
store($pdo, 'NL2600000001', [$line(1, 'crn', 'CRN101', ''), $line(2, 'po', 'PO-ONLY', 'PO-ONLY')]);
$existing = shipment_active_refs($pdo, 'NL2600000001');
set_po_allowed(false);
[$e] = validate_shipment(form('ACME BV', [1 => 'CRN101'], [2 => 'PO-ONLY']), true, $existing);
check('2. setting off: an existing PO-only line is still valid when its SH is edited', $e === []);
[$e] = validate_shipment(form('ACME BV', [1 => 'CRN101'], [2 => 'PO-ONLY']), false, []);
check('2. setting off: the same PO-only line is refused as a NEW shipment', in_array(sprintf(t('err_po_no_ref'), 2), $e, true));
[$e] = validate_shipment(form('ACME BV', [1 => 'CRN101'], [2 => 'PO-OTHER']), true, $existing);
check('2. setting off: changing the PO of an existing PO-only line needs the setting (refused)', in_array(sprintf(t('err_po_no_ref'), 2), $e, true));
[$e, $r24] = validate_shipment(form('ACME BV', [1 => 'CRN101', 2 => 'CRN102'], [2 => 'PO-ONLY']), true, $existing);
check('2. setting off: a PO-only line that gets a CRN is a CRN line now (the PO stays on it, no PO-only error)', $e === [] && $r24[1]['ref_type'] === 'crn' && $r24[1]['po'] === 'PO-ONLY');
[$e] = validate_shipment(form('ACME BV', [1 => 'CRN101', 3 => ''], [3 => 'PO-NEW']), true, $existing);
check('2. setting off: a NEW PO-only line on an edit is still refused', in_array(sprintf(t('err_po_no_ref'), 3), $e, true));
set_po_allowed(true);
$GLOBALS['_settings_cache']['allow_po_without_crn'] = '1';

// --- 3) PO on a CRN line is stored on that line, for every company (it used to be dropped for non-Amazon) ---
[$e, $r] = validate_shipment(form('ACME BV', [1 => 'CRN103'], [1 => ' po-5001 ']));
check('3. PO typed on a non-Amazon CRN line: no error and the PO is kept on the same line', $e === [] && $r[0]['ref_type'] === 'crn' && $r[0]['po'] === 'PO-5001');
store($pdo, 'NL2600000002', $r);
check('3. that PO is now unique in the installation (another SH is refused)', str_contains(thrown(fn() => shipment_refs_assert_available($pdo, validate_shipment(form('Amazon EU', [1 => 'CRN104'], [1 => 'po-5001']))[1], null)) ?? '', 'NL2600000002'));

// --- 4) Amazon: a PO is always required; a manual shipment with no references was the open case ---
[$e] = validate_shipment(form('Amazon EU', [], [], true));
check('4. Amazon manual shipment without any reference: refused (PO required)', in_array(t('err_amazon_po_required'), $e, true));
[$e] = validate_shipment(form('ACME BV', [], [], true));
check('4. non-Amazon manual shipment without references: still allowed', $e === []);
[$e] = validate_shipment(form('Amazon EU', [1 => 'CRN105'], []));
check('4. Amazon CRN without PO: the per-line message is kept (no duplicate message)', in_array(sprintf(t('err_amazon_po'), 1), $e, true) && !in_array(t('err_amazon_po_required'), $e, true));

// --- 5) archival: only the lost lines are copied, with the revision they were issued in ---
$pdo->exec('DELETE FROM shipment_refs_archive');
$oldLines = stored($pdo, 'NL2600000002');
shipment_archive_refs($pdo, 'NL2600000002', $oldLines, [1], 3, 'Replaced by the admin for the test');
$arch = $pdo->query("SELECT * FROM shipment_refs_archive WHERE sh='NL2600000002'")->fetchAll();
check('5. the archived line keeps its CRN, PO, revision, actor and reason', count($arch) === 1 && $arch[0]['ref_value'] === 'CRN103' && $arch[0]['po'] === 'PO-5001' && (int)$arch[0]['rev'] === 3 && $arch[0]['archived_by'] === 'joana' && $arch[0]['archive_reason'] === 'Replaced by the admin for the test');
shipment_archive_refs($pdo, 'NL2600000002', $oldLines, [], 3, 'nothing lost');
check('5. no position lost: nothing archived', (int)$pdo->query("SELECT COUNT(*) FROM shipment_refs_archive")->fetchColumn() === 1);
check('5. archive table has no UNIQUE constraint: the same value can be archived again', (int)$pdo->query("SELECT COUNT(*) FROM shipment_refs_archive WHERE ref_value='CRN103'")->fetchColumn() === 1);
// once the active line is gone (what save_shipment does after archiving), another SH can take the CRN and the PO
$pdo->prepare('DELETE FROM shipment_refs WHERE sh=?')->execute(['NL2600000002']);
check('5. archived CRN and PO are free again for another shipment', thrown(fn() => shipment_refs_assert_available($pdo, validate_shipment(form('Amazon EU', [1 => 'CRN103'], [1 => 'PO-5001']))[1], null)) === null);

// --- 6) a duplicate that gets past the pre-checks is rethrown when it is not a MariaDB duplicate (1062 maps to a message) ---
$pdo->exec("DELETE FROM shipment_refs");
store($pdo, 'NL2600000003', [$line(1, 'crn', 'CRN106', '')]);
$dupError = null;
try { shipment_insert_ref($pdo, 'NL2600000004', ['position' => 1, 'crn' => 'CRN106', 'typed' => 'CRN106', 'po' => '', 'ref_type' => 'crn', 'ref_value' => 'CRN106']); } catch (Throwable $e) { $dupError = $e; }
check('6. SQLite duplicate (not a MariaDB 1062) is not disguised as a user message', $dupError instanceof PDOException);

// --- 7) static guards: the rules that live in save_shipment() (its DB path is in the MariaDB test) ---
$src = (string)file_get_contents($root . '/app/core/shipments.php');
$editStart = strpos($src, 'if($editSh!==null){require_perm(\'shipments.correct\');');
check('7. the correction path checks shipments.correct on the server, before any write', $editStart !== false);
check('7. replacement or removal is refused unless the role is admin', str_contains($src, "t('err_ref_change_admin')") && str_contains($src, "(string)(((current_user())??[])['role']??'')!=='admin'"));
$archivePos = strpos($src, 'shipment_archive_refs($pdo,$editSh');
$deletePos = strpos($src, "DELETE FROM shipment_refs WHERE sh=?')->execute([\$editSh]);");
check('7. removed or replaced lines are archived BEFORE shipment_refs is rewritten', $archivePos !== false && $deletePos !== false && $archivePos < $deletePos);
check('7. no insert into shipment_refs bypasses the 1062 mapping', substr_count($src, 'INSERT INTO shipment_refs(') === 1 && str_contains($src, 'shipment_insert_ref($pdo,$sh,$r);'));
check("7. the PO is no longer dropped on non-Amazon lines", !str_contains($src, "'po'=>\$amazon?\$po:''"));
$mig = (string)file_get_contents($root . '/sql/migrations/024_shipment_refs_archive.sql');
$migSql = (string)preg_replace('/--[^\n]*/', '', $mig); // SQL only, without the comments
check('7. migration 024 is re-runnable (CREATE TABLE IF NOT EXISTS), has no UNIQUE key and no data change', str_contains($migSql, 'CREATE TABLE IF NOT EXISTS shipment_refs_archive') && !preg_match('/UNIQUE|\b(DROP|UPDATE|ALTER|INSERT)\b|(?<!ON )\bDELETE\b/i', $migSql));
$newSrc = (string)file_get_contents($root . '/app/views/new.php');
check('7. correction screen shows the administrator notice (both wordings, by role)', str_contains($newSrc, 'correction-ref-hint') && str_contains($newSrc, "'correction_ref_admin_reason':'correction_ref_admin_only'"));
$shipSrc = (string)file_get_contents($root . '/app/core/shipments.php');
// review fix: the shipment lock is released after the commit, never before it (another writer could enter early)
check('7. every lock release in shipments.php comes after the commit', substr_count($shipSrc, 'RELEASE_LOCK') === 8 /* 4 success paths + 4 error paths */ && substr_count($shipSrc, "\$pdo->commit();\$pdo->query('SELECT RELEASE_LOCK(\"cmr_shipment_write\")');") === 4 && !str_contains($shipSrc, "RELEASE_LOCK(\"cmr_shipment_write\")');\$pdo->commit()"));
// DL-021 (a), invariant I1: a shipment with a first loading is never corrected; mark_loaded keeps the first time
$newViewSrc = (string)file_get_contents($root . '/app/views/new.php');
check('8. first loading is kept (COALESCE in mark_loaded) and blocks correction in save_shipment and the form', str_contains($shipSrc, 'first_loaded_at=COALESCE(first_loaded_at,?)') && str_contains($shipSrc, "!empty(\$old['first_loaded_at'])") && str_contains($newViewSrc, "!empty(\$old['first_loaded_at'])") && !str_contains($shipSrc, 'first_loaded_at=NULL'));
check('8. migration 025 adds first_loaded_at idempotently and only backfills NULL rows', (bool)preg_match('/ADD COLUMN IF NOT EXISTS first_loaded_at/', (string)file_get_contents($root . '/sql/migrations/025_shipment_first_loaded.sql')) && str_contains((string)file_get_contents($root . '/sql/migrations/025_shipment_first_loaded.sql'), 'WHERE s.first_loaded_at IS NULL'));
// DL-021 (d): a PO is never drawn below 7 pt
check('8. PO minimum is 7 pt in the CMR and MiniPDF takes the floor per call', str_contains((string)file_get_contents($root . '/app/core/documents.php'), 'const CMR_PO_MIN_PT = 7.0') && str_contains((string)file_get_contents($root . '/app/core/pdf.php'), 'float $minSize=5.0'));
$docSrc = (string)file_get_contents($root . '/app/core/documents.php');
check('7. CMR prints the PO of any line that has one (no Amazon-only condition left)', str_contains($docSrc, "\$data['po'.\$n]=ref_po_text(\$r);") && !str_contains($docSrc, "\$s['is_amazon']||ref_is_po"));
foreach (['err_amazon_po_required', 'err_ref_change_admin', 'err_ref_change_reason', 'err_ref_in_use', 'correction_ref_admin_only', 'correction_ref_admin_reason'] as $k) {
    $ok = true;
    foreach (['en', 'pt', 'nl'] as $lang) { $L = require $root . "/lang/$lang.php"; if (!isset($L[$k]) || trim((string)$L[$k]) === '') $ok = false; }
    check("7. message $k exists in en, pt and nl", $ok);
}

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILING\n";
exit($fail === 0 ? 0 : 1);
