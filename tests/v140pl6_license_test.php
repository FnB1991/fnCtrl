<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.0-pl6: signed licence (plans, modules, users, validity, installation + domain binding).
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
if (!function_exists('sodium_crypto_sign_keypair')) {
    echo "SKIP licence test (sodium not available)\n";
    exit(0);
}
$T = require $root . '/lang/en.php';
function t(string $k, array $v = []): string
{
    $s = $GLOBALS['T'][$k] ?? $k;
    foreach ($v as $a => $b) {
        $s = str_replace('{' . $a . '}', (string)$b, $s);
    } return $s;
}
require $root . '/app/core/license.php';

// what fnAdmin does: sign "fncontrol-license-v1\n" + payload with the private key
$pair = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey($pair);
$pk = base64_encode(sodium_crypto_sign_publickey($pair));
$other = sodium_crypto_sign_keypair();
$code = 'FNC-7K2P-9XQM-4TDA-H3WN';
$base = ['lic' => 'LIC-0001', 'customer' => 'Example BV', 'install' => license_install_hash($code), 'domains' => ['cmr.example.test'], 'plan' => 'cmr_labels', 'modules' => ['dock'], 'users' => 3, 'issued' => '2026-11-20', 'until' => '2027-11-20'];
$make = static function (array $p, string $kid = 'L1', ?string $key = null, bool $prefix = true) use ($sk): string {
    $raw = (string)json_encode($p);
    $sig = sodium_crypto_sign_detached($prefix ? license_signed_message($raw) : $raw, $key ?? $sk);
    return (string)json_encode(['format' => 'fncontrol-license', 'v' => 1, 'kid' => $kid, 'payload' => base64_encode($raw), 'sig' => base64_encode($sig)]);
};
$keys = ['L1' => $pk];
$ok = license_verify_text($make($base), $keys, $code, 'cmr.example.test');
check('a licence signed with the author key is accepted', $ok['ok'] && $ok['data']['users'] === 3 && $ok['data']['plan'] === 'cmr_labels');
check('installation code is compared case-insensitively, host in the list', license_verify_text($make($base), $keys, strtolower($code), 'cmr.example.test')['ok']);
$text = $make($base);
$env = json_decode($text, true);
$p = json_decode(base64_decode($env['payload']), true);
$p['users'] = 50;
$env['payload'] = base64_encode((string)json_encode($p));
check('changing one value (3 -> 50 users) breaks the signature', license_verify_text((string)json_encode($env), $keys, $code, 'cmr.example.test')['error'] === 'license_err_signature');
check('a licence signed with another key is refused', license_verify_text($make($base, 'L1', sodium_crypto_sign_secretkey($other)), $keys, $code, 'cmr.example.test')['error'] === 'license_err_signature');
check('an unknown key id is refused', license_verify_text($make($base, 'X9'), $keys, $code, 'cmr.example.test')['error'] === 'license_err_key');
check('a bare signature without the licence prefix is refused', license_verify_text($make($base, 'L1', null, false), $keys, $code, 'cmr.example.test')['error'] === 'license_err_signature');
check('copied to another installation: refused', license_verify_text($make($base), $keys, 'FNC-0000-0000-0000-0000', 'cmr.example.test')['error'] === 'license_err_install');
check('copied to another domain: refused', license_verify_text($make($base), $keys, $code, 'other.example.test')['error'] === 'license_err_domain');
check('CLI without a base URL: domain cannot be checked, installation still is', license_verify_text($make($base), $keys, $code, null)['ok']);
check('dock without the labels plan is not a valid licence', license_verify_text($make(['plan' => 'cmr'] + $base), $keys, $code, 'cmr.example.test')['error'] === 'license_err_format');
check('unknown module / bad date / zero users are refused', license_verify_text($make(['modules' => ['ai']] + $base), $keys, $code, null)['error'] === 'license_err_format' && license_verify_text($make(['until' => '2027-02-30'] + $base), $keys, $code, null)['error'] === 'license_err_format' && license_verify_text($make(['users' => 0] + $base), $keys, $code, null)['error'] === 'license_err_format');
check('garbage is refused without errors', license_verify_text('hello', $keys, $code, null)['error'] === 'license_err_format' && license_verify_text('', [], $code, null)['ok'] === false);

