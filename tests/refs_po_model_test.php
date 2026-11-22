<?php
declare(strict_types=1);
// Stage 1 of the CRN/PO reference model (plan FNCTRL_PLANO_TECNICO_REFERENCIAS.md, sections 3, 6.1 and 7.1).
// Runs the real validate_shipment() and shipment_refs_assert_available() against SQLite. The shipment_refs DDL
// below is an SQLite translation of sql/migrations/023_crn_po_model.sql (generated po_key, UNIQUE keys).
// MariaDB 11.8 is NOT exercised here: the migration is only checked statically (see the last section).
// Run alone: php tests/refs_po_model_test.php   (never via bin/run-tests.php on real data)
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
if (!extension_loaded('pdo_sqlite')) { echo "SKIP refs PO model test (pdo_sqlite not available)\n"; exit(0); }

final class PoModelSqlitePdo extends PDO {
    public static function tr(string $q): string {
        $q = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $q);
        $q = str_replace(' FOR UPDATE', '', $q);
        $q = preg_replace('/ON DUPLICATE KEY UPDATE setting_value=VALUES\(setting_value\)/', 'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value', $q);
        return (string)$q;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare(self::tr($query), $options); }
    public function exec(string $statement): int|false { return parent::exec(self::tr($statement)); }
}
$pdo = new PoModelSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT, description TEXT)');
$pdo->exec('CREATE TABLE history(event_id TEXT, ts TEXT, user_login TEXT, sh TEXT, event_type TEXT, previous_value TEXT, new_value TEXT, revision INT, source TEXT, details TEXT, ip_address TEXT)');
$pdo->exec('CREATE TABLE shipments(sh TEXT PRIMARY KEY, sh_mode TEXT NOT NULL DEFAULT "auto")');
$pdo->exec("CREATE TABLE shipment_refs(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT NOT NULL, position INT NOT NULL, crn TEXT NOT NULL, crn_display TEXT NOT NULL DEFAULT '', po TEXT NOT NULL DEFAULT '', active INT NOT NULL DEFAULT 1, ref_type TEXT NOT NULL DEFAULT 'crn' CHECK(ref_type IN ('crn','other','po')), ref_value TEXT NOT NULL, crn_unique TEXT GENERATED ALWAYS AS (CASE WHEN ref_type='crn' THEN ref_value END) STORED, po_key TEXT GENERATED ALWAYS AS (CASE WHEN po<>'' THEN UPPER(TRIM(po)) END) STORED)");
$pdo->exec('CREATE UNIQUE INDEX uq_crn_new ON shipment_refs(crn_unique)');
$pdo->exec('CREATE UNIQUE INDEX uq_sh_position ON shipment_refs(sh, position)');
$pdo->exec('CREATE UNIQUE INDEX uq_po_key ON shipment_refs(po_key)');
function db(): PDO { return $GLOBALS['pdo']; }
function current_user(): ?array { return null; }
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
require $root . '/app/core/sql_statements.php';

/** Same INSERT as save_shipment() (app/core/shipments.php). */
function store_refs(PDO $pdo, string $sh, array $refs): void {
    foreach ($refs as $r) $pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,?,?,?,?,1,?,?)')
        ->execute([$sh, $r['position'], $r['crn'], $r['typed'] ?? $r['crn_display'], $r['po'], $r['ref_type'], $r['ref_value']]);
}
/** Refs produced by validate_shipment() for a form; fails the test if the form is invalid. */
function refs_of(array $d): array { [$errors, $refs] = validate_shipment($d); if ($errors) throw new RuntimeException('invalid form: ' . implode(' ', $errors)); return $refs; }
function form(string $company, array $crn, array $po): array { return ['company' => $company, 'pallets' => 1, 'ctn' => 1, 'gross_kg' => '10', 'sh_mode' => 'auto', 'crn' => $crn, 'po' => $po]; }
/** Returns the exception message, or null when the call succeeds. */
function thrown(callable $fn): ?string { try { $fn(); return null; } catch (Throwable $e) { return $e->getMessage(); } }
/** A refused insert must leave nothing behind: the whole attempt runs in a transaction that is always rolled back. */
function insert_fails(PDO $pdo, callable $fn): bool {
    $pdo->beginTransaction();
    try { $fn(); return false; } catch (PDOException) { return true; } finally { $pdo->rollBack(); }
}
function set_po_allowed(bool $on): void { $GLOBALS['_settings_cache']['allow_po_without_crn'] = $on ? '1' : '0'; }

