<?php

declare(strict_types=1);
/*
 * 2.11.0: security behaviour against a REAL MariaDB.
 * - R9 "Forgot password?": the answer takes the same time for a known and an unknown name (the e-mail is sent after
 *   the answer, here against a slow local SMTP server); every request counts towards the per-address limit, also for
 *   unknown names; another address is not affected; the per-account limit is unchanged; the sign-in throttle does not
 *   count reset requests;
 * - R10 proof of delivery stores a truncated IP, the public page is rate limited per address, and loading photos older
 *   than 365 days are removed (row before file, missing files and filesystem errors handled, nothing outside the
 *   folder deleted, nothing during maintenance);
 * - R14 a failed licence check e-mails the active administrators once on day 3 and once on day 6 without contact;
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
// phase 2 runs in a new process after the installation, so the signed-in user is read fresh (as in v290)
$phase2 = ($argv[1] ?? '') === 'phase2';
$dbName = $phase2 ? (string)$argv[2] : 'fnit_sec' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$phase2) {
    $server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}

// a private copy of the application, so the installation writes its storage/ there
$repo = dirname(__DIR__);
$root = $phase2 ? (string)$argv[3] : sys_get_temp_dir() . '/fnsec-' . bin2hex(random_bytes(5));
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
foreach ($phase2 ? [] : ['app', 'sql', 'lang', 'data', 'VERSION', 'public'] as $p) {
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

$GLOBALS['CONFIG'] = ['db' => $base + ['name' => $dbName], 'app' => ['timezone' => 'Europe/Amsterdam', 'base_url' => 'https://fnctrl.example.test', 'installed' => true, 'app_secret' => str_repeat('a', 64)]];
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$T = require $root . '/lang/en.php';
$GLOBALS['T'] = $T;
foreach (['db', 'helpers', 'history_text', 'references', 'customer_verification', 'customer_quality', 'license', 'auth', 'totp', 'pdf', 'shipments', 'shipment_files', 'pod', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install', 'mailer', 'password_links', 'api'] as $f) {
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
$rows = static fn (string $sql): int => (int)$pdo->query($sql)->fetchColumn();

// ------------------------------------------------------------------ R9 password reset timing and limits
$pdo->prepare("INSERT INTO users(login,display_name,password_hash,role,active,email,created_at) VALUES('anna','Anna Test',?,'operator',1,'anna@example.test',UTC_TIMESTAMP())")->execute([password_hash('x-Unused-Pass-1', PASSWORD_DEFAULT)]);
foreach (['mail_from' => 'noreply@example.test', 'smtp_host' => '127.0.0.1', 'smtp_encryption' => 'none', 'smtp_username' => '', 'mail_feature_reset' => '1'] as $k => $v) {
    save_setting($k, $v);
}
/** a slow local SMTP server for one session; returns [port, a function that waits for it and returns what it saw] */
function slow_smtp(string $mode = 'slow'): array
{
    $log = sys_get_temp_dir() . '/fn-fake-smtp-' . bin2hex(random_bytes(4)) . '.log';
    $proc = proc_open([PHP_BINARY, __DIR__ . '/support/fake_smtp.php', $log, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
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

// ------------------------------------------------------------------ R10 proof of delivery: IP, rate limit
$pdo->prepare("INSERT INTO carriers(name,active) VALUES('DSV',1)")->execute();
save_setting('pod_enabled', '1');
$newShipment = static function (string $crn): string {
    $sh = save_shipment(['company' => 'Acme GmbH', 'street' => 'Hauptstrasse 1', 'postcode_city' => '10115 Berlin', 'country' => 'DE', 'pallets' => 1, 'ctn' => 2, 'gross_kg' => 20, 'goods' => 'Parts', 'instructions' => '', 'planned_carrier' => 'DSV', 'crn' => [1 => $crn], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
    mark_loaded($sh, ['loaded_carrier' => 'DSV', 'truck_plate' => '', 'seal_number' => '', 'load_notes' => '', 'loaded_at_local' => (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d\TH:i'), 'confirm_incomplete' => '1']);
    return $sh;
};
$sh = $newShipment('POD-IP-1');
pod_record($sh, ['outcome' => 'delivered', 'receiver_name' => 'Hans Muller'], 'receiver', '', [], '198.51.100.77');
pod_record($sh, ['outcome' => 'delivered', 'receiver_name' => 'Office'], 'office', 'owner', [], '2001:db8:1:2:3:4:5:6');
$ips = $pdo->query('SELECT ip FROM shipment_pod WHERE sh=' . $pdo->quote($sh) . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
check('R10 POD IP: IPv4 stored truncated to /24, like History', ($ips[0] ?? '') === '198.51.100.0', (string)json_encode($ips));
check('R10 POD IP: IPv6 stored truncated to /64, like History', ($ips[1] ?? '') === '2001:db8:1:2::', (string)json_encode($ips));
for ($i = 1, $limited = false; $i <= POD_POST_PER_IP_HOUR; $i++) {
    $limited = $limited || pod_rate_limited('192.0.2.50');
}
check('R10 POD rate: 20 posts from one address in an hour are allowed', !$limited);
check('R10 POD rate: the 21st post is limited', pod_rate_limited('192.0.2.50'));
check('R10 POD rate: another address is not affected', !pod_rate_limited('192.0.2.51'));
check('R10 POD rate: not counted as failed sign-ins', login_attempt_count('ip=?', ['192.0.2.50']) === 0);
// the public page itself: over the limit it answers 429 and processes nothing, also for a valid link
$sh2 = $newShipment('POD-RATE-1');
$_GET = ['sh' => $sh2, 't' => pod_token($sh2)];
$_POST = ['sh' => $sh2, 't' => pod_token($sh2), 'outcome' => 'delivered', 'receiver_name' => 'Rate Test'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '192.0.2.50';
ob_start();
@include $root . '/public/pod.php'; // header() warnings: the harness already wrote output
$page = (string)ob_get_clean();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = $_POST = [];
check('R10 POD page: over the limit the page says so and records nothing', str_contains($page, h(t('pod_err_rate_limited'))) && $rows('SELECT COUNT(*) FROM shipment_pod WHERE sh=' . $pdo->quote($sh2)) === 0);
check('R10 POD page: the status is 429 (outside the CLI the header is sent)', str_contains((string)file_get_contents($root . '/public/pod.php'), "http_response_code(429);\n    header('Retry-After: 3600');"));

// ------------------------------------------------------------------ R10 loading photo retention (O3: 365 days)
$dir = shipment_files_dir();
$jpeg = (string)base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true);
$photo = static function (string $sh, string $kind = 'loading') use ($jpeg): int {
    $tmp = (string)tempnam(sys_get_temp_dir(), 'fnph');
    file_put_contents($tmp, $jpeg);
    $ids = shipment_file_store($sh, $kind, shipment_file_uploads(['p' => ['tmp_name' => [$tmp], 'error' => [UPLOAD_ERR_OK], 'size' => [strlen($jpeg)], 'name' => ['a.jpg'], 'type' => ['image/jpeg']]], 'p', $kind, 5), 'owner');
    return $ids[0];
};
$pathOf = static fn (int $id): string => $dir . '/' . (string)$pdo->query('SELECT file_path FROM shipment_files WHERE id=' . $id)->fetchColumn();
$shP = $newShipment('PHOTO-1');
$expired = $photo($shP);
$missing = $photo($shP);
$failing = $photo($shP);
$recent = $photo($shP);
$delivery = $photo($shP, 'delivery');
$fExpired = $pathOf($expired);
$fFailing = $pathOf($failing);
$fRecent = $pathOf($recent);
$fDelivery = $pathOf($delivery);
@unlink($pathOf($missing));
$pdo->exec("UPDATE shipment_files SET created_at=UTC_TIMESTAMP() - INTERVAL 366 DAY WHERE id IN ({$expired},{$missing},{$failing},{$delivery})");
$pdo->exec("UPDATE shipment_files SET created_at=UTC_TIMESTAMP() - INTERVAL 364 DAY WHERE id={$recent}");
// rows that do not point to a file of this application: a path outside the folder and a link to a file outside
$victim = $root . '/storage/victim.txt';
file_put_contents($victim, 'keep me');
@mkdir($dir . '/links', 0755, true);
symlink($victim, $dir . '/links/photo.jpg');
$ins = $pdo->prepare("INSERT INTO shipment_files(sh,kind,file_path,mime,bytes,sha256,uploaded_by,created_at) VALUES(?,'loading',?,'image/jpeg',1,?,'owner',UTC_TIMESTAMP() - INTERVAL 400 DAY)");
foreach (['../victim.txt', 'links/photo.jpg', '/etc/hostname'] as $p) {
    $ins->execute([$shP . '-X', $p, str_repeat('0', 64)]);
}
$unrelated = $dir . '/unrelated-file.jpg';
file_put_contents($unrelated, 'not in the database');
// maintenance: nothing happens
save_setting('maintenance_mode', '1');
$res = loading_photos_purge_old();
save_setting('maintenance_mode', '0');
check('R10 retention: during maintenance nothing is removed', $res === ['removed' => 0, 'file_errors' => 0] && $rows("SELECT COUNT(*) FROM shipment_files WHERE kind='loading'") === 7 && is_file($fExpired));
// the file of $failing cannot be deleted (simulated error); at that moment its row must already be gone
$rowGoneFirst = null;
$calls = 0;
$hook = static function () use (&$hook, &$calls, &$rowGoneFirst, $rows, $failing): void {
    $calls++;
    $GLOBALS['FN_TEST_FAULTS']['shipment_file_unlink'] = $hook; // a hook runs once: arm it again for the next file
    if ($calls === 2) {
        // the first real file is $expired, the second $failing (the missing file never reaches the unlink)
        $rowGoneFirst = $rows("SELECT COUNT(*) FROM shipment_files WHERE id={$failing}") === 0;
        throw new RuntimeException('simulated filesystem error');
    }
};
$GLOBALS['FN_TEST_FAULTS'] = ['shipment_file_unlink' => $hook];
$res = loading_photos_purge_old();
$GLOBALS['FN_TEST_FAULTS'] = [];
check('R10 retention: the 3 expired photos and the 3 crafted rows are removed (6 rows)', $res['removed'] === 6, (string)json_encode($res));
check('R10 retention: the row is deleted before its file', $rowGoneFirst === true);
check('R10 retention: a filesystem error is counted, not fatal, and the next photos still run', $res['file_errors'] === 1 && is_file($fFailing));
check('R10 retention: the expired photo file is deleted', !is_file($fExpired));
check('R10 retention: a missing file is not an error', $rows("SELECT COUNT(*) FROM shipment_files WHERE id={$missing}") === 0);
check('R10 retention: a photo of 364 days is kept', $rows("SELECT COUNT(*) FROM shipment_files WHERE id={$recent}") === 1 && is_file($fRecent));
check('R10 retention: delivery photos are not touched (they follow the 2-year POD rule)', $rows("SELECT COUNT(*) FROM shipment_files WHERE id={$delivery}") === 1 && is_file($fDelivery));
check('R10 retention: a path outside the folder, a link and an absolute path never delete anything', is_file($victim) && (string)file_get_contents($victim) === 'keep me' && is_link($dir . '/links/photo.jpg') && is_file('/etc/hostname'));
check('R10 retention: files without a row are left for the orphan sweep', is_file($unrelated));
check('R10 retention: a second run finds nothing', loading_photos_purge_old() === ['removed' => 0, 'file_errors' => 0]);

// the 2-year proof-of-delivery purge uses the same safe delete and still removes its files
$shQ = $newShipment('POD-PURGE-1');
pod_record($shQ, ['outcome' => 'delivered', 'receiver_name' => 'Hans Muller', 'signature' => 'data:image/jpeg;base64,' . base64_encode($jpeg)], 'receiver', '', [], '198.51.100.9');
$sigFile = $dir . '/' . (string)$pdo->query('SELECT signature_path FROM shipment_pod WHERE sh=' . $pdo->quote($shQ))->fetchColumn();
$pdo->exec("UPDATE shipment_files SET created_at=UTC_TIMESTAMP() - INTERVAL 800 DAY WHERE id={$delivery}");
$pdo->exec('UPDATE shipment_pod SET created_at=UTC_TIMESTAMP() - INTERVAL 800 DAY WHERE sh=' . $pdo->quote($shQ));
check('R10 POD purge: the signature and delivery files exist before', is_file($sigFile) && is_file($fDelivery));
$n = pod_purge_old();
check('R10 POD purge: rows and files of records older than 2 years are removed', $n >= 2 && !is_file($sigFile) && !is_file($fDelivery) && is_file($fRecent), (string)$n);

// ------------------------------------------------------------------ R14 licence offline e-mails on day 3 and day 6
require_once $root . '/app/core/license_online.php';
$pdo->exec("UPDATE users SET email='owner@example.test' WHERE login='owner'");
$ins = $pdo->prepare('INSERT INTO users(login,display_name,password_hash,role,active,email,created_at,deleted_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(),?)');
$hash = password_hash('x-Unused-Pass-1', PASSWORD_DEFAULT);
$ins->execute(['admin2', 'Second Admin', $hash, 'admin', 1, 'admin2@example.test', null]);
$ins->execute(['oldadmin', 'Inactive Admin', $hash, 'admin', 0, 'inactive@example.test', null]);
$ins->execute(['goneadmin', 'Deleted Admin', $hash, 'admin', 1, 'deleted@example.test', gmdate('Y-m-d H:i:s')]);
$ins->execute(['op2', 'Operator', $hash, 'operator', 1, 'operator@example.test', null]);
save_setting('license_text', 'test licence text (not verified by the notifier)');
// the last valid answer stays where it is while time passes; each check runs "$days" after it
$okAt = time() - 30 * 86400;
save_setting('license_online_ok_at', (string)$okAt);
$notify = static function (float $days) use (&$okAt): array {
    [$port, $done] = slow_smtp('');
    save_setting('smtp_port', (string)$port);
    $r = license_offline_notify((int)($okAt + $days * 86400));
    // the fake server waits for one session; give it one when nothing was sent, so it ends
    if (!str_starts_with($r, 'sent:')) {
        $fp = @fsockopen('127.0.0.1', $port);
        if ($fp) {
            fwrite($fp, "QUIT\r\n");
            fclose($fp);
        }
    }
    $seen = $done();
    // the text part is base64 (mailer.php): decode it for the content checks
    $text = '';
    if (preg_match('/Content-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $seen, $m)) {
        $text = (string)base64_decode(str_replace(["\r", "\n"], '', $m[1]), true);
    }
    return [$r, $seen, $text];
};
$mails = static fn (): int => $rows("SELECT COUNT(*) FROM history WHERE event_type='Licence offline warning sent'");
[$r] = $notify(2.5);
check('R14: 2.5 days without contact: no e-mail yet', $r === 'none' && $mails() === 0, $r);
[$r, $seen, $text] = $notify(3.1);
check('R14: day 3: one e-mail', $r === 'sent:3' && $mails() === 1, $r);
check('R14: it goes to every active administrator with an address, nobody else', str_contains($seen, 'RCPT TO:<owner@example.test>') && str_contains($seen, 'RCPT TO:<admin2@example.test>')
    && !str_contains($seen, 'inactive@') && !str_contains($seen, 'deleted@') && !str_contains($seen, 'operator@'));
check('R14: the e-mail says how long, until when, and what to do', str_contains($seen, 'licence server not reached for 3 days') && str_contains($text, 'becomes read-only on ' . gmdate('Y-m-d H:i', $okAt + 7 * 86400) . ' UTC') && str_contains($text, 'HTTPS connections to the licence server'), $text);
[$r] = $notify(3.2);
check('R14: day 3 again (next failed check): no second e-mail', $r === 'none' && $mails() === 1, $r);
[$r] = $notify(5.5);
check('R14: day 5: still no new e-mail', $r === 'none' && $mails() === 1, $r);
[$r, $seen] = $notify(6.2);
check('R14: day 6: the second and last e-mail', $r === 'sent:6' && $mails() === 2 && str_contains($seen, 'for 6 days'), $r);
[$r] = $notify(6.5);
check('R14: day 6 again: nothing', $r === 'none' && $mails() === 2);
[$r] = $notify(7.5);
check('R14: day 7 (blocked): no more e-mails, the block page speaks', $r === 'none' && $mails() === 2);
// contact came back and was lost again: a new offline period
$okAt = time() - 20 * 86400;
save_setting('license_online_ok_at', (string)$okAt);
[$r] = $notify(3.3);
check('R14: a new offline period sends its own day-3 e-mail', $r === 'sent:3' && $mails() === 3, $r);
// a failed send releases the claim; the next check sends it
save_setting('smtp_port', '1');
$r = license_offline_notify((int)($okAt + 6.1 * 86400));
check('R14: a failed send is reported and not marked as sent', $r === 'failed' && $mails() === 3 && setting('license_offline_mail', '') === $okAt . ':3', $r . ' ' . setting('license_offline_mail', ''));
[$r] = $notify(6.2);
check('R14: the next check sends it', $r === 'sent:6' && $mails() === 4, $r);
// without e-mail set up nothing is claimed, so it is sent once e-mail works
$okAt = time() - 10 * 86400;
save_setting('license_online_ok_at', (string)$okAt);
save_setting('smtp_host', '');
$r = license_offline_notify((int)($okAt + 3.4 * 86400));
save_setting('smtp_host', '127.0.0.1');
check('R14: without e-mail set up nothing is sent or claimed', $r === 'no-mail' && $mails() === 4 && !str_starts_with(setting('license_offline_mail', ''), $okAt . ':'), $r);
[$r] = $notify(3.5);
check('R14: once e-mail is set up the warning goes out', $r === 'sent:3' && $mails() === 5, $r);
$src = (string)file_get_contents($root . '/app/core/license_online.php');
check('R14: both failure paths of the licence check call the notifier', substr_count($src, "license_offline_notify(time());\n            return 'error:") === 2);

fn_harness_finish('v2110_security_mariadb');