// states
$now = 1_800_000_000;
$s = license_compute_state(null, $now - 2 * 86400, $now, '2027-01-15');
check('no licence: 3-day trial with everything and 3 users', $s['status'] === 'trial' && $s['writable'] && $s['features']['labels'] && $s['features']['dock'] && $s['features']['verification'] && $s['max_users'] === 3 && $s['days_left'] === 1);
$s = license_compute_state(null, $now - 3 * 86400, $now, '2027-01-15');
check('trial over: read-only', $s['status'] === 'readonly' && !$s['writable']);
$lic = $ok['data'];
check('valid licence far from the end: active', license_compute_state($lic, $now, $now, '2027-01-15')['status'] === 'licensed');
check('30 days before the end: warning (still writable)', ($x = license_compute_state($lic, $now, $now, '2027-10-21'))['status'] === 'expiring' && $x['writable'] && $x['days_left'] === 30);
check('last day still active', license_compute_state($lic, $now, $now, '2027-11-20')['status'] === 'expiring');
check('expired: 14 days of grace, still writable', ($x = license_compute_state($lic, $now, $now, '2027-12-04'))['status'] === 'grace' && $x['writable']);
check('after the grace period: read-only, modules still known (reprint)', ($x = license_compute_state($lic, $now, $now, '2027-12-05'))['status'] === 'readonly' && !$x['writable'] && $x['features']['labels']);
$cmrOnly = license_compute_state(['plan' => 'cmr', 'modules' => ['verification']] + $lic, $now, $now, '2027-01-15');
check('plan CMR: no labels, no dock; module verification on', !$cmrOnly['features']['labels'] && !$cmrOnly['features']['dock'] && $cmrOnly['features']['verification']);

// permissions
$GLOBALS['_license_state'] = license_compute_state($lic, $now, $now, '2027-12-05');
check('read-only blocks creating, correcting, cancelling, scanning, editing customers/carriers', !license_perm_allowed('shipments.create') && !license_perm_allowed('shipments.correct') && !license_perm_allowed('loading.confirm') && !license_perm_allowed('customers.edit') && !license_perm_allowed('carriers.edit'));
check('read-only blocks the customer review queue and merging too (admins included)', !license_perm_allowed('customers.review') && !license_perm_allowed('customers.merge'));
check('read-only keeps viewing, reprinting, exporting and admin pages', license_perm_allowed('shipments.view') && license_perm_allowed('shipments.print') && license_perm_allowed('shipments.export') && license_perm_allowed('admin.settings') && license_perm_allowed('admin.updates'));
$GLOBALS['_license_state'] = $cmrOnly;
check('without the dock module: loading pages are blocked', !license_perm_allowed('loading.view') && !license_perm_allowed('loading.confirm') && license_perm_allowed('shipments.create'));

