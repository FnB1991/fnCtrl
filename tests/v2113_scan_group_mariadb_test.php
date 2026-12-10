<?php

declare(strict_types=1);
/*
 * 2.11.3: combined loading sessions against a REAL MariaDB (the SQLite unit tests have no column lengths, so they never
 * saw that scan_events.sh_expected VARCHAR(32) refused the SH list of a session of three or more shipments).
 * - migration 032 widens sh_expected to VARCHAR(1024), keeps existing rows and is harmless when run again;
 * - sessions of 2, 3, 10 and LOADING_GROUP_MAX_SHIPMENTS shipments record every scan with the full SH list;
 * - a larger group is refused by scan, reset and confirmation (LoadingGroupTooLargeException) before anything is written;
 * - group confirmation stays all-or-nothing, shares one loading_event_id and writes one "Loaded" event per shipment.
 * Same switches as tests/mariadb_integration_test.php.
 */
require __DIR__ . '/_harness.php';

$host = (string)getenv('FN_TEST_MARIADB_HOST');
$required = in_array('mariadb', array_map('trim', explode(',', (string)getenv('FN_REQUIRE_TOOLS'))), true);
if ($host === '') {
    if ($required) {
        echo "FAIL FN_TEST_MARIADB_HOST is not set but FN_REQUIRE_TOOLS requires mariadb\n";
        exit(1);
    }
    echo "SKIP v2113 combined loading on MariaDB (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
// the checks after the installation run in a second PHP process (current_user() keeps the signed-out state of the
// installation for the rest of a process)
$phase2 = ($argv[1] ?? '') === 'phase2';
$dbName = $phase2 ? (string)$argv[2] : 'fnit_v2113' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$phase2) {
    $server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$repo = dirname(__DIR__);
$root = $phase2 ? (string)$argv[3] : sys_get_temp_dir() . '/fnv2113-' . bin2hex(random_bytes(5));
if (!$phase2) {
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
        if (file_exists($repo . '/' . $p)) {
            $copy($repo . '/' . $p, $root . '/' . $p);
        }
    }
    register_shutdown_function(static function () use ($server, $dbName, $root): void {
        try {
            $server->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
        } catch (Throwable $e) {
        }
        exec('rm -rf ' . escapeshellarg($root));
    });
}
define('FN_TEST_TOTP_KEY_PATH', $root . '/storage/secrets/totp.key');
$GLOBALS['CONFIG'] = ['db' => $base + ['name' => $dbName], 'app' => ['timezone' => 'Europe/Amsterdam', 'base_url' => 'https://fnctrl.example.test', 'installed' => true, 'app_secret' => str_repeat('a', 64)]];
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$T = require $root . '/lang/en.php';
$GLOBALS['T'] = $T;
foreach (['db', 'helpers', 'history_text', 'references', 'customer_verification', 'customer_quality', 'license', 'auth', 'totp', 'pdf', 'shipments', 'shipment_templates', 'shipment_files', 'pod', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install', 'mailer', 'password_links', 'api'] as $f) {
    require_once $root . '/app/core/' . $f . '.php';
}
if (!$phase2) {
    $install = install_run($root, ['lang' => 'en', 'timezone' => 'Europe/Amsterdam', 'admin_login' => 'owner', 'admin_name' => 'Owner Test', 'admin_password' => 'Integration-Test-Pass-1', 'admin_must_change' => false, 'admin_2fa_required' => false, 'sender_name' => 'Test Sender BV', 'place_city' => 'Venlo'], static function (string $k): void {
    });
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' phase2 ' . escapeshellarg($dbName) . ' ' . escapeshellarg($root) . ' ' . (int)$install['admin_id'], $code);
    exit($code);
}
$pdo = db();
$_SESSION['uid'] = (int)$argv[4];
$col = static fn (): array => (array)$pdo->query("SELECT DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,IS_NULLABLE FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='scan_events' AND column_name='sh_expected'")->fetch(PDO::FETCH_ASSOC);
$num = static fn (string $sql, array $args = []): int => (int)(static function () use ($pdo, $sql, $args) {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
})();
$uuid = static fn (): string => uuidv4();