// --- 0) learn the installation's CRN format once from its own shipments (same route as v140) ---
$pdo->exec("DELETE FROM shipments"); $pdo->exec("DELETE FROM shipment_refs");
foreach (['NL2610370001' => '2610NNR370001', 'NL2611370011' => '2611NNR370011', 'NL2611370012' => '2611NNR370012'] as $sh => $crn) {
    $pdo->prepare('INSERT INTO shipments(sh,sh_mode) VALUES(?,?)')->execute([$sh, 'auto']);
    $pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,ref_type,ref_value) VALUES(?,?,?,?,?,?)')->execute([$sh, 1, $crn, $crn, 'crn', $crn]);
}
$GLOBALS['_settings_cache'] = ['sh_prefix' => 'NL'];
$cfg = ref_config();
check('CRN format learned from the installation (reference mode)', $cfg['mode'] === 'reference');
set_po_allowed(false);

// --- 1) validation of the reference rows ---
[$e, $refs] = validate_shipment(form('ACME BV', [1 => '2612NNR370101'], []));
check('CRN only: no errors, one crn row, no PO', $e === [] && $refs[0]['ref_type'] === 'crn' && $refs[0]['po'] === '');

[$e, $refs] = validate_shipment(form('Amazon EU', [1 => '2612NNR370102'], [1 => 'po-1001']));
check('Amazon CRN + PO: same row, PO normalized to upper case', $e === [] && $refs[0]['ref_type'] === 'crn' && $refs[0]['po'] === 'PO-1001');

[$e] = validate_shipment(form('Amazon EU', [1 => '2612NNR370103'], []));
check('Amazon CRN without PO is still rejected', in_array(sprintf(t('err_amazon_po'), 1), $e, true));

[$e] = validate_shipment(form('ACME BV', [1 => '2612NNR370104'], [2 => '4500001']));
check('PO without CRN is rejected while allow_po_without_crn = 0 (default, unchanged behaviour)', in_array(sprintf(t('err_po_no_ref'), 2), $e, true));

set_po_allowed(true);
[$e, $refs] = validate_shipment(form('ACME BV', [1 => '2612NNR370105', 2 => ''], [2 => '4500002']));
$poLine = $refs[1] ?? [];
check('PO without CRN allowed: own line, ref_type po, ref_value = PO, crn = PO-<po>', $e === [] && ($poLine['ref_type'] ?? '') === 'po' && $poLine['ref_value'] === '4500002' && $poLine['crn'] === 'PO-4500002' && $poLine['po'] === '4500002');

[$e] = validate_shipment(form('ACME BV', [], [1 => '4500003']));
check('PO alone as the first reference is rejected (it cannot define the SH)', in_array(t('err_po_first'), $e, true));

[$e] = validate_shipment(form('ACME BV', [1 => '2612NNR370106', 2 => ''], [2 => str_repeat('9', 41)]));
check('PO-only longer than 40 characters is rejected', in_array(sprintf(t('err_ref_length'), 2), $e, true));

[$e] = validate_shipment(form('Amazon EU', [1 => '2612NNR370107', 2 => '2612NNR370108'], [1 => 'PO-2002', 2 => 'po-2002']));
check('same PO twice in one form is rejected (case-insensitive)', in_array(t('err_duplicate_po'), $e, true));

[$e] = validate_shipment(form('ACME BV', [1 => '2612NNR370109', 2 => '2612NNR370109'], []));
check('same CRN twice in one form is rejected', in_array(t('err_duplicate_crn'), $e, true));

// --- 2) ownership checks and the UNIQUE barriers ---
// SH NL2612370102 holds CRN 2612NNR370102 with PO-1001 (Amazon line); SH NL2612370104 holds a PO-only line 4500002.
store_refs($pdo, 'NL2612370102', refs_of(form('Amazon EU', [1 => '2612NNR370102'], [1 => 'po-1001'])));
set_po_allowed(true);
store_refs($pdo, 'NL2612370104', refs_of(form('ACME BV', [1 => '2612NNR370104'], [2 => '4500002'])));

$crnOwner = thrown(fn() => shipment_refs_assert_available($pdo, refs_of(form('Amazon EU', [1 => '2612NNR370102'], [1 => 'PO-9999'])), null));
check('duplicate CRN, different SH: rejected with the owner', $crnOwner === str_replace('{sh}', 'NL2612370102', t('err_crn_owner')));
if ($crnOwner !== str_replace('{sh}', 'NL2612370102', t('err_crn_owner'))) echo "  got: " . var_export($crnOwner, true) . "\n";
$poOwner = thrown(fn() => shipment_refs_assert_available($pdo, refs_of(form('Amazon EU', [1 => '2612NNR370150'], [1 => 'PO-1001'])), null));
check('duplicate PO (CRN line), different SH: rejected with the owner', $poOwner === str_replace('{sh}', 'NL2612370102', t('err_po_owner')));
$poOnlyOwner = thrown(fn() => shipment_refs_assert_available($pdo, refs_of(form('ACME BV', [1 => '2612NNR370151', 2 => ''], [2 => '4500002'])), null));
check('duplicate PO-only, different SH: rejected with the owner', $poOnlyOwner === str_replace('{sh}', 'NL2612370104', t('err_po_owner')));
check('same SH on edit: its own CRN and PO are not a conflict', thrown(fn() => shipment_refs_assert_available($pdo, refs_of(form('Amazon EU', [1 => '2612NNR370102'], [1 => 'PO-1001'])), 'NL2612370102')) === null);

