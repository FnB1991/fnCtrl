<?php

declare(strict_types=1);
/*
 * 2.11.0: security behaviour against a REAL MariaDB.
 * - R9 "Forgot password?": the answer takes the same time for a known and an unknown name (the e-mail is sent after
 *   the answer, here against a slow local SMTP server); every request counts towards the per-address limit, also for
 *   unknown names; another address is not affected; the per-account limit is unchanged; the sign-in throttle does not
 *   count reset requests;
 * Same switches as tests/mariadb_integration_test.php.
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
    echo "SKIP v2110 security on MariaDB (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
$dbName = 'fnit_sec' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

// a private copy of the application, so the installation writes its storage/ there
$repo = dirname(__DIR__);
$root = sys_get_temp_dir() . '/fnsec-' . bin2hex(random_bytes(5));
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
define('FN_TEST_TOTP_KEY_PATH', $root . '/storage/secrets/totp.key');
register_shutdown_function(static function () use ($server, $dbName, $root): void {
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
foreach (['db', 'helpers', 'history_text', 'references', 'customer_verification', 'customer_quality', 'license', 'auth', 'totp', 'pdf', 'shipments', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install', 'mailer', 'password_links', 'api'] as $f) {
    require_once $root . '/app/core/' . $f . '.php';
}
$install = install_run($root, ['lang' => 'en', 'timezone' => 'Europe/Amsterdam', 'admin_login' => 'owner', 'admin_name' => 'Owner Test', 'admin_password' => 'Integration-Test-Pass-1', 'admin_must_change' => false, 'admin_2fa_required' => false, 'sender_name' => 'Test Sender BV', 'place_city' => 'Venlo'], static function (string $k): void {
});
$pdo = db();
$rows = static fn (string $sql): int => (int)$pdo->query($sql)->fetchColumn();

// ------------------------------------------------------------------ R9 password reset timing and limits
$pdo->prepare("INSERT INTO users(login,display_name,password_hash,role,active,email,created_at) VALUES('anna','Anna Test',?,'operator',1,'anna@example.test',UTC_TIMESTAMP())")->execute([password_hash('x-Unused-Pass-1', PASSWORD_DEFAULT)]);
foreach (['mail_from' => 'noreply@example.test', 'smtp_host' => '127.0.0.1', 'smtp_encryption' => 'none', 'smtp_username' => '', 'mail_feature_reset' => '1'] as $k => $v) {
    save_setting($k, $v);
}
/** a slow local SMTP server for one session; returns [port, a function that waits for it and returns what it saw] */
function slow_smtp(): array
{
    $log = sys_get_temp_dir() . '/fn-fake-smtp-' . bin2hex(random_bytes(4)) . '.log';
    $proc = proc_open([PHP_BINARY, __DIR__ . '/support/fake_smtp.php', $log, 'slow'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int)trim((string)fgets($pipes[1]));
    return [$port, static function () use ($proc, $pipes, $log): string {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($proc);
        $seen = (string)@file_get_contents($log);
        @unlink($log);
        return $seen;
    }];
}
[$port, $done] = slow_smtp();
save_setting('smtp_port', (string)$port);
$GLOBALS['FN_TEST_AFTER_RESPONSE'] = [];
$t0 = microtime(true);
password_reset_request('anna', '198.51.100.20');
$known = microtime(true) - $t0;
$t0 = microtime(true);
password_reset_request('nobody-here', '198.51.100.21');
$unknown = microtime(true) - $t0;
$jobs = $GLOBALS['FN_TEST_AFTER_RESPONSE'];
check('R9 timing: a known name answers without waiting for the slow mail server', $known < 0.5, sprintf('%.3f s', $known));
check('R9 timing: known and unknown names answer in about the same time', abs($known - $unknown) < 0.25, sprintf('known %.3f s, unknown %.3f s', $known, $unknown));
check('R9 timing: the link exists, the e-mail waits for after the answer (one job, only for the known name)', count($jobs) === 1 && $rows("SELECT COUNT(*) FROM password_links WHERE purpose='reset' AND used_at IS NULL") === 1);
$t0 = microtime(true);
foreach ($jobs as $job) {
    $job();
}
$jobTime = microtime(true) - $t0;
$seen = $done();
check('R9 after the answer: the e-mail goes to the account\'s address through the (slow) server', $jobTime >= 1.5 && str_contains($seen, 'RCPT TO:<anna@example.test>') && str_contains($seen, 'Reset your fnCtrl password'), sprintf('%.3f s', $jobTime));
check('R9 after the answer: History records the e-mail', $rows("SELECT COUNT(*) FROM history WHERE event_type='Password reset requested' AND user_login='anna'") === 1);

// every request counts per address, also for unknown names
$GLOBALS['FN_TEST_AFTER_RESPONSE'] = [];
for ($i = 0; $i < FN_PASSWORD_RESET_PER_IP_HOUR; $i++) {
    password_reset_request('unknown-' . $i, '198.51.100.30');
}
check('R9 limit: 10 requests for unknown names from one address are not limited yet', $rows("SELECT COUNT(*) FROM history WHERE event_type='Password reset limited'") === 0);
$before = $rows("SELECT COUNT(*) FROM password_links WHERE purpose='reset'");
password_reset_request('anna', '198.51.100.30');
check('R9 limit: the 11th request from that address is limited, even for a real account (no link, no e-mail)', $rows("SELECT COUNT(*) FROM history WHERE event_type='Password reset limited' AND details='Too many requests from this address'") === 1
    && $rows("SELECT COUNT(*) FROM password_links WHERE purpose='reset'") === $before && $GLOBALS['FN_TEST_AFTER_RESPONSE'] === []);
password_reset_request('anna', '198.51.100.31');
check('R9 limit: another address is not affected', $rows("SELECT COUNT(*) FROM password_links WHERE purpose='reset'") === $before + 1 && count($GLOBALS['FN_TEST_AFTER_RESPONSE']) === 1);
password_reset_request('anna', '198.51.100.32');
password_reset_request('anna', '198.51.100.33');
check('R9 per account: the 4th link within the hour is refused (unchanged: 3 per account)', $rows("SELECT COUNT(*) FROM history WHERE event_type='Password reset limited' AND details='Too many requests for this account'") === 1);
check('R9 sign-in throttle: reset requests are not counted as failed sign-ins', login_attempt_count('ip=?', ['198.51.100.30']) === 0);
check('R9 storage: counted in login_attempts under a marker that can never be a login', $rows("SELECT COUNT(*) FROM login_attempts WHERE login=':password-reset' AND success=1 AND ip='198.51.100.30'") === 11);
$GLOBALS['FN_TEST_AFTER_RESPONSE'] = null;

fn_harness_finish('v2110_security_mariadb');
