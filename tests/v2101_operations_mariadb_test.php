<?php

declare(strict_types=1);
/*
 * 2.10.1: operations against a REAL MariaDB and the real command-line tools (behaviour, no source text):
 * - R1 cron tools in normal mode, during maintenance (flag file and setting) and without config.php: exit codes,
 *   stderr reasons, nothing deleted or moved during maintenance, backups and the licence check keep running.
 * - R3 not enough disk space for the files archive: the dump is kept and verifies, the archive is skipped, the failure
 *   is recorded (manifest, History, System health) and the backup tool exits 2.
 * - R4 restore in batches: format 1 and format 2 restores are CHECKSUM-equal across batch boundaries; a failed restore
 *   rolls back its open batch, reports the tables it created, and --cleanup drops exactly those (target empty again).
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
    echo "SKIP v2101 operations on MariaDB (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
// the checks after the installation run in a second PHP process (current_user() keeps the signed-out state of the
// installation for the rest of a process)
$phase2 = ($argv[1] ?? '') === 'phase2';
$dbName = $phase2 ? (string)$argv[2] : 'fnit_v2101' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$phase2) {
    $server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
// a private copy of the application: the tools run from its bin/ and write its storage/
$repo = dirname(__DIR__);
$root = $phase2 ? (string)$argv[3] : sys_get_temp_dir() . '/fnv2101-' . bin2hex(random_bytes(5));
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
$appConfig = ['timezone' => 'Europe/Amsterdam', 'base_url' => 'https://fnctrl.example.test', 'installed' => true, 'app_secret' => str_repeat('a', 64)];
$GLOBALS['CONFIG'] = ['db' => $base + ['name' => $dbName], 'app' => $appConfig];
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
$configFile = $root . '/config.php';
file_put_contents($configFile, '<?php return ' . var_export(['db' => $base + ['name' => $dbName], 'app' => $appConfig], true) . ';');
/** runs a tool of the copy; returns [exit code, stdout, stderr] */
$tool = static function (string $script, array $args = []) use ($root): array {
    $cmd = array_merge([PHP_BINARY, $root . '/bin/' . $script], $args);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($p)) {
        return [-1, '', 'proc_open failed'];
    }
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), $out, $err];
};
$rows = static fn (string $sql): int => (int)$pdo->query($sql)->fetchColumn();
$setting = static fn (string $k): string => (string)($pdo->query('SELECT setting_value FROM settings WHERE setting_key=' . $pdo->quote($k))->fetchColumn() ?: '');
$backupDir = $root . '/storage/backups';
$filesDir = $root . '/storage/shipment-files';
$flag = $root . '/storage/updates/maintenance.flag';
/** an old scheduled backup set, older than any retention, plus three newer ones so it is not one of the newest three */
$oldSets = static function () use ($backupDir): string {
    @mkdir($backupDir, 0750, true);
    $old = $backupDir . '/cmr-scheduled-20200101-000000-aaaaaaaa.sql.gz';
    file_put_contents($old, (string)gzencode("-- old\n"));
    touch($old, time() - 400 * 86400);
    for ($i = 1; $i <= 3; $i++) {
        $f = $backupDir . '/cmr-scheduled-2026010' . $i . '-000000-bbbbbbb' . $i . '.sql.gz';
        file_put_contents($f, (string)gzencode("-- newer\n"));
        touch($f, time() - $i * 3600);
    }
    return $old;
};
$orphanFile = static function () use ($filesDir): string {
    $o = $filesDir . '/' . gmdate('Y/m') . '/R1ORPHAN-loading-0000000000000000.jpg';
    @mkdir(dirname($o), 0750, true);
    file_put_contents($o, 'x');
    touch($o, time() - 3 * 86400);
    return $o;
};

