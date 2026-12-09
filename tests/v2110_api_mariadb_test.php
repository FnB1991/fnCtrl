<?php

declare(strict_types=1);
/*
 * 2.11.0: API and webhooks against a REAL MariaDB (behaviour):
 * - R6 webhook claim: parallel workers send each delivery exactly once; a worker that dies after its claim leaves the
 *   delivery pending, and it is sent once the claim has expired (at-least-once);
 * - R5 order isolation: a new token reads, lists, downloads and cancels only its own orders; another token's order
 *   answers like a missing one; shipments:read-all reads all but cancels only its own; legacy tokens are unchanged;
 * - R7 settings refuse a typed private address; a delivery whose host resolves inside is refused and retried;
 * - R8 X-Forwarded-Proto is believed only from a trusted proxy (exact address or CIDR range);
 * - R16 the order list loads a page with a fixed number of queries and the same JSON as the single-order view.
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

// ------------------------------------------------------------------ R5 order isolation per token
/** one API call; returns [status, body, headers] */
function api_call(string $method, string $path, string $body = '', array $server = []): array
{
    $saved = $_SERVER;
    $_SERVER = array_merge($_SERVER, ['HTTPS' => 'on'], $server);
    try {
        api_handle($method, $path, $body);
    } catch (FnApiTestResponse $r) {
        return [$r->status, $r->body, $r->headers];
    } finally {
        $_SERVER = $saved;
    }
    return [0, [], []];
}
$scopesOf = static fn (string $token): string => (string)$pdo->query('SELECT scopes FROM api_tokens WHERE token_hash=' . $pdo->quote(hash('sha256', $token)))->fetchColumn();
$tokA = api_token_create('WMS A', ['shipments:write', 'shipments:read'], 365, 'owner');
$tokB = api_token_create('WMS B', ['shipments:write', 'shipments:read'], 365, 'owner');
$tokAll = api_token_create('Reporting', ['shipments:write', 'shipments:read', 'shipments:read-all'], 365, 'owner');
$tokLegacy = api_token_create('Old WMS', ['shipments:write', 'shipments:read'], 365, 'owner');
// a token created before 2.11.0 has only the scopes it was given
$pdo->exec("UPDATE api_tokens SET scopes='shipments:write shipments:read' WHERE token_hash=" . $pdo->quote(hash('sha256', $tokLegacy)));
check('R5 create: a new token is isolated by default (shipments:own added)', $scopesOf($tokA) === 'shipments:write shipments:read shipments:own', $scopesOf($tokA));
check('R5 create: read-all is stored only when chosen, without shipments:own', $scopesOf($tokAll) === 'shipments:write shipments:read shipments:read-all', $scopesOf($tokAll));
$refused = static function (array $scopes): string {
    try {
        api_token_create('X', $scopes, 365, 'owner');
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
};
check('R5 create: read-all without shipments:read is refused', $refused(['shipments:write', 'shipments:read-all']) === t('api_err_token_read_all'));
check('R5 create: read-all alone is refused (no real permission)', $refused(['shipments:read-all']) === t('api_err_token_scopes'));
check('R5 create: shipments:own cannot be chosen by hand (fnCtrl sets it)', $refused(['shipments:own']) === t('api_err_token_scopes'));
$H = static fn (string $t): array => ['HTTP_AUTHORIZATION' => 'Bearer ' . $t, 'CONTENT_TYPE' => 'application/json'];
$newOrder = static function (string $tok, string $ext, string $key) use ($H): int {
    $o = ['external_ref' => $ext, 'consignee' => ['company' => 'Acme GmbH', 'street' => 'Hauptstrasse 1', 'postcode_city' => '10115 Berlin', 'country_iso' => 'DE'], 'pallets' => 1, 'cartons' => 2, 'gross_weight_kg' => 10, 'references' => [['crn' => 'CRN-' . $ext, 'po' => 'PO-' . $ext]], 'planned_carrier' => 'DSV'];
    [$st, $b] = api_call('POST', '/v1/shipments', (string)json_encode($o), $H($tok) + ['HTTP_IDEMPOTENCY_KEY' => $key]);
    return $st === 201 ? (int)$b['id'] : 0;
};
$oA = $newOrder($tokA, 'A-1', 'same-key');
$oB = $newOrder($tokB, 'B-1', 'same-key');
$oB2 = $newOrder($tokB, 'B-2', 'b-2');
$oL = $newOrder($tokLegacy, 'L-1', 'l-1');
check('R5 setup: four orders created, the same Idempotency-Key works per token', $oA > 0 && $oB > 0 && $oB2 > 0 && $oL > 0 && $oA !== $oB);
$form = api_inbound_form_values((array)api_inbound_open($oB2));
$shB = save_shipment(['company' => $form['company'], 'street' => $form['street'], 'postcode_city' => $form['postcode_city'], 'country' => $form['country'], 'pallets' => $form['pallets'], 'ctn' => $form['ctn'], 'gross_kg' => $form['gross_kg'], 'goods' => $form['goods'], 'planned_carrier' => $form['planned_carrier'], 'instructions' => '', 'crn' => [1 => 'CRN-B-2'], 'po' => [1 => 'PO-B-2'], 'inbound_id' => $oB2, 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
check('R5 setup: B\'s second order is printed as a shipment', $shB !== '' && api_find($shB) !== null);
$missing = 999999;
$same = static function (array $got, array $want, string $ref, string $wantRef): bool {
    // the same answer as for a missing order, apart from the reference the caller typed
    return $got[0] === 404 && $want[0] === 404 && $got[1] == json_decode(str_replace($wantRef, $ref, (string)json_encode($want[1])), true) && $got[2] == $want[2];
};
check('R5 read: A gets B\'s order by id as 404, identical to a missing order', $same(api_call('GET', '/v1/shipments/' . $oB, '', $H($tokA)), api_call('GET', '/v1/shipments/' . $missing, '', $H($tokA)), (string)$oB, (string)$missing));
check('R5 read: A gets B\'s shipment by SH as 404, identical to a missing SH', $same(api_call('GET', '/v1/shipments/' . $shB, '', $H($tokA)), api_call('GET', '/v1/shipments/NL9999999999', '', $H($tokA)), $shB, 'NL9999999999'));
check('R5 read: A gets B\'s CMR PDF as 404, identical to a missing one', $same(api_call('GET', '/v1/shipments/' . $shB . '/cmr.pdf', '', $H($tokA)), api_call('GET', '/v1/shipments/NL9999999999/cmr.pdf', '', $H($tokA)), $shB, 'NL9999999999'));
[$st, $b] = api_call('GET', '/v1/shipments/' . $oA, '', $H($tokA));
check('R5 read: A still reads its own order', $st === 200 && (int)$b['id'] === $oA);
[$st, $b] = api_call('GET', '/v1/shipments/' . $shB, '', $H($tokB));
check('R5 read: B reads its own shipment', $st === 200 && $b['sh'] === $shB);
$listIds = static function (string $tok) use ($H): array {
    [$st, $b] = api_call('GET', '/v1/shipments', '', $H($tok));
    $ids = $st === 200 ? array_map(static fn (array $o): int => (int)$o['id'], (array)$b['data']) : [-1];
    sort($ids);
    return $ids;
};
check('R5 list: A lists only its own order', $listIds($tokA) === [$oA], json_encode($listIds($tokA)));
check('R5 list: B lists only its own orders', $listIds($tokB) === [$oB, $oB2], json_encode($listIds($tokB)));
check('R5 list: a read-all token lists every order', $listIds($tokAll) === [$oA, $oB, $oB2, $oL]);
check('R5 list: a legacy token lists every order (unchanged)', $listIds($tokLegacy) === [$oA, $oB, $oB2, $oL]);
$cancel = static fn (string $tok, string $ref): array => api_call('POST', '/v1/shipments/' . $ref . '/cancel', '{"reason":"Order withdrawn"}', $H($tok));
check('R5 cancel: A cannot cancel B\'s order (404 like a missing one)', $same($cancel($tokA, (string)$oB), $cancel($tokA, (string)$missing), (string)$oB, (string)$missing));
check('R5 cancel: A cannot cancel B\'s shipment (404 like a missing one)', $same($cancel($tokA, $shB), $cancel($tokA, 'NL9999999999'), $shB, 'NL9999999999'));
check('R5 cancel: B\'s order and shipment are unchanged', (string)$pdo->query("SELECT status FROM api_inbound WHERE id={$oB}")->fetchColumn() === 'awaiting_print'
    && (string)$pdo->query('SELECT cmr_status FROM shipments WHERE sh=' . $pdo->quote($shB))->fetchColumn() !== 'Cancelled');
[$st, $b] = api_call('GET', '/v1/shipments/' . $oB, '', $H($tokAll));
check('R5 read-all: reads another token\'s order', $st === 200 && (int)$b['id'] === $oB);
[$st] = $cancel($tokAll, (string)$oB);
check('R5 read-all: still cannot cancel another token\'s order', $st === 404 && (string)$pdo->query("SELECT status FROM api_inbound WHERE id={$oB}")->fetchColumn() === 'awaiting_print');
[$st, $b] = api_call('GET', '/v1/shipments/' . $oB, '', $H($tokLegacy));
check('R5 legacy: reads another token\'s order (unchanged)', $st === 200 && (int)$b['id'] === $oB);
[$st, $b] = $cancel($tokB, $shB);
check('R5 cancel: B cancels its own shipment', $st === 200 && $b['status'] === 'cancelled', json_encode($b));
[$st, $b] = $cancel($tokLegacy, (string)$oB);
check('R5 legacy: cancels another token\'s order (unchanged)', $st === 200 && $b['status'] === 'cancelled', json_encode($b));

// ------------------------------------------------------------------ R16 list without one query per order
for ($i = 0; $i < 30; $i++) {
    $newOrder($tokLegacy, 'M-' . $i, 'm-' . $i);
}
$oP = $newOrder($tokLegacy, 'P-1', 'p-1');
$form = api_inbound_form_values((array)api_inbound_open($oP));
$shP = save_shipment(['company' => $form['company'], 'street' => $form['street'], 'postcode_city' => $form['postcode_city'], 'country' => $form['country'], 'pallets' => $form['pallets'], 'ctn' => $form['ctn'], 'gross_kg' => $form['gross_kg'], 'goods' => $form['goods'], 'planned_carrier' => $form['planned_carrier'], 'instructions' => '', 'crn' => [1 => 'CRN-P-1', 2 => 'CRN-P-2'], 'po' => [1 => 'PO-P-1', 2 => 'PO-P-2'], 'inbound_id' => $oP, 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
// statements this connection sent (MariaDB "Questions": plain queries and prepared executions, not prepare/close)
$statements = static fn (): int => (int)$pdo->query("SELECT VARIABLE_VALUE FROM information_schema.SESSION_STATUS WHERE VARIABLE_NAME='QUESTIONS'")->fetchColumn();
$listed = [];
$queries = [];
$after = 0;
do {
    $_GET = ['limit' => '20', 'after_id' => (string)$after];
    $before = $statements();
    [$st, $b] = api_call('GET', '/v1/shipments', '', $H($tokLegacy));
    $queries[] = $statements() - $before - 1; // the counting query itself is counted once
    $listed = array_merge($listed, (array)$b['data']);
    $after = (int)($b['next_after_id'] ?? 0);
} while ($st === 200 && $b['has_more'] === true && count($queries) < 10);
$_GET = [];
$all = (int)$pdo->query('SELECT COUNT(*) FROM api_inbound')->fetchColumn();
$golden = array_map(static fn (array $o): array => api_find((string)$o['id']) ?? [], $listed);
check('R16 list: every order is listed once over the pages', count($listed) === $all && count(array_unique(array_column($listed, 'id'))) === $all, count($listed) . " of {$all}");
check('R16 list: the JSON of every order equals the single-order view (api_find)', $listed === $golden);
check('R16 list: printed shipments carry their references in order', (static function () use ($listed, $shP): bool {
    foreach ($listed as $o) {
        if ($o['sh'] === $shP) {
            return array_column($o['references'], 'crn') === ['CRN-P-1', 'CRN-P-2'];
        }
    }
    return false;
})());
// token lookup + rate limit + last_used are part of every request; the listing itself adds 3 (orders, shipments, references)
$_GET = ['limit' => '100'];
$before = $statements();
api_call('GET', '/v1/ping', '', $H($tokLegacy));
$base = $statements() - $before - 1;
$_GET = [];
check('R16 list: a page of 20 needs at most 4 queries beyond the request checks of every call (was 2 per order)', max($queries) - $base <= 4, 'per page ' . implode(',', $queries) . ', ping ' . $base);
echo 'INFO R16 statements per list page: ' . implode(',', $queries) . '; per ping: ' . $base . "\n";


// ------------------------------------------------------------------ R7 settings refuse a typed private address
foreach (['https://127.0.0.1/hook', 'https://[::ffff:10.0.0.1]/hook', 'https://100.64.0.9/hook', 'https://169.254.169.254/x'] as $u) {
    $msg = '';
    try {
        api_settings_save(['api_enabled' => '1', 'webhook_url' => $u, 'webhook_events' => FN_WEBHOOK_EVENTS]);
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
    }
    check('R7 settings: ' . $u . ' is refused when saved', $msg === t('api_err_webhook_private') && setting('webhook_url', '') === 'https://hooks.example.test/fnctrl');
}
// a delivery to a name that resolves inside is refused and retried, never sent
$pdo->exec('DELETE FROM webhook_deliveries');
$enqueue(1);
$GLOBALS['FN_TEST_WEBHOOK_RESOLVE'] = static fn (string $h): array => ['10.1.2.3'];
webhook_deliver_due(10);
unset($GLOBALS['FN_TEST_WEBHOOK_RESOLVE']);
check('R7 delivery: a host name resolving to a private address is refused and kept for retry', $rows("SELECT COUNT(*) FROM webhook_deliveries WHERE status='pending' AND attempts=1 AND last_error LIKE '%private or reserved%'") === 1);

// ------------------------------------------------------------------ R8 X-Forwarded-Proto only from a trusted proxy
$plain = $H($tokLegacy) + ['HTTPS' => '', 'REQUEST_SCHEME' => 'http', 'HTTP_X_FORWARDED_PROTO' => 'https'];
[$st, $b] = api_call('GET', '/v1/ping', '', $plain + ['REMOTE_ADDR' => '203.0.113.50']);
check('R8 proto: X-Forwarded-Proto from an untrusted client is ignored (plain HTTP refused)', $st === 403 && $b['code'] === 'https_required', (string)json_encode($b));
[$st] = api_call('GET', '/v1/ping', '', $plain + ['REMOTE_ADDR' => '10.97.0.1']);
check('R8 proto: X-Forwarded-Proto from a listed proxy address is believed', $st === 200);
save_setting('trusted_proxies', '10.0.0.0/8, 2001:db8:77::/48');
[$st] = api_call('GET', '/v1/ping', '', $plain + ['REMOTE_ADDR' => '10.20.30.40']);
[$st6] = api_call('GET', '/v1/ping', '', $plain + ['REMOTE_ADDR' => '2001:db8:77:1::5']);
check('R8 proto: from a proxy inside a trusted IPv4 or IPv6 range it is believed', $st === 200 && $st6 === 200);
[$st] = api_call('GET', '/v1/ping', '', $plain + ['REMOTE_ADDR' => '11.20.30.40']);
[$st6] = api_call('GET', '/v1/ping', '', $plain + ['REMOTE_ADDR' => '2001:db8:78::5']);
check('R8 proto: from outside the ranges it is ignored', $st === 403 && $st6 === 403);
[$st] = api_call('GET', '/v1/ping', '', $H($tokLegacy) + ['HTTPS' => '', 'REQUEST_SCHEME' => 'https', 'REMOTE_ADDR' => '203.0.113.50']);
check('R8 proto: the web server\'s own HTTPS signal still counts', $st === 200);
save_setting('trusted_proxies', '127.0.0.1,::1,10.97.0.1');

fn_harness_finish('v2110_api_mariadb');
