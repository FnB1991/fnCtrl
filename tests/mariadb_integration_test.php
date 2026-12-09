<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/*
 * TST-02 / DB-01: integration test against a REAL MariaDB/MySQL server, with independent connections (one process per
 * connection, tests/support/mariadb_worker.php). The SQLite doubles used elsewhere cannot show that GET_LOCK, row locks
 * or transactions work, so the locking and write paths are checked here.
 *
 * Runs only when FN_TEST_MARIADB_HOST is set (plus FN_TEST_MARIADB_PORT / _USER / _PASS); the user needs CREATE/DROP
 * DATABASE. Two throw-away databases (fnit_<random>, fnit_<random>_b) are created and dropped again. Without the
 * variables the test is skipped, unless FN_REQUIRE_TOOLS contains "mariadb" (CI), in which case it fails.
 *
 * The application is copied to a temporary folder first, so the installation writes its storage/ there and not into
 * the working tree.
 */

require __DIR__ . '/_harness.php';

$host = (string)getenv('FN_TEST_MARIADB_HOST');
$required = in_array('mariadb', array_map('trim', explode(',', (string)getenv('FN_REQUIRE_TOOLS'))), true);
if ($host === '') {
    if ($required) {
        echo "FAIL FN_TEST_MARIADB_HOST is not set but FN_REQUIRE_TOOLS requires mariadb\n";
        exit(1);
    }
    echo "SKIP mariadb integration (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
$dbName = 'fnit_' . bin2hex(random_bytes(5));
$dbNameB = $dbName . '_b';
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$server->exec('CREATE DATABASE `' . $dbNameB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$cfgA = $base + ['name' => $dbName];
$cfgB = $base + ['name' => $dbNameB];

// a private copy of the application (app, sql, lang, data, VERSION)
$repo = dirname(__DIR__);
$root = sys_get_temp_dir() . '/fnit-' . bin2hex(random_bytes(5));
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0755, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                $copy($from . '/' . $f, $to . '/' . $f);
            }
        }
    } else {
        copy($from, $to);
    }
};
foreach (['app', 'sql', 'lang', 'data', 'VERSION'] as $p) {
    $copy($repo . '/' . $p, $root . '/' . $p);
}

register_shutdown_function(static function () use ($server, $dbName, $dbNameB, $root): void {
    try {
        $server->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
        $server->exec('DROP DATABASE IF EXISTS `' . $dbNameB . '`');
    } catch (Throwable $e) {
    }
    $rm = static function (string $p) use (&$rm): void {
        if (is_dir($p) && !is_link($p)) {
            foreach (scandir($p) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    $rm($p . '/' . $f);
                }
            } @rmdir($p);
        } else {
            @unlink($p);
        }
    };
    $rm($root);
});

/** Runs one worker and waits for its JSON answer. @param array<string,mixed> $args @param array<string,mixed> $cfg @return array<string,mixed> */
function fnit_run(string $root, array $cfg, string $action, array $args = []): array
{
    $proc = fnit_start($root, $cfg, $action, $args);
    return fnit_wait($proc);
}

/** @param array<string,mixed> $args @param array<string,mixed> $cfg @return array{proc:resource,out:resource} */
function fnit_start(string $root, array $cfg, string $action, array $args = []): array
{
    if (!array_key_exists('changed_at', $args) && isset($GLOBALS['fnit_changed_at'])) {
        $args['changed_at'] = $GLOBALS['fnit_changed_at'];
    }
    $cmd = [PHP_BINARY, __DIR__ . '/support/mariadb_worker.php', $root, base64_encode((string)json_encode($cfg)), $action, base64_encode((string)json_encode($args))];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', sys_get_temp_dir() . '/fnit-worker.log', 'a']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('cannot start worker');
    }
    fclose($pipes[0]);
    return ['proc' => $proc, 'out' => $pipes[1]];
}

/** Reads lines until "HELD"/"NOTHELD" (hold actions). @param array{proc:resource,out:resource} $p */
function fnit_until_held(array $p): bool
{
    while (($line = fgets($p['out'])) !== false) {
        $line = trim($line);
        if ($line === 'HELD') {
            return true;
        } if ($line === 'NOTHELD') {
            return false;
        }
    }
    return false;
}

