<?php
declare(strict_types=1);
// Stage 2 of the CRN/PO reference model, against a real MariaDB 11.8 server (GET_LOCK, FOR UPDATE, UNIQUE keys, the
// whole save_shipment() transaction). Not part of the SQLite-only suite: it runs only when the three variables below are
// set, and it never touches a database that it did not create in this run.
//
//   FN_TEST_MARIADB_DSN   e.g. mysql:host=127.0.0.1;port=3306;charset=utf8mb4   (no dbname)
//   FN_TEST_MARIADB_USER  a test user with CREATE, DROP, ALTER, INDEX, REFERENCES, TRIGGER on fnctrl_test_* only
//   FN_TEST_MARIADB_PASS  its password
//
// Run on the WSL test server only:  php tests/crn_po_stage2_mariadb_test.php
// Databases are named fnctrl_test_s2a_<random> and fnctrl_test_s2b_<random> (two independent installations) and are
// dropped at the end. Nothing else on the server is read or changed.
$root = dirname(__DIR__);

// ---------------------------------------------------------------- worker mode (concurrency scenario)
if (($argv[1] ?? '') === '--worker') {
    $GLOBALS['__worker'] = true;
} else {
    $GLOBALS['__worker'] = false;
}

$dsn = (string)getenv('FN_TEST_MARIADB_DSN');
if ($dsn === '') {
    if (!$GLOBALS['__worker']) echo "SKIP crn_po stage 2 MariaDB test (FN_TEST_MARIADB_DSN not set; run it on the WSL test server)\n";
    exit(0);
}
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) { $fail++; if ($detail !== '') echo "     detalhe: $detail\n"; } }

$GLOBALS['T'] = require $root . '/lang/en.php';
$T = $GLOBALS['T'];