// ------------------------------------------------------------------ migration 032
$c = $col();
check('install: migration 032 is applied', $num("SELECT COUNT(*) FROM schema_migrations WHERE version='032_scan_events_group_scope.sql'") === 1);
check('032: sh_expected is VARCHAR(1024) NULL', ($c['DATA_TYPE'] ?? '') === 'varchar' && (int)($c['CHARACTER_MAXIMUM_LENGTH'] ?? 0) === 1024 && ($c['IS_NULLABLE'] ?? '') === 'YES', json_encode($c) ?: '');
check('032: the limit fits the column (30 SH of 32 characters + commas)', LOADING_GROUP_MAX_SHIPMENTS * 32 + LOADING_GROUP_MAX_SHIPMENTS - 1 <= 1024);
$idxBefore = $pdo->query("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='scan_events' ORDER BY INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_NUM);

// an installation upgraded from 2.11.2: the old column, existing rows, then the pending migration
$pdo->exec('ALTER TABLE scan_events MODIFY COLUMN sh_expected VARCHAR(32) NULL');
$pdo->exec("DELETE FROM schema_migrations WHERE version='032_scan_events_group_scope.sql'");
$old = [[$uuid(), 'NL2612-0001-P01.abc123', 'ok', 'NL2612-0001', null, 'NL2612-0001-P01'], [$uuid(), 'NL2612-0002-P01', 'wrong_shipment', 'NL2612-0001', 'NL2612-0002', 'NL2612-0002-P01'], [$uuid(), 'X', 'invalid', 'NL2612-0001,NL2612-0003', null, null], [$uuid(), 'Y', 'invalid', null, null, null]];
$ins = $pdo->prepare('INSERT INTO scan_events(client_event_id,ts,user_login,device_id,raw_code,result,sh_expected,sh_found,pallet_code) VALUES(?,UTC_TIMESTAMP(),?,?,?,?,?,?,?)');
foreach ($old as [$id, $raw, $res, $exp, $found, $code]) {
    $ins->execute([$id, 'owner', 'camera', $raw, $res, $exp, $found, $code]);
}
$snapshot = static fn (): array => $pdo->query('SELECT client_event_id,user_login,device_id,raw_code,result,sh_expected,sh_found,pallet_code FROM scan_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$beforeRows = $snapshot();
$long = 'NL2612-0001,NL2612-0002,NL2612-0003';
$refused = false;
try {
    $ins->execute([$uuid(), 'owner', 'manual', 'Z', 'invalid', $long, null, null]);
} catch (PDOException $e) {
    $refused = str_contains($e->getMessage(), '1406');
}
check('2.11.2 schema reproduces the defect: a 3-shipment SH list is refused (1406)', $refused);
$applied = run_pending_migrations();
check('upgrade: only 032 is pending and applied', $applied === ['032_scan_events_group_scope.sql'], implode(',', $applied));
check('upgrade: sh_expected is VARCHAR(1024)', (int)($col()['CHARACTER_MAXIMUM_LENGTH'] ?? 0) === 1024);
check('upgrade: existing scan records are unchanged and readable', $snapshot() === $beforeRows);
$idxAfter = $pdo->query("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='scan_events' ORDER BY INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_NUM);
check('upgrade: indexes and the unique client_event_id are unchanged', $idxAfter === $idxBefore && $idxAfter !== []);
$pdo->exec("ALTER TABLE scan_events MODIFY COLUMN sh_expected VARCHAR(1024) NULL"); // running the statement again changes nothing
check('032: the statement is harmless when run again', (int)($col()['CHARACTER_MAXIMUM_LENGTH'] ?? 0) === 1024 && $snapshot() === $beforeRows);
check('032: running the migrations again applies nothing', run_pending_migrations() === []);

// ------------------------------------------------------------------ shipments
$pdo->prepare("INSERT INTO carriers(name,active) VALUES('DSV',1)")->execute();
$make = static function (int $pallets): string {
    return save_shipment(['company' => 'Group Test ' . bin2hex(random_bytes(3)), 'street' => 'Hauptstrasse 1', 'postcode_city' => '10115 Berlin', 'country' => 'DE', 'pallets' => $pallets, 'ctn' => 4, 'gross_kg' => 100, 'goods' => 'Parts', 'instructions' => '', 'planned_carrier' => 'DSV', 'crn' => [1 => 'GRP-' . bin2hex(random_bytes(4))], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
};
$codes = static function (array $shList) use ($pdo): array {
    $ph = implode(',', array_fill(0, count($shList), '?'));
    $st = $pdo->prepare("SELECT code FROM pallets WHERE sh IN ($ph) AND status='active' ORDER BY sh,pallet_no");
    $st->execute($shList);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};
$scanAll = static function (array $shList) use ($pdo, $codes, $uuid): array {
    $results = [];
    foreach ($codes($shList) as $code) {
        $r = pallet_scan_record_group($pdo, $shList, (string)$code, 'manual', $uuid(), 'owner');
        $results[] = (string)$r['result'];
    }
    return $results;
};
$loadData = ['loaded_carrier' => 'DSV', 'truck_plate' => 'AB-12-CD', 'load_notes' => '', 'loaded_at_local' => (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d\\TH:i'), 'responsible' => ''];
$groupScope = static function (array $shList): string {
    $s = $shList;
    sort($s);
    return implode(',', $s);
};

foreach ([2, 3, 10, LOADING_GROUP_MAX_SHIPMENTS] as $n) {
    $group = [];
    for ($i = 0; $i < $n; $i++) {
        $group[] = $make($i % 3 + 1);
    }
    $expectedPallets = count($codes($group));
    $results = $scanAll($group);
    $scope = $groupScope($group);
    check("$n shipments: every scan is recorded as ok", count($results) === $expectedPallets && array_unique($results) === ['ok'], implode(',', array_count_values($results) ? array_keys(array_count_values($results)) : []));
    check("$n shipments: scan_events keep the full SH list (" . strlen($scope) . ' characters)', $num('SELECT COUNT(*) FROM scan_events WHERE sh_expected=?', [$scope]) === $expectedPallets);
    $state = pallet_scan_state_group($pdo, $group);
    check("$n shipments: the group is fully scanned", $state['scanned'] === $expectedPallets && $state['total'] === $expectedPallets);
    $dup = pallet_scan_record_group($pdo, $group, (string)$codes($group)[0], 'manual', $uuid(), 'owner');
    check("$n shipments: a repeated pallet answers duplicate", $dup['result'] === 'duplicate');
    if ($n === 3) {
        // the replay of the same client_event_id answers the stored result (the long SH list compares equal)
        $id = $uuid();
        $first = pallet_scan_record_group($pdo, $group, 'NOPE', 'manual', $id, 'owner');
        $again = pallet_scan_record_group($pdo, $group, 'NOPE', 'manual', $id, 'owner');
        check('3 shipments: a resent scan (same id) is answered from the stored record', $first['result'] === 'invalid' && $again['replayed'] === true && $num('SELECT COUNT(*) FROM scan_events WHERE client_event_id=?', [$id]) === 1);
        // all-or-nothing: one incomplete shipment refuses the whole confirmation
        $extra = $make(2);
        $mixed = array_merge($group, [$extra]);
        $refusedMsg = '';
        try {
            mark_loaded_batch($mixed, $loadData);
        } catch (RuntimeException $e) {
            $refusedMsg = $e->getMessage();
        }
        $ph = implode(',', array_fill(0, count($mixed), '?'));
        check('3+1 shipments: confirmation with one incomplete shipment is refused whole', $refusedMsg !== '' && $num("SELECT COUNT(*) FROM shipments WHERE sh IN ($ph) AND loading_status='Loaded'", $mixed) === 0, $refusedMsg);
    }
    $historyBefore = $num("SELECT COUNT(*) FROM history WHERE event_type='Loaded'");
    $res = mark_loaded_batch($group, $loadData);
    $ph = implode(',', array_fill(0, $n, '?'));
    check("$n shipments: group confirmation loads every shipment", $res['loaded'] === $group && $num("SELECT COUNT(*) FROM shipments WHERE sh IN ($ph) AND loading_status='Loaded'", $group) === $n);
    check("$n shipments: one shared loading_event_id", $num("SELECT COUNT(DISTINCT loading_event_id) FROM shipments WHERE sh IN ($ph)", $group) === 1 && $num("SELECT COUNT(*) FROM shipments WHERE sh IN ($ph) AND loading_event_id=?", array_merge($group, [$res['event_id']])) === $n);
    check("$n shipments: exactly one Loaded history event per shipment", $num("SELECT COUNT(*) FROM history WHERE event_type='Loaded'") - $historyBefore === $n && $num("SELECT COUNT(*) FROM (SELECT sh FROM history WHERE event_type='Loaded' AND sh IN ($ph) GROUP BY sh HAVING COUNT(*)=1) x", $group) === $n);
    $second = '';
    try {
        mark_loaded_batch($group, $loadData);
    } catch (RuntimeException $e) {
        $second = $e->getMessage();
    }
    check("$n shipments: a second confirmation is refused and writes nothing", $second !== '' && $num("SELECT COUNT(*) FROM history WHERE event_type='Loaded'") - $historyBefore === $n, $second);
}

// ------------------------------------------------------------------ over the limit
$big = [];
for ($i = 0; $i <= LOADING_GROUP_MAX_SHIPMENTS; $i++) {
    $big[] = $make(1);
}
$eventsBefore = $num('SELECT COUNT(*) FROM scan_events');
$tooLarge = static function (callable $fn): string {
    try {
        $fn();
    } catch (LoadingGroupTooLargeException $e) {
        return $e->getMessage();
    }
    return '';
};
$m1 = $tooLarge(static fn () => pallet_scan_record_group($pdo, $big, (string)$codes([$big[0]])[0], 'manual', $uuid(), 'owner'));
check(count($big) . ' shipments: the scan is refused with a clear message', $m1 !== '' && str_contains($m1, (string)LOADING_GROUP_MAX_SHIPMENTS) && str_contains($m1, (string)count($big)), $m1);
check(count($big) . ' shipments: nothing is recorded (no scan event, no pallet marked)', $num('SELECT COUNT(*) FROM scan_events') === $eventsBefore && $num('SELECT COUNT(*) FROM pallets WHERE sh=? AND scanned_at IS NOT NULL', [$big[0]]) === 0);
check(count($big) . ' shipments: "Stop and reset scans" is refused', $tooLarge(static fn () => pallet_scan_reset_group($pdo, $big, 'owner')) !== '');
check(count($big) . ' shipments: group confirmation is refused before any shipment is loaded', $tooLarge(static fn () => mark_loaded_batch($big, $loadData)) !== '' && $num("SELECT COUNT(*) FROM shipments WHERE sh IN ('" . implode("','", $big) . "') AND loading_status='Loaded'") === 0);
check('repeated SH are counted once (30 distinct + repeats is allowed)', $tooLarge(static fn () => loading_group_guard(array_merge(array_slice($big, 0, LOADING_GROUP_MAX_SHIPMENTS), array_slice($big, 0, 5), [' ', '']))) === '');

// ------------------------------------------------------------------ single shipment unchanged
$one = $make(2);
$r1 = pallet_scan_record($pdo, $one, (string)$codes([$one])[0], 'manual', $uuid(), 'owner');
check('single shipment: scanning is unchanged (ok, sh_expected = the SH)', $r1['result'] === 'ok' && $num('SELECT COUNT(*) FROM scan_events WHERE sh_expected=?', [$one]) === 1);

fn_harness_finish('v2113_scan_group_mariadb');