/** @param array{proc:resource,out:resource} $p @return array<string,mixed> */
function fnit_wait(array $p): array
{
    $last = '';
    while (($line = fgets($p['out'])) !== false) {
        if (trim($line) !== '' && trim($line) !== 'HELD' && trim($line) !== 'NOTHELD') {
            $last = trim($line);
        }
    }
    fclose($p['out']);
    proc_close($p['proc']);
    $r = json_decode($last, true);
    return is_array($r) ? $r : ['ok' => false, 'error' => 'no answer: ' . $last];
}

// ---------------------------------------------------------------- installation (real schema + every migration)
$GLOBALS['CONFIG'] = ['db' => $cfgA, 'app' => ['timezone' => 'Europe/Amsterdam', 'base_url' => 'http://localhost', 'installed' => true, 'app_secret' => str_repeat('a', 64)]];
$_SESSION = [];
$T = require $root . '/lang/en.php';
$GLOBALS['T'] = $T;
foreach (['db', 'helpers', 'references', 'customer_verification', 'customer_quality', 'auth', 'totp', 'pdf', 'shipments', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install'] as $f) {
    require $root . '/app/core/' . $f . '.php';
}

$install = install_run($root, ['lang' => 'en', 'timezone' => 'Europe/Amsterdam', 'admin_login' => 'owner', 'admin_name' => 'Owner Test', 'admin_password' => 'Integration-Test-Pass-1', 'admin_must_change' => false, 'admin_2fa_required' => false, 'sender_name' => 'Test Sender BV', 'place_city' => 'Venlo'], static function (string $k): void {
});
$uid = (int)$install['admin_id'];
$pdo = db();
check('install: admin created on MariaDB', $uid > 0);
$migrationFiles = count(glob($root . '/sql/migrations/*.sql') ?: []);
check('migrations: every migration file is recorded as applied', (int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === $migrationFiles);
$again = fnit_run($root, $cfgA, 'migrate');
check('migrations: a second run applies nothing (idempotent, other connection)', ($again['ok'] ?? false) && $again['result'] === [], json_encode($again));

// D-1: the rolling-update window follows the ctime of the application files; workers get a simulated change time
$isFree = static function (PDO $p, string $name): bool {
    $st = $p->prepare('SELECT IS_FREE_LOCK(?)');
    $st->execute([$name]);
    return (int)$st->fetchColumn() === 1;
};

// ---------------------------------------------------------------- DB-01 named locks, real server, two connections
$GLOBALS['fnit_changed_at'] = time() - 2 * 86400; // files unchanged for 2 days: scoped names only
$scoped = fnit_run($root, $cfgA, 'lockname', ['name' => 'cmr_shipment_write'])['result'] ?? '';
check('lock name carries the schema', $scoped === $dbName . '.cmr_shipment_write', (string)$scoped);

$holder = fnit_start($root, $cfgA, 'hold', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'seconds' => 2.5]);
check('connection A takes the shipment lock', fnit_until_held($holder));
check('server sees the scoped lock in use', !$isFree($pdo, $scoped));
check('legacy unscoped name is not taken after the grace period', $isFree($pdo, 'cmr_shipment_write'));
$try = fnit_run($root, $cfgA, 'try', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'timeout' => 1, 'check' => [$scoped, 'cmr_shipment_write']]);
check('connection B (same schema) is refused while A holds the lock', ($try['result']['got'] ?? true) === false, json_encode($try));
check('B waited for its timeout before giving up', ($try['result']['waited'] ?? 0) >= 0.9, json_encode($try));
check('a refused B holds nothing', ($try['result']['held'] ?? ['x']) === [], json_encode($try));

// another installation on the same server (database B) is no longer blocked
$pdoB = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $base['host'], $base['port'], $dbNameB), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdoB->exec('CREATE TABLE settings(setting_key VARCHAR(100) PRIMARY KEY, setting_value TEXT)');
$scopedB = $dbNameB . '.cmr_shipment_write';
$tryB = fnit_run($root, $cfgB, 'try', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'timeout' => 1, 'check' => [$scopedB, $scoped]]);
check('other schema on the same server gets its own lock at once', ($tryB['result']['got'] ?? false) === true && ($tryB['result']['waited'] ?? 9) < 0.5, json_encode($tryB));
check('other schema held only its own scoped name', ($tryB['result']['held'] ?? []) === [$scopedB], json_encode($tryB));
check('other schema released its lock', ($tryB['result']['held_after'] ?? ['x']) === [], json_encode($tryB));
fnit_wait($holder);
check('A released the scoped lock when done', $isFree($pdo, $scoped));
$tryAfter = fnit_run($root, $cfgA, 'try', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'timeout' => 1, 'check' => [$scoped]]);
check('lock is free again for B after A ends', ($tryAfter['result']['got'] ?? false) === true && ($tryAfter['result']['held_after'] ?? ['x']) === [], json_encode($tryAfter));

