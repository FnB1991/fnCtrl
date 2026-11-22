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
$pdo->exec("CREATE TABLE shipment_refs(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT NOT NULL, position INT NOT NULL, crn TEXT NULL, crn_display TEXT NOT NULL DEFAULT '', po TEXT NOT NULL DEFAULT '', active INT NOT NULL DEFAULT 1, ref_type TEXT NOT NULL DEFAULT 'crn' CHECK(ref_type IN ('crn','other','po')), ref_value TEXT NOT NULL, crn_unique TEXT GENERATED ALWAYS AS (CASE WHEN ref_type='crn' THEN ref_value END) STORED, po_key TEXT GENERATED ALWAYS AS (CASE WHEN po<>'' THEN UPPER(TRIM(po)) END) STORED)");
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
check('PO without CRN allowed: own line, ref_type po, crn NULL, no CRN text, ref_value and po = PO', $e === [] && ($poLine['ref_type'] ?? '') === 'po' && array_key_exists('crn', $poLine) && $poLine['crn'] === null && $poLine['typed'] === '' && $poLine['ref_value'] === '4500002' && $poLine['po'] === '4500002');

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

// --- 4b) CRN/PO model, adjustment: a PO-only line is crn NULL, never an artificial CRN ---
set_po_allowed(true);
[$e, $r2] = validate_shipment(form('Amazon EU', [1 => '2612NNR370180'], [1 => ' po-7001 ']));
store_refs($pdo, 'NL2612370180', $r2);
check('2. CRN and PO on the same line; PO normalized (trim, upper case)', $e === [] && $r2[0]['ref_type'] === 'crn' && $r2[0]['po'] === 'PO-7001' && $pdo->query("SELECT po_key FROM shipment_refs WHERE sh='NL2612370180'")->fetchColumn() === 'PO-7001');
check('7. same PO written lower case or padded in another SH is refused by uq_po_key', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370181', refs_of(form('Amazon EU', [1 => '2612NNR370181'], [1 => 'po-7001 '])))));
check('7. separators are kept: "PO 7001" is a different PO from "PO-7001" (normalization rule still pending)', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370181', refs_of(form('Amazon EU', [1 => '2612NNR370191'], [1 => 'PO 7001']))))  === false);

[$e, $r3] = validate_shipment(form('ACME BV', [1 => '2612NNR370182', 2 => ''], [2 => 'PO-7002']));
store_refs($pdo, 'NL2612370182', $r3);
$poOnlyRow = $pdo->query("SELECT * FROM shipment_refs WHERE sh='NL2612370182' AND ref_type='po'")->fetch();
check('1. PO-only line stored with crn NULL, crn_display empty, ref_value and po = PO', $e === [] && $poOnlyRow !== false && $poOnlyRow['crn'] === null && $poOnlyRow['crn_display'] === '' && $poOnlyRow['ref_value'] === 'PO-7002' && $poOnlyRow['po'] === 'PO-7002');
check('1. no artificial identifier (PO-, NOCRN-, hash) exists on any PO-only line', (int)$pdo->query("SELECT COUNT(*) FROM shipment_refs WHERE ref_type='po' AND (crn IS NOT NULL OR crn_display <> '')")->fetchColumn() === 0);

check('4. same PO as a PO-only line and as a CRN line (other SH) is refused', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370184', refs_of(form('Amazon EU', [1 => '2612NNR370184'], [1 => 'PO-7002'])))));
check('4. same PO as a CRN line and as a PO-only line (other SH) is refused', insert_fails($pdo, fn() => store_refs($pdo, 'NL2612370183', refs_of(form('ACME BV', [1 => '2612NNR370183', 2 => ''], [2 => 'PO-7001'])))));

[$e4, $r4] = validate_shipment(form('ACME BV', [1 => '2612NNR370185'], [1 => '']));
[$e5, $r5] = validate_shipment(form('ACME BV', [1 => '2612NNR370186'], []));
store_refs($pdo, 'NL2612370185', $r4);
store_refs($pdo, 'NL2612370186', $r5);
check('6. empty PO string and missing PO are both "no PO": no error, po empty', $e4 === [] && $e5 === [] && $r4[0]['po'] === '' && $r5[0]['po'] === '');
check('6. two lines without PO do not collide (NULL po_key is not unique)', (int)$pdo->query("SELECT COUNT(*) FROM shipment_refs WHERE sh IN ('NL2612370185','NL2612370186') AND po_key IS NULL")->fetchColumn() === 2);
check('6. NULL po is refused by the column; the application never writes NULL', insert_fails($pdo, fn() => $pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,?,?,?,?,1,?,?)')->execute(['NL2612370187', 1, 'X-1', 'X-1', null, 'crn', 'X-1'])));

check('8. editing a PO-only line keeps its PO (same SH is not a conflict)', thrown(fn() => shipment_refs_assert_available($pdo, refs_of(form('ACME BV', [1 => '2612NNR370182', 2 => ''], [2 => 'PO-7002'])), 'NL2612370182')) === null);

$crnLine = ['ref_type' => 'crn', 'crn' => '2612NNR370180', 'crn_display' => '2612NNR370180', 'ref_value' => '2612NNR370180', 'po' => 'PO-7001'];
$poLineRead = ['ref_type' => 'po', 'crn' => null, 'crn_display' => '', 'ref_value' => 'PO-7002', 'po' => 'PO-7002'];
$legacyLine = ['ref_type' => 'crn', 'crn' => 'LEG-1', 'crn_display' => '', 'ref_value' => 'LEG-1', 'po' => ''];
check('10. PO-only line: CRN text empty, label "PO <value>", PO text = value', ref_crn_text($poLineRead) === '' && ref_label($poLineRead) === 'PO PO-7002' && ref_po_text($poLineRead) === 'PO-7002');
check('10. CRN line: CRN text, PO text and label kept apart', ref_crn_text($crnLine) === '2612NNR370180' && ref_po_text($crnLine) === 'PO-7001' && ref_label($crnLine) === '2612NNR370180');
check('9. legacy line without display text falls back to the reference value', ref_crn_text($legacyLine) === 'LEG-1');
check('9. legacy line with no crn value (NULL) gives empty text, not a warning', ref_crn_text(['ref_type' => 'crn', 'crn' => null, 'crn_display' => null, 'ref_value' => null]) === '');
$loadingSrc = (string)file_get_contents($root . '/app/views/loading.php');
$documentsSrc = (string)file_get_contents($root . '/app/core/documents.php');
$detailSrc = (string)file_get_contents($root . '/app/views/detail.php');
$newSrc = (string)file_get_contents($root . '/app/views/new.php');
check('10. loading list shows a PO-only line as "PO <value>", not as a CRN', str_contains($loadingSrc, "CONCAT('PO ', r.ref_value)"));
$refsLabelSrc = (string)file_get_contents(dirname(__DIR__) . '/app/core/references.php');
check('10. CMR and label read lines through the helpers (PO-only gives no CRN)', str_contains($documentsSrc, 'ref_crn_text($r)') && str_contains($documentsSrc, 'label_ref_text($r, $amazon)') && str_contains($documentsSrc, 'ref_is_po($r)') && (bool)preg_match('/function label_ref_text\(.*?ref_is_po\(\$r\)\).*?ref_label\(\$r\)/s', $refsLabelSrc));
check('10. detail and the edit form read lines through the helpers', str_contains($detailSrc, 'ref_crn_text($r)') && str_contains($newSrc, 'ref_is_po($r)'));
$artificial = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'php' && preg_match("/'(PO|NOCRN)-'\s*\./", (string)file_get_contents($file->getPathname()))) $artificial[] = $file->getFilename();
}
check('no code builds an artificial PO- or NOCRN- identifier', $artificial === []);

// --- 5) simultaneous registrations ---
// Two writers pass the pre-check at the same time only if they skip GET_LOCK('cmr_shipment_write'); save_shipment() takes
// that lock first and the UNIQUE keys above refuse the second insert. The concurrent behaviour is NOT exercised here.

// --- 6) static checks of migration 023 and its translations ---
$sql = (string)file_get_contents($root . '/sql/migrations/023_crn_po_model.sql');
$statements = sql_split_statements($sql, '', '023_crn_po_model.sql');
check('migration 023 splits into 5 statements', count($statements) === 5);
check('crn is NULLable for PO-only lines (MODIFY crn VARCHAR(60) NULL)', str_contains($sql, 'MODIFY crn VARCHAR(60) NULL'));
check('ADD COLUMN and ADD UNIQUE KEY use IF NOT EXISTS (re-execution safe)', str_contains($sql, 'ADD COLUMN IF NOT EXISTS po_key') && str_contains($sql, 'ADD UNIQUE KEY IF NOT EXISTS uq_po_key'));
check("ENUM keeps 'crn' and 'other' and adds 'po'", str_contains($sql, "ENUM('crn','other','po')"));
check('no CHECK constraint in the migration (IF NOT EXISTS for constraints is unconfirmed)', !preg_match('/\bCHECK\s*\(/i', $sql));
check("allow_po_without_crn defaults to '0'", str_contains($sql, "'allow_po_without_crn', '0'"));
foreach (['en', 'pt', 'nl'] as $lang) {
    $L = require "$root/lang/$lang.php";
    $missing = array_values(array_filter(['err_duplicate_po', 'err_po_first', 'err_po_owner'], static fn(string $k): bool => !isset($L[$k])));
    check("translations in $lang.php: " . ($missing ? 'missing ' . implode(',', $missing) : 'all keys present'), $missing === []);
}

// --- 7) interface: PO-only stays visible and editable in the form, and the CMR preview lists it as a PO
// (static checks here; the browser run with Chromium is documented in the delivery, it is not part of this suite)
$shipFormJs = (string)file_get_contents($root . '/public/assets/shipment-form.js');
$appJs = (string)file_get_contents($root . '/public/assets/app.js');
check('form: a PO-only line keeps its PO field (data-po-only on the row, read by both scripts)', str_contains($newSrc, 'data-po-only="1"') && str_contains($shipFormJs, "row.dataset.poOnly==='1'") && str_contains($appJs, "pr?.dataset.poOnly==='1'"));
check('form: the allow_po_without_crn flag reaches both scripts', str_contains($newSrc, 'data-allow-po-only=') && str_contains($shipFormJs, 'cfg.allowPoOnly') && str_contains($appJs, '[data-allow-po-only]'));
check('form: the CMR preview lists a PO-only line as "PO <value>", never as a CRN', str_contains($shipFormJs, "'PO '+poText"));
$nodeCheck = trim((string)shell_exec('command -v node 2>/dev/null'));
if ($nodeCheck === '') {
    echo "SKIP node --check of the form scripts (node not available)\n";
} else {
    foreach (['shipment-form.js', 'app.js'] as $js) {
        exec(escapeshellarg($nodeCheck) . ' --check ' . escapeshellarg($root . '/public/assets/' . $js) . ' 2>&1', $out, $code);
        check("node --check public/assets/$js", $code === 0);
    }
}

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILING\n";
exit($fail === 0 ? 0 : 1);