check('DB barrier: same CRN in another SH is refused by uq_crn_new', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370150', refs_of(form('ACME BV', [1 => '2612NNR370102'], [])))));
check('DB barrier: same PO in another SH (CRN line) is refused by uq_po_key', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370150', refs_of(form('Amazon EU', [1 => '2612NNR370160'], [1 => 'PO-1001'])))));
check('DB barrier: same PO-only in another SH is refused by uq_po_key', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370150', refs_of(form('ACME BV', [1 => '2612NNR370161', 2 => ''], [2 => '4500002'])))));
// No transaction in this emulation: the first row of this SH is inserted before the second one fails, so it is removed here.
check('DB barrier: same PO twice in one SH is refused by uq_po_key', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370170', [
    ['position' => 1, 'crn' => 'A', 'typed' => 'A', 'po' => '5000', 'ref_type' => 'crn', 'ref_value' => 'A'],
    ['position' => 2, 'crn' => 'PO-5000', 'typed' => '5000', 'po' => '5000', 'ref_type' => 'po', 'ref_value' => '5000'],
])));
$pdo->prepare('DELETE FROM shipment_refs WHERE sh=?')->execute(['NL2612370170']);

// --- 3) association and dissociation (an edit replaces the rows of its SH) ---
$pdo->prepare('DELETE FROM shipment_refs WHERE sh=?')->execute(['NL2612370102']);
store_refs($pdo, 'NL2612370102', refs_of(form('ACME BV', [1 => '2612NNR370102'], [])));   // PO removed from the CRN line
check('dissociated PO is free: another SH can take it', thrown(fn() => shipment_refs_assert_available($pdo, refs_of(form('Amazon EU', [1 => '2612NNR370150'], [1 => 'PO-1001'])), null)) === null);
store_refs($pdo, 'NL2612370150', refs_of(form('Amazon EU', [1 => '2612NNR370150'], [1 => 'PO-1001'])));
check('the PO now belongs to the new SH only (1:1 association moved)', thrown(fn() => shipment_refs_assert_available($pdo, refs_of(form('Amazon EU', [1 => '2612NNR370199'], [1 => 'PO-1001'])), null)) === str_replace('{sh}', 'NL2612370150', t('err_po_owner')));

// --- 4) historical records: legacy rows (no PO) keep working with the new keys ---
$legacyOk = true;
foreach (['LEGACY-A', 'LEGACY-B'] as $i => $v) {
    try { $pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,?,?,?,?,1,?,?)')->execute(['NL2000000' . $i, 1, $v, $v, '', 'crn', $v]); }
    catch (PDOException) { $legacyOk = false; }
}
check('legacy rows without PO do not collide on po_key (NULL is not unique)', $legacyOk && (int)$pdo->query("SELECT COUNT(*) FROM shipment_refs WHERE po_key IS NULL AND sh LIKE 'NL2000000%'")->fetchColumn() === 2);

// --- 5) simultaneous registrations ---
// Two writers pass the pre-check at the same time only if they skip GET_LOCK('cmr_shipment_write'); save_shipment() takes
// that lock first and the UNIQUE keys above refuse the second insert. The concurrent behaviour is NOT exercised here.

// --- 6) static checks of migration 023 and its translations ---
$sql = (string)file_get_contents($root . '/sql/migrations/023_crn_po_model.sql');
$statements = sql_split_statements($sql, '', '023_crn_po_model.sql');
check('migration 023 splits into 4 statements', count($statements) === 4);
check('ADD COLUMN and ADD UNIQUE KEY use IF NOT EXISTS (re-execution safe)', str_contains($sql, 'ADD COLUMN IF NOT EXISTS po_key') && str_contains($sql, 'ADD UNIQUE KEY IF NOT EXISTS uq_po_key'));
check("ENUM keeps 'crn' and 'other' and adds 'po'", str_contains($sql, "ENUM('crn','other','po')"));
check('no CHECK constraint in the migration (IF NOT EXISTS for constraints is unconfirmed)', !preg_match('/\bCHECK\s*\(/i', $sql));
check("allow_po_without_crn defaults to '0'", str_contains($sql, "'allow_po_without_crn', '0'"));
foreach (['en', 'pt', 'nl'] as $lang) {
    $L = require "$root/lang/$lang.php";
    $missing = array_values(array_filter(['err_duplicate_po', 'err_po_first', 'err_po_owner'], static fn(string $k): bool => !isset($L[$k])));
    check("translations in $lang.php: " . ($missing ? 'missing ' . implode(',', $missing) : 'all keys present'), $missing === []);
}

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILING\n";
exit($fail === 0 ? 0 : 1);
