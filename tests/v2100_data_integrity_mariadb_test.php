<?php

declare(strict_types=1);
/*
 * 2.10.0: data integrity and recovery against a REAL MariaDB (behaviour, no source text):
 * - backup format 2: header, no generated column values, triggers, end marker, manifest, atomic file, snapshot;
 * - restore tool: format 2 and format 1 (the 2.9.3 writer, tests/fixtures/backup_v293_writer.php) into an empty
 *   database, identical data, history protected, refusals (not empty, damaged, changed);
 * - files archive (photos, signatures, logos), 2FA key only in encrypted sets, restore of files and key;
 * - loading photos saved together with the loading or not at all (single and batch);
 * - proof of delivery in one transaction: faults leave nothing, parallel receivers give one answer;
 * - orphan files quarantine.
 * Same switches as tests/mariadb_integration_test.php: runs when FN_TEST_MARIADB_HOST is set, is skipped otherwise
 * unless FN_REQUIRE_TOOLS contains "mariadb" (CI).
 */
define('FNCONTROL_TEST_BOOTSTRAP', true);
require __DIR__ . '/_harness.php';

$host = (string)getenv('FN_TEST_MARIADB_HOST');
$required = in_array('mariadb', array_map('trim', explode(',', (string)getenv('FN_REQUIRE_TOOLS'))), true);
if ($host === '') {
    if ($required) {
        echo "FAIL FN_TEST_MARIADB_HOST is not set but FN_REQUIRE_TOOLS requires mariadb\n";
        exit(1);
    }
    echo "SKIP v2100 data integrity on MariaDB (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
// the checks after the installation run in a second PHP process (current_user() keeps the signed-out state of the
// installation for the rest of a process)
$phase2 = in_array($argv[1] ?? '', ['phase2', 'podworker'], true);
$worker = ($argv[1] ?? '') === 'podworker';
$dbName = $phase2 ? (string)$argv[2] : 'fnit_v2100' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$phase2) {
    $server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}