// ------------------------------------------------------------------ R1 normal mode
[$c, $o, $e] = $tool('fncontrol-backup.php');
check('R1 normal: backup exit 0 and prints the file name', $c === 0 && preg_match('/^cmr-scheduled-.*\.sql\.gz/', trim($o)) === 1, "exit {$c} out {$o} err {$e}");
check('R1 normal: backup_scheduled_at is set', (int)$setting('backup_scheduled_at') > time() - 120);
$old = $oldSets();
$orphan = $orphanFile();
[$c, $o, $e] = $tool('fncontrol-backup.php');
check('R1 normal: retention removes the old backup set', $c === 0 && !is_file($old), "exit {$c} err {$e}");
[$c, $o, $e] = $tool('fncontrol-housekeeping.php');
check('R1 normal: housekeeping exit 0, orphan moved to quarantine', $c === 0 && str_contains($o, 'Privacy housekeeping done') && !is_file($orphan), "exit {$c} out {$o} err {$e}");
[$c, $o, $e] = $tool('fncontrol-housekeeping.php', ['--webhooks']);
check('R1 normal: housekeeping --webhooks exit 0', $c === 0 && str_contains($o, 'Webhook deliveries sent: 0'), "exit {$c} out {$o} err {$e}");
// 2.13.0: without a licence the check registers the installation with the supplier. Mark a registration attempt
// as just made, so the tool takes the "skipped" path and the test never contacts the real registration server.
$pdo->exec("INSERT INTO settings(setting_key,setting_value) VALUES('license_register_tried_at','" . (time() + 3600) . "') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
[$c, $o, $e] = $tool('fncontrol-license-check.php', ['--no-delay']);
check('R1 normal: licence check exit 0 (no licence installed)', $c === 0 && trim($o) === 'register:skipped', "exit {$c} out {$o} err {$e}");

// ------------------------------------------------------------------ R1 maintenance (flag file, then setting)
foreach (['flag file' => 'flag', 'setting maintenance_mode' => 'setting'] as $label => $how) {
    if ($how === 'flag') {
        @mkdir(dirname($flag), 0750, true);
        file_put_contents($flag, 'test');
    } else {
        $pdo->exec("INSERT INTO settings(setting_key,setting_value) VALUES('maintenance_mode','1') ON DUPLICATE KEY UPDATE setting_value='1'");
    }
    $old = $oldSets();
    $orphan = $orphanFile();
    $before = count(glob($backupDir . '/cmr-scheduled-*.sql.gz') ?: []);
    $hkAt = $setting('privacy_housekeeping_at');
    [$c, $o, $e] = $tool('fncontrol-backup.php');
    check("R1 maintenance ({$label}): backup still runs, exit 0, a new dump is written", $c === 0 && count(glob($backupDir . '/cmr-scheduled-*.sql.gz') ?: []) === $before + 1, "exit {$c} out {$o} err {$e}");
    check("R1 maintenance ({$label}): retention is not applied and stderr says so", is_file($old) && str_contains($e, 'maintenance mode is on') && str_contains($e, 'not removed'), $e);
    [$c, $o, $e] = $tool('fncontrol-housekeeping.php');
    check("R1 maintenance ({$label}): housekeeping exit 4 with the reason on stderr", $c === 4 && str_contains($e, 'skipped: maintenance mode is on'), "exit {$c} out {$o} err {$e}");
    check("R1 maintenance ({$label}): no orphan sweep (file stays), no housekeeping timestamp", is_file($orphan) && $setting('privacy_housekeeping_at') === $hkAt);
    [$c, $o, $e] = $tool('fncontrol-housekeeping.php', ['--webhooks']);
    check("R1 maintenance ({$label}): housekeeping --webhooks exit 4", $c === 4 && str_contains($e, 'skipped'), "exit {$c} err {$e}");
    [$c, $o, $e] = $tool('fncontrol-housekeeping.php', ['--check-files']);
    check("R1 maintenance ({$label}): --check-files (read-only) still runs and lists the orphan", $c === 0 && str_contains($o, 'R1ORPHAN-loading') && is_file($orphan), "exit {$c} out {$o} err {$e}");
    [$c, $o, $e] = $tool('fncontrol-license-check.php', ['--no-delay']);
    check("R1 maintenance ({$label}): licence check still runs, exit 0", $c === 0 && trim($o) === 'register:skipped', "exit {$c} out {$o} err {$e}");
    [$c, $o, $e] = $tool('fncontrol-verify-customers.php');
    check("R1 maintenance ({$label}): a tool without maintenance permission exits 4 with the reason", $c === 4 && str_contains($e, 'fncontrol-verify-customers.php does not run during maintenance'), "exit {$c} out {$o} err {$e}");
    // the purge functions refuse by themselves too
    unset($GLOBALS['_settings_cache']);
    check("R1 maintenance ({$label}): shipment_files_orphan_sweep() moves nothing", shipment_files_orphan_sweep()['moved'] === [] && is_file($orphan));
    check("R1 maintenance ({$label}): pod_purge_old() deletes nothing", pod_purge_old() === 0);
    if ($how === 'flag') {
        unlink($flag);
    } else {
        $pdo->exec("UPDATE settings SET setting_value='0' WHERE setting_key='maintenance_mode'");
    }
    unset($GLOBALS['_settings_cache']);
    unlink($orphan);
}

// ------------------------------------------------------------------ R1 missing config.php
rename($configFile, $configFile . '.away');
foreach (['fncontrol-backup.php', 'fncontrol-housekeeping.php', 'fncontrol-license-check.php', 'fncontrol-verify-customers.php'] as $script) {
    [$c, $o, $e] = $tool($script, $script === 'fncontrol-license-check.php' ? ['--no-delay'] : []);
    check("R1 no config.php: {$script} exit 3 with the reason on stderr", $c === 3 && str_contains($e, 'config.php') && $o === '', "exit {$c} out {$o} err {$e}");
}
rename($configFile . '.away', $configFile);

// ------------------------------------------------------------------ R3 not enough free space for the files archive
require_once $root . '/app/core/backup_health.php';
$pdo->exec("INSERT INTO carriers(name,active) VALUES('DSV',1)");
$sh = save_shipment(['company' => 'Space Test BV', 'street' => 'Weg 1', 'postcode_city' => '5928 Venlo', 'country' => 'NL', 'pallets' => 1, 'ctn' => 1, 'gross_kg' => 10, 'goods' => 'Parts', 'instructions' => '', 'planned_carrier' => 'DSV', 'crn' => [1 => 'CRN-R3-' . bin2hex(random_bytes(3))], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
$rel = gmdate('Y/m') . '/' . $sh . '-loading-' . bin2hex(random_bytes(8)) . '.jpg';
@mkdir(dirname($filesDir . '/' . $rel), 0750, true);
file_put_contents($filesDir . '/' . $rel, random_bytes(4096));
$pdo->prepare("INSERT INTO shipment_files(sh,kind,file_path,mime,bytes,sha256,created_at) VALUES(?,'loading',?,'image/jpeg',4096,?,UTC_TIMESTAMP())")->execute([$sh, $rel, hash_file('sha256', $filesDir . '/' . $rel)]);
check('R3 estimate: at least the referenced bytes plus the 64 MB margin', backup_files_space_needed([$rel => ''], false) >= 4096 + 64 * 1048576 && backup_files_space_needed([$rel => ''], true) > backup_files_space_needed([$rel => ''], false));
$GLOBALS['FN_TEST_DISK_FREE'] = 1048576; // 1 MB free
$name = backup_create('scheduled', 'cli', db_connect_new(), true);
unset($GLOBALS['FN_TEST_DISK_FREE']);
$sbase = $backupDir . '/' . backup_set_base($name);
check('R3: the database dump is written and verifies', is_file($backupDir . '/' . $name) && restore_verify($backupDir . '/' . $name)['ok']);
check('R3: no files archive and no partial file left', glob($sbase . '.files.tar.gz*') === [] && glob($backupDir . '/*.partial') === []);
$mf = json_decode((string)file_get_contents($sbase . '.manifest.json'), true);
check('R3: the manifest records the failure with the reason', is_array($mf) && str_contains((string)($mf['files']['error'] ?? ''), 'Not enough free disk space'));
check('R3: backup_last_files_error() reports it', str_contains(backup_last_files_error(), 'Not enough free disk space'));
check('R3: History records "Backup files failed"', $rows("SELECT COUNT(*) FROM history WHERE event_type='Backup files failed'") >= 1);
$hc = backup_health_checks($backupDir, time(), time(), true, false, 0, static fn (int $t): string => (string)$t);
$hf = array_values(array_filter($hc, static fn (array $c): bool => $c['label'] === t('health_backup_files')));
check('R3: System health shows the files archive as failed', ($hf[0]['state'] ?? '') === 'error' && str_contains($hf[0]['hint'] ?? '', 'Not enough free disk space'));
// the real command-line tool with the same simulated free space: exit 2, dump kept, reason on stderr
$prepend = $root . '/r3-prepend.php';
file_put_contents($prepend, "<?php define('FNCONTROL_TEST_BOOTSTRAP', true); \$GLOBALS['FN_TEST_DISK_FREE'] = 1048576;\n");
$before = count(glob($backupDir . '/cmr-scheduled-*.sql.gz') ?: []);
$p = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $prepend, $root . '/bin/fncontrol-backup.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
$o = (string)stream_get_contents($pipes[1]);
$e = (string)stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$c = proc_close($p);
check('R3 CLI: exit 2, the dump is kept, stderr gives the reason', $c === 2 && count(glob($backupDir . '/cmr-scheduled-*.sql.gz') ?: []) === $before + 1 && str_contains($e, 'Not enough free disk space'), "exit {$c} out {$o} err {$e}");
[$c, $o, $e] = $tool('fncontrol-backup.php');
check('R3 CLI: with enough space the next backup has its files archive again (exit 0)', $c === 0 && glob($backupDir . '/' . backup_set_base(trim($o)) . '.files.tar.gz') !== [], "exit {$c} err {$e}");

// ------------------------------------------------------------------ R4 restore in batches, failure and --cleanup
require_once $root . '/tests/fixtures/backup_v293_writer.php';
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
$tableCount = static fn (string $db): int => (int)$server->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=' . $server->quote($db))->fetchColumn();
// more rows than two batches in one table, with UTF-8 text
$ins = $pdo->prepare("INSERT INTO history(event_id,ts,user_login,sh,event_type,details,source) VALUES(UUID(),UTC_TIMESTAMP(),'probe',NULL,'Restore batch probe',?,'cli')");
$pdo->beginTransaction();
for ($i = 0; $i < 2 * FN_RESTORE_BATCH + 357; $i++) {
    $ins->execute(['Zeile ' . $i . " 'Ä' \\ ✓"]);
}
$pdo->commit();
$tables = array_map('strval', $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME NOT IN ('history','settings')")->fetchAll(PDO::FETCH_COLUMN));
$checksums = static function (string $dbA, string $dbB, array $tables) use ($pdo): array {
    $diff = [];
    foreach ($tables as $t) {
        $x = $pdo->query('CHECKSUM TABLE `' . $dbA . '`.`' . $t . '`')->fetch(PDO::FETCH_NUM)[1] ?? 'x';
        $y = $pdo->query('CHECKSUM TABLE `' . $dbB . '`.`' . $t . '`')->fetch(PDO::FETCH_NUM)[1] ?? 'y';
        if ((string)$x !== (string)$y) {
            $diff[] = $t;
        }
    }
    return $diff;
};
$histHash = static fn (string $db, int $n): string => hash('sha256', (string)json_encode($pdo->query('SELECT * FROM `' . $db . '`.history ORDER BY id LIMIT ' . $n)->fetchAll(PDO::FETCH_NUM)));
// format 2
$f2 = $backupDir . '/' . backup_create('before-migrations', 'cli', db_connect_new(), false);
$m2 = json_decode((string)file_get_contents($backupDir . '/' . backup_set_base(basename($f2)) . '.manifest.json'), true);
$t2 = $emptyDb('r4f2');
$r2 = restore_database(db_connect_new($t2), $f2);
check('R4 format 2: restored in batches without error', $r2['ok'] && $r2['statements'] > 2 * FN_RESTORE_BATCH, implode('; ', $r2['errors']));
check('R4 format 2: every table CHECKSUM-equal', ($d = $checksums($dbName, $t2, $tables)) === [], implode(',', $d));
$hn = (int)$m2['database']['tables']['history'];
check('R4 format 2: history identical (' . $hn . ' rows, more than two batches)', $hn > 2 * FN_RESTORE_BATCH && $histHash($dbName, $hn) === $histHash($t2, $hn));
check('R4 format 2: created_tables lists every restored table', count($r2['created_tables']) === $tableCount($t2));
// format 1 (the 2.9.3 writer)
$f1 = $root . '/storage/r4-format1.sql.gz';
backup_v293_write($pdo, $f1);
$hn1 = (int)$pdo->query('SELECT COUNT(*) FROM history')->fetchColumn();
$t1 = $emptyDb('r4f1');
$r1 = restore_database(db_connect_new($t1), $f1);
check('R4 format 1: restored in batches, triggers re-created', $r1['ok'] && $r1['triggers_recreated'] === 2, implode('; ', $r1['errors']));
check('R4 format 1: every table CHECKSUM-equal', ($d = $checksums($dbName, $t1, $tables)) === [], implode(',', $d));
check('R4 format 1: history identical', $histHash($dbName, $hn1) === $histHash($t1, $hn1));
// a dump that verifies but fails while loading: the open batch is rolled back, the created tables are reported
$bad = $root . '/storage/r4-bad.sql.gz';
file_put_contents($bad, (string)gzencode("CREATE TABLE `r4a` (id INT PRIMARY KEY) ENGINE=InnoDB;\nINSERT INTO `r4a` (`id`) VALUES (1);\nINSERT INTO `r4a` (`id`) VALUES (2);\nCREATE TABLE `r4b` (id INT PRIMARY KEY, v INT) ENGINE=InnoDB;\nINSERT INTO `r4b` (`id`,`v`) VALUES (1,1);\nINSERT INTO `r4b` (`id`,`v`) VALUES (2,2,2);\n"));
$tb = $emptyDb('r4bad');
$cb = db_connect_new($tb);
$rb = restore_database($cb, $bad);
check('R4 failure: reported, with the lines of the failed batch', !$rb['ok'] && str_contains(implode(' ', $rb['errors']), 'lines 5-6'), implode('; ', $rb['errors']));
check('R4 failure: created_tables are exactly the two tables of this run', $rb['created_tables'] === ['r4a', 'r4b']);
check('R4 failure: the rows of the failed batch were rolled back', ($x = (int)$cb->query('SELECT COUNT(*) FROM r4b')->fetchColumn()) === 0 && ($y = (int)$cb->query('SELECT COUNT(*) FROM r4a')->fetchColumn()) === 2, "r4b $x r4a " . ($y ?? '-') . ' ' . implode(';', $rb['errors']));
$server->exec('CREATE TABLE `' . $tb . '`.`not_from_restore` (id INT)');
$cl = restore_cleanup($cb, $rb['created_tables']);
check('R4 cleanup: drops only the tables of the run (another table stays)', $cl['dropped'] === ['r4a', 'r4b'] && $cl['errors'] === [] && $tableCount($tb) === 1);
// through the command-line tool
$restoreCli = static function (array $args) use ($root): array {
    $p = proc_open(array_merge([PHP_BINARY, $root . '/bin/fncontrol-restore.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    $o = (string)stream_get_contents($pipes[1]);
    $e = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), $o, $e];
};
$tc = $emptyDb('r4cli');
[$c, $o] = $restoreCli([$bad, '--target-db', $tc, '--yes']);
check('R4 CLI without --cleanup: exit 1, the partly loaded tables stay for inspection', $c === 1 && str_contains($o, 'RESTORE INCOMPLETE') && $tableCount($tc) === 2, $o);
$tc2 = $emptyDb('r4cli2');
[$c, $o] = $restoreCli([$bad, '--target-db', $tc2, '--cleanup', '--yes']);
check('R4 CLI --cleanup: exit 1, the target is empty again', $c === 1 && str_contains($o, 'Cleanup: 2 tables') && str_contains($o, 'target is empty again') && $tableCount($tc2) === 0, $o);
[$c, $o] = $restoreCli([$f2, '--target-db', $tc2, '--cleanup', '--yes']);
check('R4 CLI: the retry into the cleaned target succeeds', $c === 0 && str_contains($o, 'RESTORE OK'), $o);
check('R4 CLI: --cleanup never touches a successful restore', $tableCount($tc2) === $tableCount($t2));

// the documented recovery of quarantined files (ROLLBACK.md, "Files after restoring an older backup"), as written
$doc = (string)file_get_contents($repo . '/release/production/ROLLBACK.md');
preg_match('/      cd storage\/shipment-files\n(.*?)\n      done\n/s', $doc, $mm);
check('R4 doc: the quarantine recovery snippet is in ROLLBACK.md', isset($mm[1]));
$qRel = gmdate('Y/m') . '/' . $sh . '-loading-' . bin2hex(random_bytes(8)) . '.jpg';
$pdo->prepare("INSERT INTO shipment_files(sh,kind,file_path,mime,bytes,sha256,created_at) VALUES(?,'loading',?,'image/jpeg',1,'',UTC_TIMESTAMP())")->execute([$sh, $qRel]);
@mkdir($filesDir . '/.orphaned/20260101/' . dirname($qRel), 0750, true);
file_put_contents($filesDir . '/.orphaned/20260101/' . $qRel, 'q');
$script = 'cd ' . escapeshellarg($filesDir) . "\n" . str_replace('php ../../bin/', escapeshellarg(PHP_BINARY) . ' ../../bin/', preg_replace('/^      /m', '', ($mm[1] ?? '')) . "\ndone\n");
exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $snOut, $snCode);
check('R4 doc: the snippet moves the quarantined file back to its path', is_file($filesDir . '/' . $qRel) && !is_file($filesDir . '/.orphaned/20260101/' . $qRel) && str_contains(implode("\n", $snOut), 'restored ' . $qRel), implode(' / ', $snOut));
[$c, $o] = $tool('fncontrol-housekeeping.php', ['--check-files']);
check('R4 doc: --check-files no longer lists it', !str_contains($o, $qRel), $o);

fn_harness_finish('v2101_operations_mariadb');