// rolling update: during the grace period a process of the previous version (plain GET_LOCK on the old name) excludes new code
$GLOBALS['fnit_changed_at'] = time(); // files just changed (update in progress)
$old = fnit_start($root, $cfgA, 'hold_raw', ['name' => 'cmr_shipment_write', 'seconds' => 2]);
check('previous-version process holds the unscoped lock', fnit_until_held($old));
$tryLegacy = fnit_run($root, $cfgA, 'try', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'timeout' => 1, 'check' => [$scoped, 'cmr_shipment_write']]);
check('grace period: new code is refused while an old process holds the legacy lock', ($tryLegacy['result']['got'] ?? true) === false, json_encode($tryLegacy));
check('grace period: the refused attempt holds neither name', ($tryLegacy['result']['held'] ?? ['x']) === [], json_encode($tryLegacy));
fnit_wait($old);
$newHolder = fnit_start($root, $cfgA, 'hold', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'seconds' => 2]);
check('grace period: new code takes both names', fnit_until_held($newHolder) && !$isFree($pdo, 'cmr_shipment_write') && !$isFree($pdo, $scoped));
$oldTry = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $base['host'], $base['port'], $dbName), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
check('grace period: an old process cannot take the legacy name while new code holds it', (int)$oldTry->query("SELECT GET_LOCK('cmr_shipment_write',1)")->fetchColumn() === 0);
fnit_wait($newHolder);
check('grace period: both names released', $isFree($pdo, 'cmr_shipment_write') && $isFree($pdo, $scoped));
$GLOBALS['fnit_changed_at'] = time() - 2 * 86400;

// D-1: rollback to 2.5.0 and re-upgrade long after the first installation. Old window long closed: an old process
// is not excluded (expected outside the window). Then the re-upgrade rewrites a core file: with the REAL file ctime
// (no simulation) the window is open again and the old process excludes the new code.
$old = fnit_start($root, $cfgA, 'hold_raw', ['name' => 'cmr_shipment_write', 'seconds' => 3]);
fnit_until_held($old);
$closed = fnit_run($root, $cfgA, 'try', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'timeout' => 1, 'check' => [$scoped], 'changed_at' => time() - 30 * 86400]);
check('re-upgrade: with files unchanged for 30 days the window is closed (scoped name only)', ($closed['result']['got'] ?? false) === true, json_encode($closed));
touch($root . '/app/core/locks.php'); // the re-upgrade writes the files again (ctime = now)
clearstatcache();
$GLOBALS['fnit_changed_at'] = null;
$reopened = fnit_run($root, $cfgA, 'try', ['name' => 'cmr_shipment_write', 'legacy' => 'cmr_shipment_write', 'timeout' => 1, 'check' => [$scoped, 'cmr_shipment_write']]);
check('re-upgrade: real file ctime reopens the window; an old process holding the legacy lock excludes the new code', ($reopened['result']['got'] ?? true) === false && ($reopened['result']['held'] ?? ['x']) === [], json_encode($reopened));
fnit_wait($old);
$GLOBALS['fnit_changed_at'] = time() - 2 * 86400;

// the migration and user-slot locks are scoped the same way
foreach (['fncontrol_migrations', 'fncontrol_user_slot'] as $ln) {
    check('scoped name for ' . $ln, (fnit_run($root, $cfgA, 'lockname', ['name' => $ln])['result'] ?? '') === $dbName . '.' . $ln);
}
// long schema names fall back to a hash and stay within 64 characters
$longCfg = $cfgA;
$longCfg['name'] = $dbName;
$hashName = (static function () use ($pdo): string {
    return db_lock_name($pdo, 'x');
})();
check('lock names fit the 64-character limit', strlen((string)$scoped) <= 64 && strlen($hashName) <= 64);

