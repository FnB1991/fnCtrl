<?php

declare(strict_types=1);
/*
 * 2.10.1: operations against a REAL MariaDB and the real command-line tools (behaviour, no source text):
 * - R1 cron tools in normal mode, during maintenance (flag file and setting) and without config.php: exit codes,
 *   stderr reasons, nothing deleted or moved during maintenance, backups and the licence check keep running.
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
[$c, $o, $e] = $tool('fncontrol-license-check.php');
check('R1 normal: licence check exit 0 (no licence installed)', $c === 0 && trim($o) === 'no-licence', "exit {$c} out {$o} err {$e}");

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
    [$c, $o, $e] = $tool('fncontrol-license-check.php');
    check("R1 maintenance ({$label}): licence check still runs, exit 0", $c === 0 && trim($o) === 'no-licence', "exit {$c} out {$o} err {$e}");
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
    [$c, $o, $e] = $tool($script);
    check("R1 no config.php: {$script} exit 3 with the reason on stderr", $c === 3 && str_contains($e, 'config.php') && $o === '', "exit {$c} out {$o} err {$e}");
}
rename($configFile . '.away', $configFile);

fn_harness_finish('v2101_operations_mariadb');
