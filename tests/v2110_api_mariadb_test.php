<?php

declare(strict_types=1);
/*
 * 2.11.0: API and webhooks against a REAL MariaDB (behaviour):
 * - R6 webhook claim: parallel workers send each delivery exactly once; a worker that dies after its claim leaves the
 *   delivery pending, and it is sent once the claim has expired (at-least-once);
 * Same switches as tests/mariadb_integration_test.php. The API answers through FnApiTestResponse (FNCONTROL_API_TEST).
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
    echo "SKIP v2110 API on MariaDB (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
const FNCONTROL_API_TEST = true;
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
// worker mode: php <this file> worker <db> <root> <out file> <start flag> (one parallel webhook worker)
$worker = ($argv[1] ?? '') === 'worker';
$dbName = $worker ? (string)$argv[2] : 'fnit_api' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$worker) {
    $server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}

// a private copy of the application, so the installation writes its storage/ there
$repo = dirname(__DIR__);
$root = $worker ? (string)$argv[3] : sys_get_temp_dir() . '/fnapi-' . bin2hex(random_bytes(5));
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
foreach ($worker ? [] : ['app', 'sql', 'lang', 'data', 'VERSION'] as $p) {
    if (file_exists($repo . '/' . $p)) {
        $copy($repo . '/' . $p, $root . '/' . $p);
    }
}
// the 2FA/encryption key of this test lives in the temporary copy, never in the real storage/
define('FN_TEST_TOTP_KEY_PATH', $root . '/storage/secrets/totp.key');
register_shutdown_function(static function () use ($server, $dbName, $root, $worker): void {
    if ($worker) {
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
foreach (['db', 'helpers', 'history_text', 'references', 'customer_verification', 'customer_quality', 'license', 'auth', 'totp', 'pdf', 'shipments', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install', 'mailer', 'password_links', 'api'] as $f) {
    require_once $root . '/app/core/' . $f . '.php';
}
if ($worker) {
    // wait for the start flag so all workers claim at the same moment
    $until = microtime(true) + 20;
    while (!is_file((string)$argv[5]) && microtime(true) < $until) {
        usleep(2000);
    }
    $out = (string)$argv[4];
    $n = webhook_deliver_due(200, static function (string $url, array $headers, string $body) use ($out): int {
        foreach ($headers as $h) {
            if (str_starts_with($h, 'X-fnCtrl-Delivery: ')) {
                file_put_contents($out, substr($h, 19) . ' ' . getmypid() . "\n", FILE_APPEND | LOCK_EX);
            }
        }
        usleep(30000); // a slow receiver widens the window in which two workers could collide
        return 200;
    });
    echo "SENT {$n}\n";
    exit(0);
}
$install = install_run($root, ['lang' => 'en', 'timezone' => 'Europe/Amsterdam', 'admin_login' => 'owner', 'admin_name' => 'Owner Test', 'admin_password' => 'Integration-Test-Pass-1', 'admin_must_change' => false, 'admin_2fa_required' => false, 'sender_name' => 'Test Sender BV', 'place_city' => 'Venlo'], static function (string $k): void {
});
$pdo = db();
$uid = (int)$install['admin_id'];
$_SESSION['uid'] = $uid;
$pdo->prepare("INSERT INTO carriers(name,active) VALUES('DSV',1)")->execute();
save_setting('api_enabled', '1');
save_setting('webhook_url', 'https://hooks.example.test/fnctrl');
save_setting('webhook_events', implode(' ', FN_WEBHOOK_EVENTS));
save_setting('webhook_secret_enc', totp_encrypt_secret('whsec_test'));
$rows = static fn (string $sql): int => (int)$pdo->query($sql)->fetchColumn();
$enqueue = static function (int $n) use ($pdo): void {
    $ins = $pdo->prepare("INSERT INTO webhook_deliveries(event,sh,payload,status,next_attempt_at,created_at) VALUES('ping',NULL,?,'pending',UTC_TIMESTAMP() - INTERVAL 1 SECOND,UTC_TIMESTAMP())");
    for ($i = 0; $i < $n; $i++) {
        $ins->execute([(string)json_encode(['id' => uuidv4(), 'event' => 'ping', 'n' => $i])]);
    }
};

// ------------------------------------------------------------------ R6 parallel workers
$enqueue(40);
$out = $root . '/sent.txt';
$flag = $root . '/go.flag';
$procs = [];
for ($i = 0; $i < 6; $i++) {
    $procs[] = proc_open([PHP_BINARY, __FILE__, 'worker', $dbName, $root, $out, $flag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
usleep(300000);
touch($flag);
$workerOut = '';
foreach ($procs as $i => $p) {
    $workerOut .= stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]);
    proc_close($p);
}
$lines = array_filter(explode("\n", (string)@file_get_contents($out)));
$ids = array_map(static fn (string $l): string => explode(' ', $l)[0], $lines);
$pids = array_unique(array_map(static fn (string $l): string => explode(' ', $l)[1] ?? '', $lines));
check('R6 parallel: 6 workers sent 40 deliveries exactly once each', count($ids) === 40 && count(array_unique($ids)) === 40, count($ids) . ' sends, ' . count(array_unique($ids)) . ' distinct; ' . trim($workerOut));
check('R6 parallel: the work was shared by more than one worker', count($pids) > 1, implode(',', $pids));
check('R6 parallel: every delivery is marked delivered with one attempt', $rows("SELECT COUNT(*) FROM webhook_deliveries WHERE status='delivered' AND attempts=1") === 40);

// ------------------------------------------------------------------ R6 a worker dies after its claim
$pdo->exec('DELETE FROM webhook_deliveries');
$enqueue(1);
$id = $rows('SELECT MAX(id) FROM webhook_deliveries');
$sent = [];
$send = static function (string $url, array $headers, string $body) use (&$sent): int {
    $sent[] = $body;
    return 200;
};
$GLOBALS['FN_TEST_FAULTS'] = ['webhook_claimed' => 0];
$crashed = false;
try {
    webhook_deliver_due(10, $send);
} catch (Throwable $e) {
    $crashed = true;
}
unset($GLOBALS['FN_TEST_FAULTS']);
check('R6 crash: the worker stopped right after its claim, nothing sent', $crashed && $sent === []);
check('R6 crash: the delivery stays pending, no attempt counted, claimed about 10 minutes ahead', $rows("SELECT COUNT(*) FROM webhook_deliveries WHERE id={$id} AND status='pending' AND attempts=0 AND next_attempt_at > UTC_TIMESTAMP() + INTERVAL 9 MINUTE") === 1);
check('R6 crash: another worker does not send it while the claim holds', webhook_deliver_due(10, $send) === 0 && $sent === []);
$pdo->exec("UPDATE webhook_deliveries SET next_attempt_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id={$id}"); // the 10 minutes have passed
check('R6 crash: after the claim expires the delivery is sent once (at-least-once)', webhook_deliver_due(10, $send) === 1 && count($sent) === 1 && $rows("SELECT COUNT(*) FROM webhook_deliveries WHERE id={$id} AND status='delivered'") === 1);
check('R6: a delivered row is never claimed again', webhook_deliver_due(10, $send) === 0 && count($sent) === 1);

// a failed answer still schedules the retry (claim does not replace the back-off)
$enqueue(1);
$id = $rows('SELECT MAX(id) FROM webhook_deliveries');
webhook_deliver_due(10, static fn (): int => 500);
check('R6: a 500 answer counts one attempt and waits 1 minute (back-off unchanged)', $rows("SELECT COUNT(*) FROM webhook_deliveries WHERE id={$id} AND status='pending' AND attempts=1 AND last_code=500 AND next_attempt_at BETWEEN UTC_TIMESTAMP() + INTERVAL 50 SECOND AND UTC_TIMESTAMP() + INTERVAL 70 SECOND") === 1);

fn_harness_finish('v2110_api_mariadb');