// ---------------------------------------------------------------- domain writes on MariaDB (each in its own connection)
$shipmentData = static function (string $ref, string $company = 'Example Logistics GmbH'): array {
    return ['company' => $company, 'street' => 'Hauptstrasse 12', 'postcode_city' => '10115 - Berlin', 'country' => 'Germany', 'pallets' => '2', 'ctn' => '40', 'gross_kg' => '850.5', 'goods' => 'Machine parts', 'crn' => [1 => $ref], 'po' => [], 'sh_mode' => 'auto'];
};
$create = fnit_run($root, $cfgA, 'create', ['uid' => $uid, 'd' => $shipmentData('REF-1001'), 'token' => bin2hex(random_bytes(16))]);
$sh1 = (string)($create['result']['sh'] ?? '');
check('create: shipment saved', ($create['ok'] ?? false) && $sh1 !== '', json_encode($create));
$row = $pdo->prepare('SELECT * FROM shipments WHERE sh=?');
$row->execute([$sh1]);
$s1 = $row->fetch(PDO::FETCH_ASSOC) ?: [];
check('create: rev 1, pending, 2 active pallets', (int)($s1['rev'] ?? 0) === 1 && ($s1['loading_status'] ?? '') === 'Pending' && (int)$pdo->query("SELECT COUNT(*) FROM pallets WHERE sh=" . $pdo->quote($sh1) . " AND status='active'")->fetchColumn() === 2);
check('create: no named lock left behind', $isFree($pdo, $scoped));

// idempotency across two parallel connections with the same token: exactly one shipment
$token = bin2hex(random_bytes(16));
$p1 = fnit_start($root, $cfgA, 'create', ['uid' => $uid, 'd' => $shipmentData('REF-2001'), 'token' => $token]);
$p2 = fnit_start($root, $cfgA, 'create', ['uid' => $uid, 'd' => $shipmentData('REF-2001'), 'token' => $token]);
$r1 = fnit_wait($p1);
$r2 = fnit_wait($p2);
check('idempotency: both parallel requests succeed', ($r1['ok'] ?? false) && ($r2['ok'] ?? false), json_encode([$r1, $r2]));
check('idempotency: both answer the same shipment', ($r1['result']['sh'] ?? 'a') === ($r2['result']['sh'] ?? 'b'), json_encode([$r1, $r2]));
check('idempotency: only one shipment row exists for the reference', (int)$pdo->query("SELECT COUNT(DISTINCT sh) FROM shipment_refs WHERE ref_value='REF-2001'")->fetchColumn() === 1);

// two different parallel creates get two different sequential numbers
$p1 = fnit_start($root, $cfgA, 'create', ['uid' => $uid, 'd' => $shipmentData('REF-3001')]);
$p2 = fnit_start($root, $cfgA, 'create', ['uid' => $uid, 'd' => $shipmentData('REF-3002')]);
$r1 = fnit_wait($p1);
$r2 = fnit_wait($p2);
check('concurrency: parallel creates both succeed with distinct numbers', ($r1['ok'] ?? false) && ($r2['ok'] ?? false) && ($r1['result']['sh'] ?? '') !== ($r2['result']['sh'] ?? ''), json_encode([$r1, $r2]));

// a create waits for the shipment lock held by another connection, then succeeds
$holder = fnit_start($root, $cfgA, 'hold', ['name' => 'cmr_shipment_write', 'seconds' => 1.5]);
fnit_until_held($holder);
$t0 = microtime(true);
$waitCreate = fnit_run($root, $cfgA, 'create', ['uid' => $uid, 'd' => $shipmentData('REF-4001')]);
$waited = microtime(true) - $t0;
fnit_wait($holder);
check('lock: create waits for another connection holding the shipment lock', ($waitCreate['ok'] ?? false) && $waited >= 1.0, json_encode($waitCreate) . ' waited ' . round($waited, 2));