// a private copy of the application, so the installation writes its storage/ there
$repo = dirname(__DIR__);
$root = $phase2 ? (string)$argv[3] : sys_get_temp_dir() . '/fnv2100-' . bin2hex(random_bytes(5));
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
foreach ($phase2 ? [] : ['app', 'sql', 'lang', 'data', 'VERSION', 'bin', 'tests/fixtures'] as $p) {
    if (file_exists($repo . '/' . $p)) {
        $copy($repo . '/' . $p, $root . '/' . $p);
    }
}
// the 2FA/encryption key of this test lives in the temporary copy, never in the real storage/
define('FN_TEST_TOTP_KEY_PATH', $root . '/storage/secrets/totp.key');
register_shutdown_function(static function () use ($server, $dbName, $root, $phase2): void {
    if ($phase2) {
        return;
    }
    try {
        $server->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (Throwable $e) {
    }
    exec('rm -rf ' . escapeshellarg($root));
});

$GLOBALS['CONFIG'] = ['db' => $base + ['name' => $dbName], 'app' => ['timezone' => 'Europe/Amsterdam', 'base_url' => 'https://fnctrl.example.test', 'installed' => true, 'app_secret' => str_repeat('a', 64)]];
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$T = require $root . '/lang/en.php';
$GLOBALS['T'] = $T;
foreach (['db', 'helpers', 'history_text', 'references', 'customer_verification', 'customer_quality', 'license', 'auth', 'totp', 'pdf', 'shipments', 'shipment_templates', 'shipment_files', 'pod', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install', 'mailer', 'password_links', 'api', 'backup', 'restore', 'endpoints'] as $f) {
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
// ------------------------------------------------------------------ worker: one receiver answer (parallel POD test)
if ($worker) {
    $sh = (string)$argv[5];
    $photo = (string)$argv[6];
    try {
        pod_record($sh, ['outcome' => 'delivered', 'receiver_name' => 'Worker ' . getmypid(), 'remarks' => '', 'signature' => 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($photo))], 'receiver', '', [[$photo, 'image/jpeg', (int)filesize($photo)]], '198.51.100.9');
        echo "RECORDED\n";
    } catch (Throwable $e) {
        echo 'REFUSED ', $e->getMessage(), "\n";
    }
    exit(0);
}
require_once $root . '/tests/fixtures/backup_v293_writer.php';
$now = static fn (): string => (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d\TH:i');
$loadData = static fn (): array => ['loaded_carrier' => 'DSV', 'truck_plate' => 'AB-12', 'seal_number' => '', 'load_notes' => '', 'loaded_at_local' => $now(), 'confirm_incomplete' => '1'];
$newShipment = static function (string $company) {
    return save_shipment(['company' => $company, 'street' => 'Hauptstraße 1', 'postcode_city' => '10115 Berlin', 'country' => 'DE', 'pallets' => 2, 'ctn' => 12, 'gross_kg' => 350.5, 'goods' => "Teile 'Ä' \\ ✓\nzweite Zeile", 'instructions' => 'Keep dry', 'planned_carrier' => 'DSV', 'crn' => [1 => 'CRN-' . bin2hex(random_bytes(3))], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
};
$pdo->prepare("INSERT INTO carriers(name,active) VALUES('DSV',1)")->execute();
$jpeg = (string)base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true);
$photo = static function () use ($jpeg): array {
    $tmp = (string)tempnam(sys_get_temp_dir(), 'fnph');
    file_put_contents($tmp, $jpeg . random_bytes(8)); // a different file each time
    return [$tmp, 'image/jpeg', (int)filesize($tmp)];
};
$filesDir = $root . '/storage/shipment-files';
$countFiles = static function () use ($filesDir): int {
    return count(glob($filesDir . '/[0-9][0-9][0-9][0-9]/[0-9][0-9]/*') ?: []);
};
$rows = static fn (string $sql): int => (int)$pdo->query($sql)->fetchColumn();
$checksums = static function (PDO $a, string $dbA, string $dbB, array $tables): array {
    $diff = [];
    foreach ($tables as $t) {
        $x = $a->query('CHECKSUM TABLE `' . $dbA . '`.`' . $t . '`')->fetch(PDO::FETCH_NUM)[1] ?? 'x';
        $y = $a->query('CHECKSUM TABLE `' . $dbB . '`.`' . $t . '`')->fetch(PDO::FETCH_NUM)[1] ?? 'y';
        if ((string)$x !== (string)$y) {
            $diff[] = $t;
        }
    }
    return $diff;
};
$emptyDb = static function (string $suffix) use ($server, $dbName): string {
    $n = $dbName . '_' . $suffix;
    $server->exec('DROP DATABASE IF EXISTS `' . $n . '`');
    $server->exec('CREATE DATABASE `' . $n . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    register_shutdown_function(static function () use ($server, $n): void {
        try {
            $server->exec('DROP DATABASE IF EXISTS `' . $n . '`');
        } catch (Throwable) {
        }
    });
    return $n;
};

// ------------------------------------------------------------------ data with every difficult case
$shA = $newShipment('Müller & Söhne GmbH');
$shB = $newShipment("O'Brien Ltd");
$pdo->prepare("INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,9,'CRN-GEN-1','CRN-GEN-1','',1,'crn','CRN-GEN-1')")->execute([$shA]);
check('setup: a CRN reference fills the generated column crn_unique', $rows("SELECT COUNT(*) FROM shipment_refs WHERE crn_unique='CRN-GEN-1'") === 1);
$cust = $pdo->query('SELECT id FROM customers ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
check('setup: two customers exist (customer_review_items references customers)', count($cust) === 2);

// ------------------------------------------------------------------ 1: format-1 (2.9.3) dump: the documented way fails, the tool restores it
$old = $root . '/storage/old-format.sql.gz';
backup_v293_write($pdo, $old);
$v1 = restore_verify($old);
check('format 1: verified as format 1 with a warning, no end marker needed', $v1['ok'] && $v1['format'] === 1 && $v1['warnings'] !== []);
$t1 = $emptyDb('r1');
$r1 = restore_database(db_connect_new($t1), $old);
check('format 1: restored into an empty database', $r1['ok'], implode('; ', $r1['errors']));
check('format 1: history triggers re-created from sql/schema.sql', $r1['triggers_recreated'] === 2);
$tables = array_map('strval', $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME<>'history'")->fetchAll(PDO::FETCH_COLUMN));
$diff = $checksums($pdo, $dbName, $t1, $tables);
check('format 1: every table identical (CHECKSUM TABLE), incl. UTF-8 text and the generated column', $diff === [], implode(',', $diff));
$hist = static fn (string $db, int $limit): string => hash('sha256', json_encode($pdo->query('SELECT * FROM `' . $db . '`.history ORDER BY id LIMIT ' . $limit)->fetchAll(PDO::FETCH_NUM)));
$hcount = $rows('SELECT COUNT(*) FROM history');
check('format 1: history identical', $hist($dbName, $hcount) === $hist($t1, $hcount));
$blocked = false;
try {
    $pdo->exec('UPDATE `' . $t1 . '`.history SET user_login=\'x\' LIMIT 1');
} catch (PDOException $e) {
    $blocked = str_contains($e->getMessage(), 'append-only');
}
check('format 1: restored history is append-only again', $blocked);

// ------------------------------------------------------------------ 2: format-2 backup
$name = backup_create('before-migrations', 'cli', db_connect_new(), false);
$dump = $root . '/storage/backups/' . $name;
$text = (string)gzdecode((string)file_get_contents($dump));
$lines = explode("\n", rtrim($text, "\n"));
check('backup: format-2 header with SET NAMES utf8mb4 and FOREIGN_KEY_CHECKS=0', str_starts_with($lines[0], '-- fnCtrl-backup format=2') && in_array('SET NAMES utf8mb4;', $lines, true) && in_array('SET FOREIGN_KEY_CHECKS=0;', $lines, true));
check('backup: the last line is the end marker', str_starts_with((string)end($lines), FN_BACKUP_END_MARKER));
check('backup: no value for the generated column crn_unique', !str_contains($text, '`crn_unique`) VALUES') && !preg_match('/INSERT INTO `shipment_refs` \([^)]*crn_unique/', $text));
check('backup: triggers included without DEFINER', substr_count($text, 'CREATE TRIGGER') === 2 && !str_contains($text, 'DEFINER'));
$stmtLines = array_filter($lines, static fn ($l) => $l !== '' && !str_starts_with($l, '--'));
check('backup: exactly one statement per line', array_filter($stmtLines, static fn ($l) => !str_ends_with($l, ';')) === []);
$manifest = json_decode((string)file_get_contents($root . '/storage/backups/' . backup_set_base($name) . '.manifest.json'), true);
check('backup: manifest with hash, counts and triggers', is_array($manifest) && $manifest['database']['sha256'] === hash_file('sha256', $dump) && $manifest['database']['tables']['shipments'] === $rows('SELECT COUNT(*) FROM shipments') && count($manifest['database']['triggers']) === 2 && $manifest['snapshot'] === 'consistent-snapshot');
check('backup: no .partial file left', glob($root . '/storage/backups/*.partial') === []);
$v2 = restore_verify($dump);
check('verify: format 2 OK with manifest', $v2['ok'] && $v2['format'] === 2 && $v2['manifest'] && $v2['end_marker']);
$t2 = $emptyDb('r2');
$r2 = restore_database(db_connect_new($t2), $dump);
check('format 2: restored, no trigger had to be re-created', $r2['ok'] && $r2['triggers_recreated'] === 0, implode('; ', $r2['errors']));
$diff = $checksums($pdo, $dbName, $t2, $tables);
check('format 2: every table identical', $diff === [], implode(',', $diff));
check('format 2: history identical up to the backup', $hist($dbName, $manifest['database']['tables']['history']) === $hist($t2, $manifest['database']['tables']['history']));
// the documented manual alternative: the plain command-line client, no tool (only when a client is installed)
$client = trim((string)shell_exec('command -v mariadb'));
if ($client !== '') {
    $t3 = $emptyDb('r3');
    $cnf = (string)tempnam(sys_get_temp_dir(), 'fncnf');
    file_put_contents($cnf, "[client]\nhost=" . $base['host'] . "\nport=" . $base['port'] . "\nuser=" . $base['user'] . "\npassword=" . $base['pass'] . "\n");
    exec('gunzip -c ' . escapeshellarg($dump) . ' | ' . escapeshellarg($client) . ' --defaults-extra-file=' . escapeshellarg($cnf) . ' --default-character-set=utf8mb4 ' . escapeshellarg($t3) . ' 2>&1', $cliOut, $cliCode);
    unlink($cnf);
    $diff3 = $checksums($pdo, $dbName, $t3, $tables);
    $trig3 = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='" . $t3 . "'")->fetchColumn();
    check('format 2: plain ' . basename($client) . ' client restores it too (tables identical, triggers present)', $cliCode === 0 && $diff3 === [] && $trig3 === 2, implode(' ', $cliOut) . ' ' . implode(',', $diff3));
} else {
    echo "SKIP format 2 with the plain command-line client (no mariadb client installed)\n";
}
$r2b = restore_database(db_connect_new($t2), $dump);
check('restore: a database that is not empty is refused', !$r2b['ok'] && str_contains(implode(' ', $r2b['errors']), 'not empty'));

// damaged and changed files
$trunc = $root . '/storage/backups/cmr-before-migrations-20000101-000000.sql.gz';
file_put_contents($trunc, (string)gzencode(implode("\n", array_slice($lines, 0, -3)) . "\n"));
copy($root . '/storage/backups/' . backup_set_base($name) . '.manifest.json', $root . '/storage/backups/cmr-before-migrations-20000101-000000.manifest.json');
$vt = restore_verify($trunc);
check('verify: a cut-off dump is refused (end marker missing, hash differs)', !$vt['ok'] && str_contains(implode(' ', $vt['errors']), 'end marker'));
$changed = $root . '/storage/backups/cmr-before-migrations-20000101-000001.sql.gz';
file_put_contents($changed, (string)gzencode(str_replace("Keep dry", "Keep wet", $text)));
copy($root . '/storage/backups/' . backup_set_base($name) . '.manifest.json', $root . '/storage/backups/cmr-before-migrations-20000101-000001.manifest.json');
$vc = restore_verify($changed);
check('verify: a changed dump is refused (SHA-256 differs from the manifest)', !$vc['ok'] && str_contains(implode(' ', $vc['errors']), 'SHA-256'));
check('verify: an encrypted file is refused on the server', !restore_verify($dump . '.fncb')['ok']);
foreach (glob($root . '/storage/backups/cmr-before-migrations-2000*') ?: [] as $f) {
    unlink($f);
}

// interrupted backup leaves nothing with a backup name
$before = glob($root . '/storage/backups/cmr-*') ?: [];
$GLOBALS['FN_TEST_FAULTS'] = ['backup_table' => 5];
$failed = false;
try {
    backup_create('scheduled', 'cli', db_connect_new(), false);
} catch (LogicException) {
    $failed = true;
}
check('backup: a failure in the middle leaves no file behind', $failed && (glob($root . '/storage/backups/cmr-*') ?: []) == $before);

// snapshot: a shipment written during the backup is not in it
$GLOBALS['FN_TEST_FAULTS'] = ['backup_table' => static function () use ($newShipment): void {
    $GLOBALS['snap_sh'] = $newShipment('Written During Backup BV');
}];
$snapName = backup_create('before-migrations', 'cli', db_connect_new(), false);
$snapText = (string)gzdecode((string)file_get_contents($root . '/storage/backups/' . $snapName));
check('snapshot: the shipment written during the backup exists in the database', (string)($GLOBALS['snap_sh'] ?? '') !== '' && get_shipment((string)$GLOBALS['snap_sh']) !== null);
check('snapshot: ... but is not in the backup (one point in time)', !str_contains($snapText, 'Written During Backup BV') && !str_contains($snapText, (string)($GLOBALS['snap_sh'] ?? 'none')));

// ------------------------------------------------------------------ 3: loading photos: together with the loading or not at all
$p1 = $photo();
$staged = shipment_file_stage($shA, 'loading', [$p1, $photo()]);
$filesBefore = $countFiles();
$GLOBALS['FN_TEST_FAULTS'] = ['shipment_file_commit' => 1];
$failed = false;
try {
    mark_loaded($shA, $loadData(), null, static function (PDO $pdo, string $sh) use ($staged): void {
        shipment_file_commit($pdo, $sh, 'loading', $staged, 'owner');
    });
} catch (LogicException) {
    $failed = true;
    shipment_file_discard($staged);
}
check('loading: a photo failure refuses the whole loading (shipment stays Pending)', $failed && ((array)get_shipment($shA))['loading_status'] === 'Pending');
check('loading: ... no file row and no file left', $rows("SELECT COUNT(*) FROM shipment_files WHERE sh=" . $pdo->quote($shA)) === 0 && $countFiles() === $filesBefore - 2);
check('loading: ... no Loaded history event', $rows("SELECT COUNT(*) FROM history WHERE sh=" . $pdo->quote($shA) . " AND event_type='Loaded'") === 0);
$staged = shipment_file_stage($shA, 'loading', [$photo(), $photo()]);
mark_loaded($shA, $loadData(), null, static function (PDO $pdo, string $sh) use ($staged): void {
    shipment_file_commit($pdo, $sh, 'loading', $staged, 'owner');
});
check('loading: success = Loaded + 2 file rows + 2 files + one photos event', ((array)get_shipment($shA))['loading_status'] === 'Loaded' && $rows("SELECT COUNT(*) FROM shipment_files WHERE sh=" . $pdo->quote($shA)) === 2 && $rows("SELECT COUNT(*) FROM history WHERE sh=" . $pdo->quote($shA) . " AND event_type='Loading photos added'") === 1);
$GLOBALS['FN_TEST_FAULTS'] = ['shipment_file_stage' => 1];
$failed = false;
$before = $countFiles();
try {
    shipment_file_store($shA, 'loading', [$photo(), $photo()], 'owner');
} catch (LogicException) {
    $failed = true;
}
check('add photos later: a copy failure removes the first copy too', $failed && $countFiles() === $before && $rows("SELECT COUNT(*) FROM shipment_files WHERE sh=" . $pdo->quote($shA)) === 2);
$tooMany = false;
try {
    shipment_file_store($shA, 'loading', [$photo(), $photo(), $photo(), $photo()], 'owner');
} catch (RuntimeException) {
    $tooMany = true;
}
check('add photos later: over the maximum refused, nothing left on disk', $tooMany && $countFiles() === $before);
// batch: the third shipment fails (not pending any more): 1 and 2 loaded with photos, 3 untouched, its copies removed
$b1 = $newShipment('Batch One');
$b2 = $newShipment('Batch Two');
$b3 = $newShipment('Batch Three');
$before = $countFiles();
$refused = false;
try {
    loading_batch_with_photos([$b1, $b2, $b3], $loadData(), [$photo()], 'owner');
} catch (RuntimeException) {
    $refused = true;
}
check('batch: refused up front (unscanned pallets): no shipment loaded, every copy removed', $refused && $countFiles() === $before && ((array)get_shipment($b1))['loading_status'] === 'Pending');
$pdo->exec('UPDATE pallets SET scanned_at=UTC_TIMESTAMP() WHERE sh IN (' . $pdo->quote($b1) . ',' . $pdo->quote($b2) . ',' . $pdo->quote($b3) . ')');
$GLOBALS['FN_TEST_FAULTS'] = ['shipment_file_commit' => 2];
$partial = null;
try {
    loading_batch_with_photos([$b1, $b2, $b3], $loadData(), [$photo()], 'owner');
} catch (BatchLoadException $e) {
    $partial = $e->loaded;
}
check('batch: shipments before the failure are loaded, the failing one is not', $partial === [$b1, $b2] && ((array)get_shipment($b3))['loading_status'] === 'Pending');
check('batch: loaded shipments have their photo, the failing one has none and its copy is removed', $rows("SELECT COUNT(*) FROM shipment_files WHERE sh IN (" . $pdo->quote($b1) . ',' . $pdo->quote($b2) . ')') === 2 && $rows("SELECT COUNT(*) FROM shipment_files WHERE sh=" . $pdo->quote($b3)) === 0 && $countFiles() === $before + 2);

// ------------------------------------------------------------------ 4: proof of delivery
$before = $countFiles();
$GLOBALS['FN_TEST_FAULTS'] = ['pod_record_after_insert' => 0];
$failed = false;
try {
    pod_record($shA, ['outcome' => 'delivered', 'receiver_name' => 'Hans Muller', 'remarks' => '', 'signature' => 'data:image/jpeg;base64,' . base64_encode($jpeg)], 'receiver', '', [$photo()], '198.51.100.4');
} catch (LogicException) {
    $failed = true;
}
check('POD: a failure after the insert saves nothing (no record, status unchanged)', $failed && pod_records($shA) === [] && to_str(((array)get_shipment($shA))['delivery_status'] ?? '') !== 'delivered');
check('POD: ... and the signature and photo written before are removed', $countFiles() === $before);
check('POD: ... no Delivery confirmed event', $rows("SELECT COUNT(*) FROM history WHERE sh=" . $pdo->quote($shA) . " AND event_type='Delivery confirmed'") === 0);
// parallel receivers: 6 processes at the same moment, exactly one answer
$ph = $photo();
$procs = [];
for ($i = 0; $i < 6; $i++) {
    $procs[] = proc_open([PHP_BINARY, __FILE__, 'podworker', $dbName, $root, (string)$argv[4], $shA, $ph[0]], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$outs = [];
foreach ($procs as $i => $proc) {
    $outs[] = trim((string)stream_get_contents($pipes[$i][1]) . (string)stream_get_contents($pipes[$i][2]));
    proc_close($proc);
}
$recorded = count(array_filter($outs, static fn ($o) => str_contains($o, 'RECORDED')));
check('POD parallel: 6 receivers at once give exactly one answer', $recorded === 1 && count(pod_records($shA)) === 1, implode(' | ', $outs));
check('POD parallel: one Delivery confirmed event, one signature + one photo on disk', $rows("SELECT COUNT(*) FROM history WHERE sh=" . $pdo->quote($shA) . " AND event_type='Delivery confirmed'") === 1 && $countFiles() === $before + 2 && $rows("SELECT COUNT(*) FROM shipment_files WHERE sh=" . $pdo->quote($shA) . " AND kind='delivery'") === 1);
pod_record($shA, ['outcome' => 'delivered', 'receiver_name' => 'Office Clerk', 'remarks' => ''], 'office', 'owner');
check('POD: the office can still record after the receiver', count(pod_records($shA)) === 2);

// ------------------------------------------------------------------ 5: files archive and the 2FA key
totp_encryption_key(); // creates storage/secrets/totp.key in the test copy
$keyPath = totp_secret_key_path();
check('setup: the 2FA key exists in the test copy', is_file($keyPath) && str_starts_with($keyPath, $root));
$plainSet = backup_create('scheduled', 'cli', db_connect_new());
$sbase = $root . '/storage/backups/' . backup_set_base($plainSet);
$m = json_decode((string)file_get_contents($sbase . '.manifest.json'), true);
check('files: a scheduled backup has a files archive by default', is_file($sbase . '.files.tar.gz') && is_array($m['files'] ?? null) && ($m['files']['file'] ?? '') === basename($sbase) . '.files.tar.gz');
$refs = $rows('SELECT COUNT(*) FROM shipment_files') + $rows("SELECT COUNT(*) FROM shipment_pod WHERE signature_path<>''");
check('files: every referenced file is in the archive with its hash', count(array_filter(array_keys($m['files']['entries']), static fn ($k) => str_starts_with($k, 'shipment-files/'))) === $refs && $m['files']['missing'] === [] && $m['files']['hash_mismatch'] === []);
$keyBytes = (string)file_get_contents($keyPath);
$archText = (string)gzdecode((string)file_get_contents($sbase . '.files.tar.gz'));
check('files: a plain (unencrypted) set never holds the 2FA key', $m['files']['totp_key'] === 'not_included_unencrypted' && !str_contains($archText, $keyBytes) && !str_contains($archText, 'secrets/totp.key'));
$scratch = $root . '/scratch-storage';
mkdir($scratch);
$rf = restore_files($sbase . '.files.tar.gz', $scratch, true, $m);
check('files: restored into an empty folder, every hash checked', $rf['ok'] && $rf['restored'] === count($m['files']['entries']), implode('; ', $rf['errors']));
$sameAll = true;
foreach ($m['files']['entries'] as $rel => $sha) {
    $sameAll = $sameAll && is_file($scratch . '/' . $rel) && hash_file('sha256', $scratch . '/' . $rel) === $sha;
}
check('files: restored files identical', $sameAll);
$rf2 = restore_files($sbase . '.files.tar.gz', $scratch, true, $m);
check('files: restoring again over identical files is harmless (nothing overwritten)', $rf2['ok'] && $rf2['restored'] === 0);
// encrypted set: the key is inside, and comes back with --restore-secrets
$pair = sodium_crypto_box_keypair();
save_setting('backup_public_key', base64_encode(sodium_crypto_box_publickey($pair)));
$encSet = backup_create('scheduled', 'cli', db_connect_new());
$ebase = $root . '/storage/backups/' . backup_set_base($encSet);
$em = json_decode((string)file_get_contents($ebase . '.manifest.json'), true);
check('encrypted: dump and files archive are .fncb, the key is included', str_ends_with($encSet, '.fncb') && is_file($ebase . '.files.tar.gz.fncb') && $em['files']['totp_key'] === 'included' && $em['files']['totp_key_fingerprint'] === hash('sha256', $keyBytes));
backup_decrypt_file($ebase . '.sql.gz.fncb', $ebase . '.sql.gz', $pair);
backup_decrypt_file($ebase . '.files.tar.gz.fncb', $ebase . '.files.tar.gz', $pair);
check('encrypted: the decrypted dump verifies against the manifest', restore_verify($ebase . '.sql.gz')['ok']);
$scratch2 = $root . '/scratch-storage-2';
mkdir($scratch2);
$rf3 = restore_files($ebase . '.files.tar.gz', $scratch2, false, $em);
check('encrypted: without --restore-secrets the key is not written', $rf3['ok'] && !is_file($scratch2 . '/secrets/totp.key'));
$scratch3 = $root . '/scratch-storage-3';
mkdir($scratch3);
$rf4 = restore_files($ebase . '.files.tar.gz', $scratch3, true, $em);
check('encrypted: with --restore-secrets the same key comes back', $rf4['ok'] && is_file($scratch3 . '/secrets/totp.key') && file_get_contents($scratch3 . '/secrets/totp.key') === $keyBytes);
mkdir($scratch2 . '/secrets', 0700, true);
file_put_contents($scratch2 . '/secrets/totp.key', 'another key');
$rf5 = restore_files($ebase . '.files.tar.gz', $scratch2, true, $em);
check('encrypted: a different existing key is never overwritten', !$rf5['ok'] && file_get_contents($scratch2 . '/secrets/totp.key') === 'another key');
save_setting('backup_public_key', '');
// a missing file is reported, the backup still succeeds
$oneRow = (string)$pdo->query("SELECT file_path FROM shipment_files ORDER BY id LIMIT 1")->fetchColumn();
rename($filesDir . '/' . $oneRow, $filesDir . '/' . $oneRow . '.away');
$mset = backup_create('scheduled', 'cli', db_connect_new());
$mm = json_decode((string)file_get_contents($root . '/storage/backups/' . backup_set_base($mset) . '.manifest.json'), true);
check('files: a missing file is listed in the manifest, the backup is still made', ($mm['files']['missing'] ?? []) === [$oneRow]);
check('System health: the missing file is reported', shipment_files_missing() === [$oneRow]);
rename($filesDir . '/' . $oneRow . '.away', $filesDir . '/' . $oneRow);
save_setting('backup_include_files', '0');
$noFiles = backup_create('scheduled', 'cli', db_connect_new());
check('setting off: the scheduled backup has no files archive', !is_file($root . '/storage/backups/' . backup_set_base($noFiles) . '.files.tar.gz'));
save_setting('backup_include_files', '1');
// whole set through the command line tool: restore DB + files into a separate database and folder
$t3 = $emptyDb('r3');
$liveSum = static fn (): string => json_encode($pdo->query('CHECKSUM TABLE shipments, history, shipment_files, shipment_pod')->fetchAll(PDO::FETCH_NUM));
$liveBefore = $liveSum();
file_put_contents($root . '/config.php', '<?php return ' . var_export(['db' => $base + ['name' => $dbName]], true) . ';');
$cliOut = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/fncontrol-restore.php') . ' ' . escapeshellarg($sbase . '.sql.gz') . ' --target-db ' . escapeshellarg($t3) . ' --files ' . escapeshellarg($sbase . '.files.tar.gz') . ' --files-dir ' . escapeshellarg($root . '/scratch-cli') . ' --yes 2>&1', $cliOut, $cliCode);
check('CLI: restore of database and files into a separate empty database', $cliCode === 0 && str_contains(implode("\n", $cliOut), 'RESTORE OK'), implode(' / ', $cliOut));
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/fncontrol-restore.php') . ' ' . escapeshellarg($sbase . '.sql.gz') . ' --yes 2>&1', $cliOut2, $cliCode2);
check('CLI: the live database is refused while maintenance mode is off', $cliCode2 === 3);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/fncontrol-restore.php') . ' ' . escapeshellarg($sbase . '.sql.gz') . ' --target-db ' . escapeshellarg($t3) . ' --yes 2>&1', $cliOut3, $cliCode3);
check('CLI: a database that is not empty is refused', $cliCode3 === 3);
check('CLI: the live database was not touched by the rehearsal (checksums unchanged)', $liveSum() === $liveBefore);
$diff = $checksums($pdo, $dbName, $t3, ['shipments', 'shipment_files', 'shipment_pod', 'pallets', 'customers']);
check('CLI: the rehearsal database equals the live one', $diff === [], implode(',', $diff));

// ------------------------------------------------------------------ 6: orphan files
$orphan = $filesDir . '/' . gmdate('Y/m') . '/ORPHAN-loading-0000000000000000.jpg';
file_put_contents($orphan, 'x');
touch($orphan, time() - 2 * 86400);
$young = $filesDir . '/' . gmdate('Y/m') . '/YOUNG-loading-0000000000000000.jpg';
file_put_contents($young, 'y');
$referenced = $filesDir . '/' . (string)$pdo->query('SELECT file_path FROM shipment_files ORDER BY id LIMIT 1')->fetchColumn();
touch($referenced, time() - 400 * 86400);
$dry = shipment_files_orphan_sweep(true);
check('orphans: dry run lists only the old unreferenced file and moves nothing', $dry['moved'] === [gmdate('Y/m') . '/ORPHAN-loading-0000000000000000.jpg'] && is_file($orphan));
$sw = shipment_files_orphan_sweep();
check('orphans: the old unreferenced file goes to quarantine', !is_file($orphan) && is_file($filesDir . '/.orphaned/' . gmdate('Ymd') . '/' . gmdate('Y/m') . '/ORPHAN-loading-0000000000000000.jpg'));
check('orphans: a young file and an old referenced file stay', is_file($young) && is_file($referenced));
$sw2 = shipment_files_orphan_sweep(false, time() + 31 * 86400);
check('orphans: quarantine older than 30 days is deleted', $sw2['quarantine_deleted'] === 1 && !is_dir($filesDir . '/.orphaned/' . gmdate('Ymd')));
@unlink($young); // moved by the second sweep (31 days later it is old and unreferenced)

fn_harness_finish('v2100_data_integrity_mariadb');
