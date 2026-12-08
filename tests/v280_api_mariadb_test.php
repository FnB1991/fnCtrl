<?php

declare(strict_types=1);
/*
 * 2.8.0: the integration API, incoming orders, webhooks, password links and CMR e-mail against a REAL MariaDB
 * (migration 030 included). Same switches as tests/mariadb_integration_test.php: runs when FN_TEST_MARIADB_HOST is set,
 * is skipped otherwise unless FN_REQUIRE_TOOLS contains "mariadb" (CI).
 * The API answers through FnApiTestResponse (FNCONTROL_API_TEST) instead of sending and exiting; e-mail and webhook
 * deliveries go to in-memory transports.
 */
require __DIR__ . '/_harness.php';

$host = (string)getenv('FN_TEST_MARIADB_HOST');
$required = in_array('mariadb', array_map('trim', explode(',', (string)getenv('FN_REQUIRE_TOOLS'))), true);
if ($host === '') {
    if ($required) {
        echo "FAIL FN_TEST_MARIADB_HOST is not set but FN_REQUIRE_TOOLS requires mariadb\n";
        exit(1);
    }
    echo "SKIP v280 API on MariaDB (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
const FNCONTROL_API_TEST = true;
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
$dbName = 'fnit_api' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

// a private copy of the application, so the installation writes its storage/ there
$repo = dirname(__DIR__);
$root = sys_get_temp_dir() . '/fnapi-' . bin2hex(random_bytes(5));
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
// the 2FA/encryption key of this test lives in the temporary copy, never in the real storage/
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
$uid = (int)$install['admin_id'];
check('install: migration 030 is applied with the others', (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version LIKE '030_%'")->fetchColumn() === 1);
foreach (['password_links', 'api_tokens', 'api_requests', 'api_inbound', 'webhook_deliveries'] as $table) {
    check("030: table $table exists", (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->fetchColumn() === 1);
}
check('030: users.email and customers.email exist', db_column_exists('users', 'email') && db_column_exists('customers', 'email'));
check('030: shipments.email is denied for every non-admin role', (int)$pdo->query("SELECT COUNT(*) FROM role_permissions WHERE perm='shipments.email' AND allowed=1")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM role_permissions WHERE perm='shipments.email'")->fetchColumn() === (int)$pdo->query("SELECT COUNT(*) FROM roles WHERE `key`<>'admin'")->fetchColumn());
check('030: running the migrations again applies nothing', run_pending_migrations() === []);

$_SESSION['uid'] = $uid;
$pdo->prepare("INSERT INTO carriers(name,active) VALUES('DSV',1)")->execute();

/** one API call; returns [status, body] */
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

// ------------------------------------------------------------------ switch, tokens, scopes
[$st] = api_call('GET', '/v1/ping');
check('API: switched off by default (403 api_disabled)', $st === 403);
save_setting('api_enabled', '1');
[$st, $b] = api_call('GET', '/v1/ping');
check('API: no token -> 401', $st === 401 && $b['code'] === 'invalid_token');
$token = api_token_create('WMS test', ['shipments:write', 'shipments:read'], 365, 'owner');
$readOnly = api_token_create('Reader', ['shipments:read'], 0, 'owner');
check('token: format fnc_live_ + 32 characters', (bool)preg_match('/^fnc_live_[A-Za-z0-9]{32}$/', $token));
check('token: only the SHA-256 is stored', (int)$pdo->query("SELECT COUNT(*) FROM api_tokens WHERE token_hash='" . hash('sha256', $token) . "'")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM api_tokens WHERE token_hash LIKE '%" . substr($token, 9, 20) . "%'")->fetchColumn() === 0);
$auth = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
[$st, $b] = api_call('GET', '/v1/ping', '', $auth);
check('API: ping with the token', $st === 200 && $b['token'] === 'WMS test');
[$st] = api_call('GET', '/v1/ping', '', $auth + ['HTTPS' => '', 'HTTP_X_FORWARDED_PROTO' => 'http']);
check('API: plain HTTP is refused', $st === 403);

// ------------------------------------------------------------------ create an order
$order = ['external_ref' => 'SO-1001', 'consignee' => ['company' => 'Acme GmbH', 'street' => 'Hauptstrasse 1', 'postcode_city' => '10115 Berlin', 'country_iso' => 'DE', 'email' => 'orders@acme.example'],
    'pallets' => 2, 'cartons' => 10, 'gross_weight_kg' => 350.5, 'references' => [['crn' => 'CRN-1', 'po' => 'PO-1']], 'planned_carrier' => 'dsv'];
$json = (string)json_encode($order);
$post = $auth + ['CONTENT_TYPE' => 'application/json'];
[$st, $b] = api_call('POST', '/v1/shipments', $json, $post);
check('create: Idempotency-Key is required', $st === 400 && $b['code'] === 'idempotency_key_required');
[$st, $b] = api_call('POST', '/v1/shipments', $json, $post + ['HTTP_IDEMPOTENCY_KEY' => 'k-1']);
check('create: 201 awaiting_print', $st === 201 && $b['status'] === 'awaiting_print' && $b['sh'] === null, json_encode($b));
$orderId = (int)($b['id'] ?? 0);
check('create: country from ISO is saved in English', ($b['consignee']['country'] ?? '') === 'Germany' && ($b['consignee']['country_iso'] ?? '') === 'DE');
check('create: carrier name is matched case-insensitively', ($b['planned_carrier'] ?? '') === 'DSV');
[$st, $b2] = api_call('POST', '/v1/shipments', $json, $post + ['HTTP_IDEMPOTENCY_KEY' => 'k-1']);
check('create: the same key and body answer with the same order', $st === 200 && (int)$b2['id'] === $orderId);
[$st] = api_call('POST', '/v1/shipments', str_replace('Acme', 'Other', $json), $post + ['HTTP_IDEMPOTENCY_KEY' => 'k-1']);
check('create: the same key with another body is a conflict', $st === 409);
[$st, $b] = api_call('POST', '/v1/shipments', (string)json_encode(['consignee' => ['company' => ''], 'pallets' => 0]), $post + ['HTTP_IDEMPOTENCY_KEY' => 'k-2']);
check('create: invalid shipment -> 422 with errors', $st === 422 && !empty($b['errors']));
[$st] = api_call('POST', '/v1/shipments', $json, ['HTTP_AUTHORIZATION' => 'Bearer ' . $readOnly, 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => 'k-3']);
check('scope: a read-only token cannot create', $st === 403);
check('incoming orders: one waiting', api_inbound_count_open() === 1);

// ------------------------------------------------------------------ webhook queued and signed
save_setting('webhook_url', 'https://hooks.example.test/fnctrl');
save_setting('webhook_events', implode(' ', FN_WEBHOOK_EVENTS));
save_setting('webhook_secret_enc', totp_encrypt_secret('whsec_test'));
webhook_queue('shipment.received', null, ['id' => $orderId]);
$sent = [];
$n = webhook_deliver_due(10, static function (string $url, array $headers, string $body) use (&$sent): int {
    $sent[] = [$url, $headers, $body];
    return 204;
});
$sigOk = false;
if ($sent !== []) {
    foreach ($sent[0][1] as $h) {
        if (preg_match('/^X-fnCtrl-Signature: t=(\d+),v1=([0-9a-f]{64})$/', $h, $m)) {
            $sigOk = hash_equals(hash_hmac('sha256', $m[1] . '.' . $sent[0][2], 'whsec_test'), $m[2]);
        }
    }
}
check('webhook: delivered once with a valid HMAC-SHA256 signature', $n === 1 && $sigOk);
webhook_queue('shipment.received', null, ['id' => $orderId]);
webhook_deliver_due(10, static fn (): int => 500);
$row = $pdo->query('SELECT status,attempts,next_attempt_at>UTC_TIMESTAMP() later FROM webhook_deliveries ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
check('webhook: a failed delivery is retried later', $row['status'] === 'pending' && (int)$row['attempts'] === 1 && (int)$row['later'] === 1, json_encode($row));
$pdo->exec("UPDATE webhook_deliveries SET status='delivered'");

// ------------------------------------------------------------------ operator prints it
$inRow = api_inbound_open($orderId);
$form = api_inbound_form_values((array)$inRow);
check('incoming order: opens in New CMR with the reference', ($form['refs'][0]['crn_display'] ?? '') === 'CRN-1' && $form['company'] === 'Acme GmbH');
$post2 = ['company' => $form['company'], 'street' => $form['street'], 'postcode_city' => $form['postcode_city'], 'country' => $form['country'], 'pallets' => $form['pallets'], 'ctn' => $form['ctn'], 'gross_kg' => $form['gross_kg'], 'goods' => $form['goods'], 'planned_carrier' => $form['planned_carrier'], 'instructions' => '', 'crn' => [1 => 'CRN-1'], 'po' => [1 => 'PO-1'], 'inbound_id' => $orderId, 'sh_mode' => 'auto'];
$sh = '';
try {
    $sh = save_shipment($post2, null, bin2hex(random_bytes(16)));
} catch (Throwable $e) {
    echo 'save_shipment: ' . $e->getMessage() . "\n";
}
check('print: the shipment is created', $sh !== '');
[$st, $b] = api_call('GET', '/v1/shipments/' . $orderId, '', $auth);
check('print: the order shows the SH and status printed', $st === 200 && $b['sh'] === $sh && $b['status'] === 'printed', json_encode($b));
check('print: the customer keeps the e-mail from the order', (string)$pdo->query("SELECT c.email FROM customers c JOIN shipments s ON s.customer_id=c.id WHERE s.sh=" . $pdo->quote($sh))->fetchColumn() === 'orders@acme.example');
check('print: webhook shipment.printed queued', (int)$pdo->query("SELECT COUNT(*) FROM webhook_deliveries WHERE event='shipment.printed' AND sh=" . $pdo->quote($sh))->fetchColumn() === 1);
[$st, $b] = api_call('GET', '/v1/shipments/' . $sh, '', $auth);
check('read by SH', $st === 200 && (int)$b['id'] === $orderId);
[$st, $b] = api_call('GET', '/v1/shipments', '', $auth);
check('list: returns the order', $st === 200 && count($b['data']) === 1 && $b['has_more'] === false);
$pdfBytes = cmr_pdf_bytes($sh, true);
check('CMR PDF with the full form is produced', is_string($pdfBytes) && str_starts_with($pdfBytes, '%PDF-'));

// a shipment typed by an operator is not visible through the API and sends no webhook
$own = save_shipment(['company' => 'Local BV', 'street' => 'Kade 2', 'postcode_city' => '5911 AA Venlo', 'country' => 'NL', 'pallets' => 1, 'ctn' => 1, 'gross_kg' => 10, 'goods' => 'Parts', 'instructions' => '', 'crn' => [1 => 'LOCAL-1'], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
[$st] = api_call('GET', '/v1/shipments/' . $own, '', $auth);
check('privacy: a shipment not sent through the API is not found', $st === 404);
check('privacy: no webhook for it', (int)$pdo->query('SELECT COUNT(*) FROM webhook_deliveries WHERE sh=' . $pdo->quote($own))->fetchColumn() === 0);

// ------------------------------------------------------------------ cancel and reject
[$st, $b] = api_call('POST', '/v1/shipments/' . $sh . '/cancel', '{"reason":"Order withdrawn"}', $auth + ['CONTENT_TYPE' => 'application/json']);
check('cancel: a printed shipment that is not loaded can be cancelled', $st === 200 && $b['status'] === 'cancelled', json_encode($b));
[$st] = api_call('POST', '/v1/shipments/' . $sh . '/cancel', '{"reason":"again"}', $auth);
check('cancel: twice -> 409', $st === 409);
[, $b] = api_call('POST', '/v1/shipments', str_replace('SO-1001', 'SO-1002', $json), $post + ['HTTP_IDEMPOTENCY_KEY' => 'k-9']);
api_inbound_reject((int)$b['id'], 'Wrong address');
[$st, $b] = api_call('GET', '/v1/shipments/' . $b['id'], '', $auth);
check('reject: the order shows rejected with the reason', $b['status'] === 'rejected' && $b['status_reason'] === 'Wrong address');

// ------------------------------------------------------------------ revoke and rate limit
$tid = (int)$pdo->query("SELECT id FROM api_tokens WHERE name='Reader'")->fetchColumn();
api_token_revoke($tid, 'owner');
[$st] = api_call('GET', '/v1/ping', '', ['HTTP_AUTHORIZATION' => 'Bearer ' . $readOnly]);
check('revoke: a revoked token is refused at once', $st === 401);
$pdo->exec('INSERT INTO api_requests(token_id,requested_at) SELECT id, UTC_TIMESTAMP() FROM api_tokens, (SELECT 1 FROM information_schema.columns LIMIT 60) x WHERE name=' . $pdo->quote('WMS test'));
[$st] = api_call('GET', '/v1/ping', '', $auth);
check('rate limit: 60 requests per minute per token', $st === 429);

// ------------------------------------------------------------------ e-mail: password links and CMR
save_setting('smtp_host', 'smtp.example.test');
save_setting('mail_from', 'noreply@example.test');
save_setting('mail_feature_reset', '1');
save_setting('mail_feature_cmr', '1');
$pdo->prepare('UPDATE users SET email=? WHERE id=?')->execute(['owner@example.test', $uid]);
$tokenLink = password_link_create($uid, 'reset', '203.0.113.7');
$link = password_link_find($tokenLink);
check('password link: found by its token, hash only in the table', $link !== null && (int)$pdo->query("SELECT COUNT(*) FROM password_links WHERE token_hash='" . hash('sha256', $tokenLink) . "'")->fetchColumn() === 1);
password_link_use((array)$link, 'Brand-New-Pass-42', 'Brand-New-Pass-42');
check('password link: the new password works', password_verify('Brand-New-Pass-42', (string)$pdo->query('SELECT password_hash FROM users WHERE id=' . $uid)->fetchColumn()));
check('password link: used once only', password_link_find($tokenLink) === null);
$_SESSION['uid'] = $uid;
$mails = [];
$s2 = save_shipment(['company' => 'Mail Test BV', 'street' => 'Weg 1', 'postcode_city' => '5911 AA Venlo', 'country' => 'The Netherlands', 'pallets' => 1, 'ctn' => 1, 'gross_kg' => 10, 'goods' => 'Parts', 'instructions' => '', 'crn' => [1 => 'MAIL-1'], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
cmr_email_send($s2, 'receiver@example.test', 'Pickup at 10:00.', static function (string $from, array $rcpt, string $message) use (&$mails): void {
    $mails[] = [$from, $rcpt, $message];
});
check('CMR e-mail: sent to the given address with the PDF attached', count($mails) === 1 && $mails[0][1] === ['receiver@example.test'] && str_contains($mails[0][2], 'filename="CMR-' . $s2 . '.pdf"'));
check('CMR e-mail: written in History', (int)$pdo->query("SELECT COUNT(*) FROM history WHERE event_type='CMR e-mailed' AND sh=" . $pdo->quote($s2))->fetchColumn() === 1);
$thrown = false;
try {
    cmr_email_send($s2, "a@example.test\r\nBcc: x@evil.test", '', static function (): void {
    });
} catch (RuntimeException $e) {
    $thrown = true;
}
check('CMR e-mail: an address list with a header injection is refused', $thrown);

save_setting('webhook_url', ''); // nothing is sent to the test address after the test
fn_harness_finish('v280_api_mariadb');