// a failure inside the locked transaction rolls back every write and releases the lock
$goodsBefore = (string)$pdo->query('SELECT goods FROM shipments WHERE sh=' . $pdo->quote($sh1))->fetchColumn();
$fail = fnit_run($root, $cfgA, 'fail_inside', ['sh' => $sh1, 'check' => [$scoped, 'cmr_shipment_write']]);
check('rollback: the failure reaches the caller', ($fail['result']['error'] ?? '') === 'probe failure', json_encode($fail));
check('rollback: the write inside the transaction was undone', (string)$pdo->query('SELECT goods FROM shipments WHERE sh=' . $pdo->quote($sh1))->fetchColumn() === $goodsBefore);
check('rollback: the failing connection released the lock', ($fail['result']['held_after'] ?? ['x']) === [] && $isFree($pdo, $scoped), json_encode($fail));

// correction: printed field change -> rev 2
$d = $shipmentData('REF-1001');
$d['gross_kg'] = '900';
$corr = fnit_run($root, $cfgA, 'correct', ['uid' => $uid, 'sh' => $sh1, 'd' => $d]);
$row->execute([$sh1]);
$s1 = $row->fetch(PDO::FETCH_ASSOC) ?: [];
check('correct: saved as revision 2 with the new weight', ($corr['ok'] ?? false) && (int)$s1['rev'] === 2 && (float)$s1['gross_kg'] === 900.0, json_encode($corr));

// scanning: both pallets of SH1, then a replay of the same event
$codes = $pdo->query('SELECT code FROM pallets WHERE sh=' . $pdo->quote($sh1) . " AND status='active' ORDER BY pallet_no")->fetchAll(PDO::FETCH_COLUMN);
$ev = '11111111-1111-4111-8111-111111111111';
$scan1 = fnit_run($root, $cfgA, 'scan', ['sh' => $sh1, 'raw' => (string)$codes[0], 'event' => $ev, 'user' => 'owner']);
$replay = fnit_run($root, $cfgA, 'scan', ['sh' => $sh1, 'raw' => (string)$codes[0], 'event' => $ev, 'user' => 'owner']);
$scan2 = fnit_run($root, $cfgA, 'scan', ['sh' => $sh1, 'raw' => (string)$codes[1], 'event' => '22222222-2222-4222-8222-222222222222', 'user' => 'owner']);
check('scan: first pallet ok', ($scan1['result']['result'] ?? '') === 'ok', json_encode($scan1));
check('scan: replay of the same event is idempotent', ($replay['result']['replayed'] ?? false) === true && (int)$pdo->query('SELECT COUNT(*) FROM scan_events WHERE client_event_id=' . $pdo->quote($ev))->fetchColumn() === 1, json_encode($replay));
check('scan: all pallets scanned', ($scan2['result']['result'] ?? '') === 'ok' && (int)$pdo->query('SELECT COUNT(*) FROM pallets WHERE sh=' . $pdo->quote($sh1) . ' AND scanned_at IS NOT NULL')->fetchColumn() === 2, json_encode($scan2));

// loading, revert
$now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\TH:i');
$loadData = ['loaded_carrier' => 'Example Transport', 'truck_plate' => 'ab 12 cd', 'load_notes' => '', 'loaded_at_local' => $now];
$load = fnit_run($root, $cfgA, 'load', ['uid' => $uid, 'sh' => $sh1, 'd' => $loadData]);
$row->execute([$sh1]);
$s1 = $row->fetch(PDO::FETCH_ASSOC) ?: [];
check('load: shipment marked loaded with normalised plate', ($load['ok'] ?? false) && $s1['loading_status'] === 'Loaded' && $s1['truck_plate'] === 'AB 12 CD', json_encode($load));
$loadAgain = fnit_run($root, $cfgA, 'load', ['uid' => $uid, 'sh' => $sh1, 'd' => $loadData]);
check('load: a second confirm is refused', ($loadAgain['ok'] ?? true) === false);
$rev = fnit_run($root, $cfgA, 'revert', ['uid' => $uid, 'sh' => $sh1, 'reason' => 'Wrong truck']);
$row->execute([$sh1]);
$s1 = $row->fetch(PDO::FETCH_ASSOC) ?: [];
check('revert: back to pending, loading fields cleared', ($rev['ok'] ?? false) && $s1['loading_status'] === 'Pending' && $s1['loaded_at'] === null, json_encode($rev));