// ---------------------------------------------------------------- connection, stubs for the session layer
function test_pdo(string $dbname): PDO {
    $user = (string)getenv('FN_TEST_MARIADB_USER');
    $pass = (string)getenv('FN_TEST_MARIADB_PASS');
    $base = rtrim((string)getenv('FN_TEST_MARIADB_DSN'), ';');
    // an empty $dbname connects without a default database: the test user needs no privilege on the mysql schema
    $pdo = new PDO($dbname === '' ? $base : $base . ';dbname=' . $dbname, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    return $pdo;
}
function use_db(PDO $pdo): void { $GLOBALS['TEST_PDO'] = $pdo; unset($GLOBALS['_settings_cache']); }
function db(): PDO { return $GLOBALS['TEST_PDO']; }
function current_user(): ?array { return $GLOBALS['test_user'] ?? null; }
function require_perm(string $perm): array {
    $u = $GLOBALS['test_user'] ?? null;
    if ($u === null || !in_array($perm, $GLOBALS['test_perms'] ?? [], true)) throw new RuntimeException('forbidden: ' . $perm);
    return $u;
}
function as_user(string $login, string $role, array $perms): void {
    $GLOBALS['test_user'] = ['id' => 1, 'login' => $login, 'role' => $role, 'display_name' => $login];
    $GLOBALS['test_perms'] = $perms;
}
$OPERATOR = ['shipments.view', 'shipments.create', 'shipments.correct', 'loading.view', 'loading.confirm'];
$ADMIN = [...$OPERATOR, 'admin.settings'];

require $root . '/app/core/helpers.php';
require $root . '/app/core/customer_quality.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
require $root . '/app/core/sql_statements.php';

// ---------------------------------------------------------------- disposable installations
/** The only database names this test may create or drop. */
function is_test_install_name(string $name): bool {
    return preg_match('/^fnctrl_test_s2[ab]_[0-9a-f]{8}$/', $name) === 1;
}
/**
 * Creates a disposable database with the repository schema and the migrations of this checkout (010 and later).
 * The name is registered in $registry as soon as CREATE DATABASE succeeds, before the schema or any migration runs,
 * so a failure halfway through still leaves the database on the cleanup list.
 * @param array<string,true> $registry
 */
function create_test_install(string $name, array &$registry): PDO {
    if (!is_test_install_name($name)) throw new LogicException('refusing to create ' . $name);
    $admin = test_pdo('');
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $registry[$name] = true;
    $pdo = test_pdo($name);
    $mode = sql_session_mode($pdo);
    foreach (sql_split_statements((string)file_get_contents(dirname(__DIR__) . '/sql/schema.sql'), $mode, 'schema.sql') as $st) $pdo->exec($st->sql);
    $files = glob(dirname(__DIR__) . '/sql/migrations/*.sql') ?: [];
    sort($files, SORT_STRING);
    foreach ($files as $f) {
        $version = basename($f);
        if ((int)substr($version, 0, 3) < 10) continue; // 001-009 are part of schema.sql
        foreach (sql_split_statements((string)file_get_contents($f), $mode, $version) as $st) $pdo->exec($st->sql);
    }
    return $pdo;
}
function drop_test_install(string $name): void {
    if (!is_test_install_name($name)) throw new LogicException('refusing to drop ' . $name);
    test_pdo('')->exec("DROP DATABASE IF EXISTS `$name`");
}
/**
 * One cleanup pass over a copy of the registry taken at the start: each database is tried once, a name leaves the
 * registry only after drop_test_install() returned without an exception, and one failure does not stop the others.
 * @param array<string,true> $registry
 * @return int number of databases that could not be dropped (they stay registered for the next pass)
 */
function cleanup_test_installs(array &$registry, string $phase): int {
    $failures = 0;
    foreach (array_keys($registry) as $name) {
        try {
            drop_test_install($name);
            unset($registry[$name]);
            echo "cleanup ($phase): dropped $name\n";
        } catch (Throwable $e) {
            $failures++;
            echo "FAIL cleanup ($phase) of $name: " . $e->getMessage() . "\n";
        }
    }
    return $failures;
}

/** A complete form for save_shipment(); $over replaces fields. */
function base_form(array $over = []): array {
    return array_replace([
        'company' => 'Acme Test BV', 'street' => 'Teststraat 1', 'postcode_city' => '1000 AA Amsterdam', 'country' => 'Netherlands',
        'country_iso' => 'NL', 'pallets' => 1, 'ctn' => 1, 'gross_kg' => '10', 'net_kg_manual' => '', 'goods' => 'Computer Parts',
        'instructions' => 'Keep dry!', 'planned_carrier' => '', 'cmr_date' => date('Y-m-d'), 'sh_mode' => 'auto',
        'crn' => [], 'po' => [], 'correction_reason' => 'Correcao de teste do estudo',
    ], $over);
}
/** @return array{ok:bool,sh:string,err:string} */
function attempt(callable $fn): array {
    try { return ['ok' => true, 'sh' => (string)$fn(), 'err' => '']; }
    catch (Throwable $e) { return ['ok' => false, 'sh' => '', 'err' => $e->getMessage()]; }
}
function refs_rows(PDO $pdo, string $sh): array {
    $q = $pdo->prepare('SELECT position,ref_type,ref_value,po,active FROM shipment_refs WHERE sh=? ORDER BY position, id');
    $q->execute([$sh]); return $q->fetchAll();
}
function scalar(PDO $pdo, string $sql, array $args = []): mixed { $q = $pdo->prepare($sql); $q->execute($args); return $q->fetchColumn(); }

// ---------------------------------------------------------------- worker: one concurrent creation
if ($GLOBALS['__worker']) {
    [, , $workerDb, $workerCrn, $workerTag] = $argv;
    use_db(test_pdo($workerDb));
    as_user('worker-' . $workerTag, 'operator', $OPERATOR);
    $r = attempt(fn() => save_shipment(base_form(['company' => 'Race Test BV', 'crn' => [1 => $workerCrn]])));
    echo ($r['ok'] ? 'OK' : 'ERR:' . $r['err']) . "\n";
    exit(0);
}

// ---------------------------------------------------------------- cleanup registry (main process only)
// Registered after the worker block, so the workers never run it. It retries every database still registered: one
// whose DROP failed in the finally below, or any left behind when a fatal error skips the finally.
/** @var array<string,true> $created */
$created = [];
register_shutdown_function(static function () use (&$created): void {
    if ($created !== []) cleanup_test_installs($created, 'shutdown');
});

// ---------------------------------------------------------------- scenarios
$dbA = 'fnctrl_test_s2a_' . bin2hex(random_bytes(4));
$dbB = 'fnctrl_test_s2b_' . bin2hex(random_bytes(4));
try {
    $pdoA = create_test_install($dbA, $created);
    $pdoB = create_test_install($dbB, $created);
    foreach ([$pdoA, $pdoB] as $p) {
        use_db($p);
        save_setting('ref_config', (string)json_encode(['mode' => 'sequential', 'segments' => [['t' => 'lit', 'v' => 'CRN'], ['t' => 'num', 'min' => 1, 'max' => null]], 'extra' => true, 'examples' => []]));
        save_setting('allow_po_without_crn', '0');
    }

    // S1: CRN and PO on the same row (Amazon), PO normalized
    use_db($pdoA); as_user('joana', 'operator', $OPERATOR);
    $s1 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon EU', 'crn' => [1 => 'CRN900001'], 'po' => [1 => ' po-s2-1 ']])));
    check('S1 Amazon CRN + PO saved on one row', $s1['ok']);
    $rows = $s1['ok'] ? refs_rows($pdoA, $s1['sh']) : [];
    check('S1 the row carries the CRN and the normalized PO', count($rows) === 1 && $rows[0]['ref_type'] === 'crn' && $rows[0]['po'] === 'PO-S2-1' && $rows[0]['active'] == 1);

    // S2: PO-only line: refused while disabled, accepted when enabled, kept when disabled again
    $s2new = attempt(fn() => save_shipment(base_form(['crn' => [1 => 'CRN900002', 2 => ''], 'po' => [2 => 'PO-S2-2']])));
    check('S2 PO-only refused while the setting is off', !$s2new['ok'] && str_contains($s2new['err'], sprintf($T['err_po_no_ref'], 2)));
    save_setting('allow_po_without_crn', '1');
    $s2 = attempt(fn() => save_shipment(base_form(['crn' => [1 => 'CRN900002', 2 => ''], 'po' => [2 => 'PO-S2-2']])));
    check('S2 PO-only accepted when enabled', $s2['ok']);
    save_setting('allow_po_without_crn', '0');
    $s2edit = attempt(fn() => save_shipment(base_form(['crn' => [1 => 'CRN900002', 2 => ''], 'po' => [2 => 'PO-S2-2'], 'correction_reason' => 'Mesma linha, so o texto']), $s2['sh']));
    check('S2 existing PO-only line stays valid after the setting is turned off (edit with no change)', $s2edit['ok']);

    // S3: duplicate CRN and duplicate PO across shipments are refused, and the refused save leaves nothing behind
    $shCount = (int)scalar($pdoA, "SELECT COUNT(*) FROM shipments");
    $palletCount = (int)scalar($pdoA, "SELECT COUNT(*) FROM pallets");
    $s3crn = attempt(fn() => save_shipment(base_form(['company' => 'Other BV', 'crn' => [1 => 'CRN900001']])));
    check('S3 duplicate CRN in another SH refused with the owner', !$s3crn['ok'] && $s3crn['err'] === str_replace('{sh}', $s1['sh'], $T['err_crn_owner']));
    $s3po = attempt(fn() => save_shipment(base_form(['company' => 'Other BV', 'crn' => [1 => 'CRN900003'], 'po' => [1 => 'PO-S2-1']])));
    check('S3 duplicate PO (CRN line) in another SH refused with the owner', !$s3po['ok'] && $s3po['err'] === str_replace('{sh}', $s1['sh'], $T['err_po_owner']));
    check('S3 refused saves leave no shipment, reference or pallet behind', (int)scalar($pdoA, "SELECT COUNT(*) FROM shipments") === $shCount && (int)scalar($pdoA, "SELECT COUNT(*) FROM pallets") === $palletCount && (int)scalar($pdoA, "SELECT COUNT(*) FROM shipment_refs WHERE crn_unique='CRN900003'") === 0);
    check('S3 the shipment lock is released after a refused save', (int)scalar($pdoA, "SELECT IS_FREE_LOCK('cmr_shipment_write')") === 1);

    // S4: Amazon orders require a PO (per line, and a manual Amazon shipment with no reference at all)
    $s4 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon DE', 'crn' => [1 => 'CRN900010']])));
    check('S4 Amazon CRN without PO refused', !$s4['ok'] && str_contains($s4['err'], sprintf($T['err_amazon_po'], 1)));
    $s4m = attempt(fn() => save_shipment(base_form(['company' => 'Amazon DE', 'sh_mode' => 'manual', 'manual_reason' => 'Motivo de teste', 'manual_sh_kind' => 'sequence'])));
    check('S4 Amazon manual shipment without any reference refused', !$s4m['ok'] && str_contains($s4m['err'], $T['err_amazon_po_required']));

    // S5: an independent installation may use the same CRN and PO
    use_db($pdoB); as_user('joana', 'operator', $OPERATOR);
    $s5 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon EU', 'crn' => [1 => 'CRN900001'], 'po' => [1 => 'PO-S2-1']])));
    check('S5 independent installation: same CRN and PO accepted', $s5['ok']);
    use_db($pdoA);

    // S6: a correction adds a reference after issue: operator allowed, new revision, no archive row
    as_user('joana', 'operator', $OPERATOR);
    $s6 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon EU', 'crn' => [1 => 'CRN900001', 2 => 'CRN900020'], 'po' => [1 => 'PO-S2-1', 2 => 'PO-S2-20'], 'correction_reason' => 'Adicionado CRN do cliente']), $s1['sh']));
    check('S6 operator adds a CRN to an issued shipment (correction)', $s6['ok'], $s6['err']);
    check('S6 that correction creates revision 2', (int)scalar($pdoA, 'SELECT rev FROM shipments WHERE sh=?', [$s1['sh']]) === 2);
    check('S6 adding a reference archives nothing', (int)scalar($pdoA, 'SELECT COUNT(*) FROM shipment_refs_archive WHERE sh=?', [$s1['sh']]) === 0);

    // S7: an operator with shipments.correct cannot replace or remove an issued reference
    $s7 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon EU', 'crn' => [1 => 'CRN900030', 2 => 'CRN900020'], 'po' => [1 => 'PO-S2-1', 2 => 'PO-S2-20'], 'correction_reason' => 'Trocar a referencia um']), $s1['sh']));
    check('S7 operator cannot replace an issued reference', !$s7['ok'] && $s7['err'] === $T['err_ref_change_admin'], $s7['err']);
    check('S7 the refused replacement changed nothing', refs_rows($pdoA, $s1['sh'])[0]['ref_value'] === 'CRN900001');

    // S8: admin replacement needs a justification of at least 10 characters
    as_user('admin.test', 'admin', $ADMIN);
    $s8 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon EU', 'crn' => [1 => 'CRN900030', 2 => 'CRN900020'], 'po' => [1 => 'PO-S2-1', 2 => 'PO-S2-20'], 'correction_reason' => 'curto']), $s1['sh']));
    check('S8 admin replacement with a short reason refused', !$s8['ok'] && $s8['err'] === $T['err_ref_change_reason'], $s8['err']);

    // S9: admin replacement with a justification: the old line is archived with its revision and actor
    $s9 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon EU', 'crn' => [1 => 'CRN900030', 2 => 'CRN900020'], 'po' => [1 => 'PO-S2-30', 2 => 'PO-S2-20'], 'correction_reason' => 'Referencia trocada pelo cliente']), $s1['sh']));
    check('S9 admin replaces an issued CRN with a justification', $s9['ok'], $s9['err']);
    $arch = $pdoA->prepare('SELECT ref_value,po,rev,archived_by,archive_reason FROM shipment_refs_archive WHERE sh=?');
    $arch->execute([$s1['sh']]); $archRows = $arch->fetchAll();
    check('S9 the replaced line is archived (old CRN and PO, revision 2, admin, reason)', count($archRows) === 1 && $archRows[0]['ref_value'] === 'CRN900001' && $archRows[0]['po'] === 'PO-S2-1' && (int)$archRows[0]['rev'] === 2 && $archRows[0]['archived_by'] === 'admin.test' && $archRows[0]['archive_reason'] === 'Referencia trocada pelo cliente');
    check('S9 no history event was created only for the archival (one Correction per save)', (int)scalar($pdoA, "SELECT COUNT(*) FROM history WHERE sh=? AND event_type LIKE '%rchiv%'", [$s1['sh']]) === 0);
    check('S9 the Correction history event still keeps the previous references', (int)scalar($pdoA, "SELECT COUNT(*) FROM history WHERE sh=? AND event_type='Correction'", [$s1['sh']]) >= 2);

    // S10: an archived CRN and PO are free again for another shipment (created as operator: an admin creation
    // needs an active users row for the responsible person, which this fixture does not create)
    as_user('joana', 'operator', $OPERATOR);
    $s10 = attempt(fn() => save_shipment(base_form(['company' => 'Other BV', 'crn' => [1 => 'CRN900001'], 'po' => [1 => 'PO-S2-1']])));
    check('S10 archived CRN and PO can be used by another shipment', $s10['ok'], $s10['err']);

    // S11: loaded shipments cannot be corrected; a reverted one can
    as_user('joana', 'operator', $OPERATOR);
    $local = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\TH:i');
    $s11a = attempt(fn() => mark_loaded($s2['sh'], ['loaded_carrier' => 'Transportadora Teste', 'loaded_at_local' => $local, 'truck_plate' => 'AB-12-CD', 'load_notes' => '', 'confirm_incomplete' => '1']));
    check('S11 loading registered', $s11a['ok']);
    $s11b = attempt(fn() => save_shipment(base_form(['company' => 'Acme Test BV', 'crn' => [1 => 'CRN900002', 2 => ''], 'po' => [2 => 'PO-S2-2']]), $s2['sh']));
    check('S11 a loaded shipment cannot be corrected', !$s11b['ok'] && $s11b['err'] === $T['err_loaded_correct']);
    revert_loaded($s2['sh'], 'Motivo de teste da reversao');
    $s2RefsBefore = refs_rows($pdoA, $s2['sh']);
    $s11c = attempt(fn() => save_shipment(base_form(['company' => 'Acme Test BV', 'crn' => [1 => 'CRN900002', 3 => 'CRN900021'], 'po' => [2 => 'PO-S2-2'], 'correction_reason' => 'Correcao apos reversao']), $s2['sh']));
    // decision (a) of DL-021, invariant I1: once loaded, a shipment is never corrected again, revert or not
    check('S11 after a revert the shipment still cannot be corrected (first loading is kept)', !$s11c['ok'] && $s11c['err'] === $T['err_loaded_correct'], $s11c['err']);
    $firstLoaded = scalar($pdoA, 'SELECT first_loaded_at FROM shipments WHERE sh=?', [$s2['sh']]);
    check('S11 loading set first_loaded_at and the revert did not clear it', $firstLoaded !== null && $firstLoaded !== false);
    as_user('admin.test', 'admin', $ADMIN);
    $s11d = attempt(fn() => save_shipment(base_form(['company' => 'Acme Test BV', 'crn' => [1 => 'CRN900002', 3 => 'CRN900021'], 'po' => [2 => 'PO-S2-2'], 'correction_reason' => 'Correcao de admin apos reversao']), $s2['sh']));
    check('S11 an administrator cannot correct a shipment that was loaded before either', !$s11d['ok'] && $s11d['err'] === $T['err_loaded_correct'], $s11d['err']);
    check('S11 refused corrections changed no reference', refs_rows($pdoA, $s2['sh']) === $s2RefsBefore);

    // S12: a duplicate that gets past the pre-checks is a readable message, not a raw SQL error
    use_db($pdoA);
    $s12 = null;
    try { shipment_insert_ref($pdoA, $s11c['ok'] ? $s11c['sh'] : $s1['sh'], ['position' => 9, 'crn' => 'CRN900001', 'typed' => 'CRN900001', 'po' => '', 'ref_type' => 'crn', 'ref_value' => 'CRN900001']); }
    catch (Throwable $e) { $s12 = $e; }
    check('S12 a duplicate CRN at the database level is mapped to err_ref_in_use', $s12 instanceof RuntimeException && $s12->getMessage() === $T['err_ref_in_use'], $s12 ? $s12->getMessage() : 'no exception: the duplicate was inserted');

    // S13: authorization enforced inside save_shipment(), not only by the route (direct calls and direct POSTs alike)
    as_user('ines', 'operator', ['shipments.view', 'shipments.create', 'loading.view']); // no shipments.correct
    $before = refs_rows($pdoA, $s1['sh']);
    $s13 = attempt(fn() => save_shipment(base_form(['company' => 'Amazon EU', 'crn' => [1 => 'CRN900040'], 'po' => [1 => 'PO-S2-40'], 'correction_reason' => 'Sem permissao de correcao']), $s1['sh']));
    check('S13 a user without shipments.correct cannot edit, even by a direct call', !$s13['ok'] && str_starts_with($s13['err'], 'forbidden: shipments.correct'));
    check('S13 nothing changed after the refused call', refs_rows($pdoA, $s1['sh']) === $before);

    // S14: concurrent creation of the same CRN: exactly one shipment wins (the lock serializes, the owner check answers the rest)
    as_user('joana', 'operator', $OPERATOR);
    $procs = []; $pipes = [];
    $env = getenv();
    for ($i = 1; $i <= 4; $i++) {
        $cmd = [PHP_BINARY, __FILE__, '--worker', $dbA, 'CRN900077', (string)$i];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $root, $env);
        if (is_resource($p)) { $procs[] = $p; $pipes[] = $pp; }
    }
    $results = [];
    foreach ($procs as $idx => $p) {
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string)stream_get_contents($pipes[$idx][1]))), static fn(string $l): bool => $l !== ''));
        $results[] = (string)end($lines);
        fclose($pipes[$idx][1]); fclose($pipes[$idx][2]); proc_close($p);
    }
    $wins = count(array_filter($results, static fn(string $r): bool => $r === 'OK'));
    check('S14 four concurrent creations of one CRN: exactly one is saved', count($procs) === 4 && $wins === 1);
    check('S14 every other attempt got a readable message', count(array_filter($results, static fn(string $r): bool => str_starts_with($r, 'ERR:'))) === 3);
    check('S14 the CRN exists once in the installation', (int)scalar($pdoA, "SELECT COUNT(*) FROM shipment_refs WHERE crn_unique='CRN900077' AND active=1") === 1);
    // S15: cancelling keeps the CRN and PO reserved, archives nothing, and the history stays append-only
    as_user("carla", "operator", [...$OPERATOR, "shipments.cancel"]);
    $s15 = attempt(fn() => save_shipment(base_form(["company" => "Acme Test BV", "crn" => [1 => "CRN900088"], "po" => [1 => "PO-S15-1"]])));
    check("S15 shipment with CRN and PO created", $s15["ok"], $s15["err"]);
    $archiveBefore = (int)scalar($pdoA, "SELECT COUNT(*) FROM shipment_refs_archive");
    $c15 = attempt(fn() => cancel_shipment($s15["sh"], "Motivo de teste do cancelamento"));
    check("S15 cancel accepted", $c15["ok"], $c15["err"]);
    check("S15 the cancelled shipment is marked Cancelled", scalar($pdoA, "SELECT cmr_status FROM shipments WHERE sh=?", [$s15["sh"]]) === "Cancelled");
    check("S15 the CRN and the PO stay reserved (active line kept)", (int)scalar($pdoA, "SELECT COUNT(*) FROM shipment_refs WHERE sh=? AND active=1 AND crn_unique=? AND po_key=?", [$s15["sh"], "CRN900088", "PO-S15-1"]) === 1);
    check("S15 cancelling archives nothing", (int)scalar($pdoA, "SELECT COUNT(*) FROM shipment_refs_archive") === $archiveBefore);
    check("S15 one Cancelled history event", (int)scalar($pdoA, "SELECT COUNT(*) FROM history WHERE sh=? AND event_type=\x27Cancelled\x27", [$s15["sh"]]) === 1);
    $reuse = attempt(fn() => save_shipment(base_form(["company" => "Acme Test BV", "crn" => [1 => "CRN900088"]])));
    check("S15 a new shipment cannot take the reserved CRN", !$reuse["ok"], $reuse["sh"]);
    check("S15 the refused reuse left only the cancelled owner on that CRN", (int)scalar($pdoA, "SELECT COUNT(*) FROM shipment_refs WHERE crn_unique=? AND sh<>?", ["CRN900088", $s15["sh"]]) === 0);
    $tamper = attempt(fn() => $pdoA->prepare("UPDATE history SET details=\x27x\x27 WHERE sh=?")->execute([$s15["sh"]]));
    check("S15 history rows cannot be updated (append-only trigger)", !$tamper["ok"]);
} catch (Throwable $e) {
    $fail++;
    echo "FAIL unexpected error: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
} finally {
    $fail += cleanup_test_installs($created, 'finally');
}

echo $fail === 0 ? "\nALL OK\n" : "\n$fail FAILING\n";
exit($fail === 0 ? 0 : 1);