// users
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, active INT, deleted_at TEXT)');
$pdo->exec("INSERT INTO users(active,deleted_at) VALUES(1,NULL),(1,NULL),(0,NULL),(1,'2026-01-01')");
$GLOBALS['_license_state'] = license_compute_state($lic, $now, $now, '2027-01-15');
$err = '';
try {
    license_assert_user_slot($pdo);
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('2 active of 3 (inactive and deleted users do not count): a new user fits', $err === '' && license_active_users($pdo) === 2);
$pdo->exec('INSERT INTO users(active,deleted_at) VALUES(1,NULL)');
$err = '';
try {
    license_assert_user_slot($pdo);
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('3 active of 3 (admins included): the 4th is refused with a clear message', src_has($err, '3 active users'));
$created = false;
$err = '';
try {
    license_with_user_slot($pdo, function () use (&$created): void {
        $created = true;
    });
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('without the seat lock (here: no GET_LOCK) the creation is refused, never done unprotected', $created === false && $err === t('license_busy'));
final class LockPdo extends PDO
{
    public array $log = [];
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false
    {
        $this->log[] = $q;
        if (src_has($q, 'GET_LOCK') || src_has($q, 'RELEASE_LOCK')) {
            return parent::query('SELECT 1');
        } return parent::query($q);
    }
}
$lp = new LockPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lp->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, active INT, deleted_at TEXT)');
$lp->exec('INSERT INTO users(active,deleted_at) VALUES(1,NULL),(1,NULL),(1,NULL)');
$created = false;
$err = '';
try {
    license_with_user_slot($lp, function () use (&$created): void {
        $created = true;
    });
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('with the lock but no free seat: refused, and the lock is released', !$created && src_has($err, '3 active users') && src_has(end($lp->log), 'RELEASE_LOCK'));
$lp->exec('UPDATE users SET active=0 WHERE id=3');
$created = false;
license_with_user_slot($lp, function () use (&$created): void {
    $created = true;
});
$lockLog = array_values(array_filter($lp->log, static fn (string $q): bool => src_has($q, '_LOCK(')));
check('with the lock and a free seat: created, lock taken before and released after (schema-scoped name)', $created && src_has($lockLog[0] ?? '', 'GET_LOCK') && src_has(end($lp->log), 'RELEASE_LOCK') && src_has(implode(' ', $lockLog), '.fncontrol_user_slot'));
// domain: a trusted base URL decides, the Host header alone proves nothing
check('base URL configured, request for the same host: that host', license_resolve_host('https://cmr.example.test', 'CMR.example.test:443') === 'cmr.example.test');
check('base URL configured, request with another Host header: not a licensed domain', license_resolve_host('https://cmr.example.test', 'other.example.test') === FN_LICENSE_HOST_MISMATCH && license_verify_text($make($base), $keys, $code, license_resolve_host('https://cmr.example.test', '203.0.113.9'))['error'] === 'license_err_domain');
check('copy with its own base URL on another domain: refused', license_verify_text($make($base), $keys, $code, license_resolve_host('https://copy.example.test', 'copy.example.test'))['error'] === 'license_err_domain');
check('web request WITHOUT a Host header is never taken for the canonical domain (nor for CLI)', license_resolve_host('https://cmr.example.test', '') === FN_LICENSE_HOST_MISMATCH && license_resolve_host('', '') === FN_LICENSE_HOST_MISMATCH && license_verify_text($make($base), $keys, $code, license_resolve_host('https://cmr.example.test', ''))['error'] === 'license_err_domain');
check('the mismatch marker can never be a licence domain (a licence listing it is invalid)', !preg_match(FN_LICENSE_DOMAIN_RE, FN_LICENSE_HOST_MISMATCH) && license_verify_text($make(['domains' => [FN_LICENSE_HOST_MISMATCH]] + $base), $keys, $code, FN_LICENSE_HOST_MISMATCH)['error'] === 'license_err_format' && license_verify_text($make(['domains' => ['host-mismatch.invalid', 'bad domain']] + $base), $keys, $code, null)['error'] === 'license_err_format');
check('a malformed Host header is a mismatch too; port and case are ignored', license_resolve_host('', 'evil host/../') === FN_LICENSE_HOST_MISMATCH && license_resolve_host('https://cmr.example.test', 'CMR.example.test:8443') === 'cmr.example.test');
check('without a base URL a web request is never a licensed domain, even with the right Host (no trust in the header)', license_resolve_host('', 'cmr.example.test') === FN_LICENSE_HOST_MISMATCH && license_verify_text($make($base), $keys, $code, license_resolve_host('', 'cmr.example.test'))['error'] === 'license_err_domain');
$licSrc = (string)file_get_contents("$root/app/core/license.php");
check('a licence cannot be installed before the base URL is set (clear message)', src_has($licSrc, "if (!license_base_url_configured()) return 'license_err_base_url';") && src_pos($licSrc, "license_err_base_url") < src_pos($licSrc, 'save_setting(\'license_text\''));
check('CLI uses the base URL; without one the domain cannot be told', license_resolve_host('https://cmr.example.test/sub', null) === 'cmr.example.test' && license_resolve_host('', null) === null);

// wiring
$auth = (string)file_get_contents("$root/app/core/auth.php");
check('can(): the licence is checked before the admin shortcut (admins are limited too)', src_pos($auth, 'license_perm_allowed($perm)') !== false && src_pos($auth, 'license_perm_allowed($perm)') < src_pos($auth, "if(\$u['role']==='admin')return true;", src_pos($auth, 'function can(')));
$licCode = (string)file_get_contents("$root/app/core/license.php");
$prod = (string)file_get_contents("$root/app/core/product.php");
check('licence keys come only from product.php (no config.php or setting can add one)', !str_contains($licCode, "CONFIG']['license") && src_has($licCode, 'product_license_public_keys()') && !str_contains($prod, "function_exists('product_license_public_keys')") && !str_contains($prod, "function_exists('product_update_public_keys')"));
require_once "$root/app/core/product.php";
$validKeys = static fn (array $ks): bool => $ks !== [] && array_filter($ks, static fn ($k): bool => strlen((string)base64_decode((string)$k, true)) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) === [];
check('the author public keys are set and are valid Ed25519 keys (licences + signed updates active)', $validKeys(product_license_public_keys()) && $validKeys(product_update_public_keys()) && array_keys(product_license_public_keys()) === ['L1'] && array_keys(product_update_public_keys()) === ['U1']);
$users = (string)file_get_contents("$root/app/views/users.php");
check('users: creation and reactivation take a licence seat', src_has($users, 'license_with_user_slot($pdo,') && src_has($users, 'if($active===0&&$newActive===1)license_assert_user_slot($pdo);'));
$ep = (string)file_get_contents(dirname(__DIR__).'/app/core/endpoints.php');
check('label print events and bulk verification are blocked without their module (endpoints.php)', src_has($ep, '($kind === \'labels\' && !license_feature(\'labels\'))') && src_has($ep, "if (!license_feature('verification')) { require_login(); license_module_denied('verification'); }")); // refused by request: tests/front_controller_behaviour_test.php
check('users: reactivation is counted and saved under the same seat lock', src_has($users, "\$seatLock=\$id!==(int)\$me['id']&&isset(\$_POST['active']);if(\$seatLock)license_user_lock(\$pdo);") && src_has($users, '}finally{if($seatLock)license_user_unlock($pdo);}'));
$cq = (string)file_get_contents("$root/app/core/customer_quality.php");
$cli = (string)file_get_contents("$root/bin/fncontrol-verify-customers.php");
check('read-only: bulk verification writes nothing (batch function and CLI)', src_has($cq, "if(!\$dryRun&&(!license_writable()||!license_feature('verification')))return") && src_has($cli, "if(!\$dry&&(!license_feature('verification')||!license_writable()))")); // web route by request: tests/front_controller_behaviour_test.php
$upd = (string)file_get_contents("$root/app/core/system_updates.php");
check('updates: fixed author keys win over config.php; any fixed key = signature required', src_has($upd, "\$list=\$fixed!==[]?array_values(\$fixed):[];") && src_has($upd, "if(\$list===[]){\$b64=trim((string)(\$GLOBALS['CONFIG']['updates']['public_key']??''));"));
$totp = (string)file_get_contents("$root/app/core/totp.php");
check('2FA: a missing key is never replaced silently while 2FA secrets exist', src_has($totp, "if(!is_file(\$path) && totp_secrets_exist()) {") && src_pos($totp, 'totp_secrets_exist()) {') < src_pos($totp, "\$fp=@fopen(\$path,'x+b')"));
$missing = [];
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require "$root/lang/$l.php";
    foreach (['admin_license', 'license_banner_trial', 'license_banner_readonly', 'license_user_limit', 'license_err_signature', 'license_err_install', 'license_err_domain', 'license_module_dock', 'totp_key_missing'] as $k) {
        if (($L[$k] ?? '') === '') {
            $missing[] = "$l:$k";
        }
    }
}
check('texts in en/pt/nl', $missing === []);
exit($fail ? 1 : 0);