// batch: SH1 (fully scanned) + an unscanned shipment is refused whole; SH1 alone works
$sh3 = (string)($r1['result']['sh'] ?? '');
$batchBad = fnit_run($root, $cfgA, 'batch', ['uid' => $uid, 'list' => [$sh1, $sh3], 'd' => $loadData]);
$row->execute([$sh1]);
$s1 = $row->fetch(PDO::FETCH_ASSOC) ?: [];
check('batch: refused whole when a member is not fully scanned', ($batchBad['ok'] ?? true) === false && $s1['loading_status'] === 'Pending', json_encode($batchBad));
$batch = fnit_run($root, $cfgA, 'batch', ['uid' => $uid, 'list' => [$sh1], 'd' => $loadData]);
check('batch: loaded with a shared event id', ($batch['ok'] ?? false) && ($batch['result']['loaded'] ?? []) === [$sh1] && (string)$pdo->query('SELECT loading_event_id FROM shipments WHERE sh=' . $pdo->quote($sh1))->fetchColumn() === ($batch['result']['event_id'] ?? ''), json_encode($batch));

// 2.9.2: a batch of TWO shipments (the history row of each needs its own event id; 2.9.1 and earlier failed on the
// second one with a duplicate history.event_id and left the first loaded)
fnit_run($root, $cfgA, 'revert', ['uid' => $uid, 'sh' => $sh1, 'reason' => 'Batch of two next']);
$pdo->exec("UPDATE pallets SET scanned_at=UTC_TIMESTAMP(), scanned_by='owner' WHERE sh=" . $pdo->quote($sh3) . " AND status='active'");
$batch2 = fnit_run($root, $cfgA, 'batch', ['uid' => $uid, 'list' => [$sh1, $sh3], 'd' => $loadData]);
$ev2 = $pdo->query('SELECT DISTINCT loading_event_id FROM shipments WHERE sh IN (' . $pdo->quote($sh1) . ',' . $pdo->quote($sh3) . ')')->fetchAll(PDO::FETCH_COLUMN);
check('batch of two: both loaded, sharing one loading event id', ($batch2['ok'] ?? false) && ($batch2['result']['loaded'] ?? []) === [$sh1, $sh3] && count($ev2) === 1, json_encode($batch2));
check('batch of two: each "Loaded" history row has its own event id', (int)$pdo->query("SELECT COUNT(DISTINCT event_id) FROM history WHERE event_type='Loaded' AND sh IN (" . $pdo->quote($sh1) . ',' . $pdo->quote($sh3) . ')')->fetchColumn() >= 2);
fnit_run($root, $cfgA, 'revert', ['uid' => $uid, 'sh' => $sh3, 'reason' => 'Back to pending for the cancel test']);

// cancel: pending shipment cancelled; already cancelled refused
$cancel = fnit_run($root, $cfgA, 'cancel', ['uid' => $uid, 'sh' => $sh3, 'reason' => 'Customer cancelled the order']);
check('cancel: shipment cancelled', ($cancel['ok'] ?? false) && (string)$pdo->query('SELECT cmr_status FROM shipments WHERE sh=' . $pdo->quote($sh3))->fetchColumn() === 'Cancelled', json_encode($cancel));
check('cancel: a second cancel is refused', (fnit_run($root, $cfgA, 'cancel', ['uid' => $uid, 'sh' => $sh3, 'reason' => 'Again please'])['ok'] ?? true) === false);
check('history: every write recorded', (int)$pdo->query('SELECT COUNT(*) FROM history WHERE sh=' . $pdo->quote($sh1))->fetchColumn() >= 5);
// DB-02: history stays append-only on the real server, and the daily housekeeping does not try to prune it
$historyCount = (int)$pdo->query('SELECT COUNT(*) FROM history')->fetchColumn();
$deleteRefused = false;
try {
    $pdo->exec("DELETE FROM history WHERE event_type='Installed'");
} catch (PDOException $e) {
    $deleteRefused = src_has($e->getMessage(), 'append-only');
}
check('history: the append-only trigger refuses DELETE', $deleteRefused);
$hk = fnit_run($root, $cfgA, 'housekeeping');
check('housekeeping runs on MariaDB and keeps every history row', ($hk['ok'] ?? false) && (int)($hk['result'] ?? -1) >= $historyCount, json_encode($hk));
check('no named lock left behind after all writes', $isFree($pdo, $scoped) && $isFree($pdo, 'cmr_shipment_write'));

fn_harness_finish('mariadb_integration_test');
