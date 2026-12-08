<?php

declare(strict_types=1);
/*
 * 2.7.0: contracts with fnAdmin and the fnCtrl Installer, checked with fnCtrl's own code.
 * tests/contract/ holds byte-identical copies of the fixtures the other repositories produce:
 *   keys.json, licence-v1.lic, status-v1.json, manifest-v1.json, manifest-v1.sig  <- fnAdmin tests/contract/generate.php
 *   install-answers-v1.json, install-result-v1.json                              <- fnCtrl_Installer tests/contract/
 * fnAdmin and the Installer test that they still produce exactly these files; this test proves fnCtrl accepts them.
 * The keys are public test-only keys, never the real L1/U1 in app/core/product.php.
 * Also covers the update offer of the licence check and the authenticated download (update_online.php).
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
if (!function_exists('sodium_crypto_sign_verify_detached')) {
    echo "SKIP contract test (sodium not available)\n";
    exit(0);
}
$T = require $root . '/lang/en.php';
function t(string $k, array $v = []): string
{
    $s = $GLOBALS['T'][$k] ?? $k;
    foreach ($v as $a => $b) {
        $s = str_replace('{' . $a . '}', (string)$b, $s);
    }
    return $s;
}
define('FNCONTROL_TEST_BOOTSTRAP', true);
require $root . '/app/core/license.php';
require_once $root . '/app/core/system_updates.php';
require_once $root . '/app/core/update_online.php';
require_once $root . '/app/core/install.php';

$c = static fn (string $f): string => (string)file_get_contents($root . '/tests/contract/' . $f);
$keys = json_decode($c('keys.json'), true);
check('contract keys are test keys, not the product keys', is_array($keys) && $keys['L1'] !== product_license_public_keys()['L1'] && $keys['U1'] !== product_update_public_keys()['U1']);

// ---- licence (fnAdmin fnadmin_make_license)
$code = 'FNC-7K2P-9XQM-4TDA-H3WN';
$lic = license_verify_text($c('licence-v1.lic'), ['L1' => $keys['L1']], $code, 'cmr.client-company.com');
check('fnAdmin licence accepted', $lic['ok'] && $lic['data']['lic'] === 'FN2612NL000001' && $lic['data']['plan'] === 'cmr_labels' && $lic['data']['users'] === 10 && $lic['data']['modules'] === ['dock', 'verification', 'analytics']);
check('fnAdmin licence bound to its domain', license_verify_text($c('licence-v1.lic'), ['L1' => $keys['L1']], $code, 'other.example.com')['error'] === 'license_err_domain');
check('fnAdmin licence bound to its installation code', license_verify_text($c('licence-v1.lic'), ['L1' => $keys['L1']], 'FNC-0000-0000-0000-0000', 'cmr.client-company.com')['error'] === 'license_err_install');
check('fnAdmin licence refused with the product key (not signed by it)', license_verify_text($c('licence-v1.lic'), product_license_public_keys(), $code, 'cmr.client-company.com')['ok'] === false);

// ---- online status answer with an update offer (fnAdmin fa_online_handle / fnadmin_status_envelope)
$st = license_online_verify(trim($c('status-v1.json')), ['L1' => $keys['L1']], 'FN2612NL000001', license_install_hash($code), str_repeat('ab', 16), 1796688000);
check('fnAdmin status answer accepted', $st['ok'] && $st['data']['status'] === 'active' && $st['data']['current'] === 'FN2612NL000001');
check('fnAdmin display info read', ($st['data']['info']['plan'] ?? '') === 'fnCtrl Dispatch Plus' && ($st['data']['info']['customer']['company'] ?? '') === 'Client B.V.');
check('fnAdmin reports whether updates are included (2.7.1)', ($st['data']['info']['updates'] ?? null) === true);
check('updates flag: only true/false kept, missing = unknown', license_online_clean_info(['updates' => false])['updates'] === false && license_online_clean_info(['updates' => 1])['updates'] === null && license_online_clean_info([])['updates'] === null);
check('updates flag applies only to the installed licence', update_online_entitlement(['licence' => 'FN1', 'updates' => false], 'FN1') === false && update_online_entitlement(['licence' => 'FN1', 'updates' => true], 'FN1') === true
    && update_online_entitlement(['licence' => 'FN0', 'updates' => true], 'FN1') === null && update_online_entitlement(['licence' => 'FN1', 'updates' => null], 'FN1') === null && update_online_entitlement(['licence' => '', 'updates' => true], '') === null);
$licView = (string)file_get_contents($root . '/app/views/license.php');
check('Licence page shows the updates row', str_contains($licView, "t('license_updates')") && str_contains($licView, "'license_updates_included'") && str_contains($licView, "'license_updates_not_included'"));
$offer = $st['data']['update'] ?? null;
check('fnAdmin update offer read', is_array($offer) && $offer['version'] === '2.7.0' && $offer['requires'] === '2.6.0' && $offer['signed_update_id'] === 7 && $offer['sha256'] === hash('sha256', 'contract package') && str_contains($offer['notes'], 'Contract fixture'));
check('fnAdmin status answer refused with another nonce', license_online_verify(trim($c('status-v1.json')), ['L1' => $keys['L1']], 'FN2612NL000001', license_install_hash($code), str_repeat('cd', 16), 1796688000)['error'] === 'mismatch');

// ---- update package signature (fnAdmin fnadmin_sign_manifest)
$raw = $c('manifest-v1.json');
$u1 = [(string)base64_decode($keys['U1'], true)];
check('fnAdmin manifest.sig accepted', (static function () use ($raw, $c, $u1): bool {
    try {
        update_verify_signature($raw, $c('manifest-v1.sig'), $u1);
        return true;
    } catch (Throwable $e) {
        return false;
    }
})());
check('a changed manifest breaks the signature', (static function () use ($raw, $c, $u1): bool {
    try {
        update_verify_signature(str_replace('2.6.0', '2.5.0', $raw), $c('manifest-v1.sig'), $u1);
        return false;
    } catch (Throwable $e) {
        return true;
    }
})());
$m = json_decode($raw, true);
check('fnAdmin manifest uses package format 2', ($m['app'] ?? '') === 'fnControl' && ($m['format'] ?? 0) === 2 && is_array($m['base'] ?? null) && is_array($m['files'] ?? null) && ($m['requires'] ?? '') === '2.6.0');

// ---- installer answers file (fnCtrl_Installer panel + server script) and --json result
$tmpAns = sys_get_temp_dir() . '/fn-contract-answers-' . bin2hex(random_bytes(4)) . '.json';
file_put_contents($tmpAns, $c('install-answers-v1.json'));
chmod($tmpAns, 0600);
$a = install_read_answers($tmpAns);
$in = $a['in'];
check('installer answers read', $in['db_name'] === 'fnc_cmr_client_company' && $a['db_pass'] === 'Db-Pass-Test-Contract-1' && $in['base_url'] === 'https://cmr.client-company.com' && $in['lang'] === 'nl');
check('installer admin answers read', $in['admin_login'] === 'admin' && $in['admin_name'] === 'Jan de Vries' && ($in['admin_password'] ?? '') === 'Test-Client-Pass-2026' && $in['admin_must_change'] === false && $in['admin_2fa_required'] === true);
check('installer company answers read (wizard skipped)', ($in['install_id'] ?? '') === $code && ($in['sh_prefix'] ?? '') === 'CC' && ($in['sender_name'] ?? '') === 'Client B.V.' && ($in['place_city'] ?? '') === 'Rotterdam' && ($in['sender_postcode_city'] ?? '') === '3011 AA Rotterdam');
check('installer answers file deleted after reading', !file_exists($tmpAns));
$result = json_decode($c('install-result-v1.json'), true);
$bin = (string)file_get_contents($root . '/bin/fncontrol-install.php');
$missing = [];
foreach (array_keys((array)$result) as $k) {
    if (!str_contains($bin, "'" . $k . "' =>")) {
        $missing[] = $k;
    }
}
check('every field of the installer result fixture is emitted by bin/fncontrol-install.php --json', $missing === [], implode(', ', $missing));
check('licence block of the result', str_contains($bin, "\$licenseResult = ['given' => false, 'ok' => false, 'error' => ''];"));

// ---- update offer rules
$good = ['version' => '2.7.0', 'requires' => '2.6.0', 'sha256' => str_repeat('a', 64), 'notes' => "Line 1\x07\nLine 2", 'signed_update_id' => 3];
check('offer kept, control characters removed', license_online_clean_update($good) === ['version' => '2.7.0', 'requires' => '2.6.0', 'sha256' => str_repeat('a', 64), 'notes' => "Line 1\nLine 2", 'signed_update_id' => 3]);
check('offer for an older or the same version ignored', license_online_clean_update(['version' => '2.6.0'] + $good) === null && license_online_clean_update(['version' => '2.5.0'] + $good) === null);
check('malformed offers ignored', license_online_clean_update(['sha256' => 'x'] + $good) === null && license_online_clean_update(['signed_update_id' => '3'] + $good) === null
    && license_online_clean_update(['version' => '2.7'] + $good) === null && license_online_clean_update(['notes' => ['x']] + $good) === null);
check('long notes capped', mb_strlen((string)license_online_clean_update(['notes' => str_repeat('é', 5000)] + $good)['notes']) === 4000);
check('stored offer applies only to the version it was made for', update_online_offer((string)json_encode($good), '2.6.0') !== null && update_online_offer((string)json_encode($good), '2.6.1') === null && update_online_offer('', '2.6.0') === null && update_online_offer('garbage', '2.6.0') === null);
check('no offer from a revoked answer', (static function () use ($c, $keys, $code): bool {
    $sk = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(hash('sha256', 'fnctrl-contract-test-L1', true)));
    $p = json_decode((string)base64_decode((string)json_decode(trim($c('status-v1.json')), true)['payload']), true);
    $p['status'] = 'revoked';
    $raw = (string)json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $env = (string)json_encode(['format' => 'fncontrol-status', 'v' => 1, 'kid' => 'L1', 'payload' => base64_encode($raw), 'sig' => base64_encode(sodium_crypto_sign_detached("fncontrol-status-v1\n" . $raw, $sk))]);
    $v = license_online_verify($env, ['L1' => $keys['L1']], 'FN2612NL000001', license_install_hash($code), str_repeat('ab', 16), 1796688000);
    return $v['ok'] && $v['data']['update'] === null;
})());
check('download errors map to clear messages', update_online_http_error(0) === 'update_online_err_connection' && update_online_http_error(403) === 'update_online_err_not_entitled'
    && update_online_http_error(404) === 'update_online_err_not_found' && update_online_http_error(429) === 'update_online_err_busy' && update_online_http_error(500) === 'update_online_err_http');
check('download URL fixed in product.php (fnAdmin endpoint)', product_update_download_url() === 'https://licence.fnsolutions.online/api/update-download.php');

// ---- authenticated download against a local stand-in for fnAdmin's /api/update-download.php
$dir = sys_get_temp_dir() . '/fn-dl-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
file_put_contents($dir . '/router.php', '<?php $r = json_decode((string)file_get_contents("php://input"), true);'
    . ' if (($r["signed_update_id"] ?? 0) === 7 && ($r["lic"] ?? "") === "FN2612NL000001" && preg_match("/^[a-f0-9]{64}$/", (string)($r["install"] ?? ""))) { header("Content-Type: application/zip"); echo "PKZIP-contract"; }'
    . ' else { http_response_code(403); header("Content-Type: application/json"); echo "{\"error\":\"not entitled\"}"; }');
$port = random_int(20000, 60000);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    usleep(100000);
    $s = @fsockopen('127.0.0.1', $port);
    if ($s) {
        $up = true;
        fclose($s);
    }
}
if ($up) {
    $url = 'http://127.0.0.1:' . $port . '/';
    [$http, $err] = update_online_fetch($url, (string)json_encode(['lic' => 'FN2612NL000001', 'install' => license_install_hash($code), 'signed_update_id' => 7]), $dir . '/ok.zip');
    check('entitled download is saved', $http === 200 && (string)@file_get_contents($dir . '/ok.zip') === 'PKZIP-contract', $http . ' ' . $err);
    [$http] = update_online_fetch($url, (string)json_encode(['lic' => 'FN2612NL000001', 'install' => license_install_hash($code), 'signed_update_id' => 8]), $dir . '/no.zip');
    check('refused download reports HTTP 403', $http === 403);
    [$http] = update_online_fetch($url, '{}', $dir . '/ok.zip');
    check('an existing file is never overwritten', $http === 0);
} else {
    check('local download stand-in started', false);
}
proc_terminate($proc);
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

// ---- wiring
$action = (string)file_get_contents($root . '/app/actions/system-update.php');
check('System update downloads the offer and validates it like an upload', str_contains($action, "\$action === 'download_offer'") && str_contains($action, '$dest = update_online_download($offer);') && str_contains($action, '$plan = update_make_plan($dest);'));
check('the offer is stored by the licence check only for the running version', str_contains((string)file_get_contents($root . '/app/core/license_online.php'), "\$offer['requires'] === product_version()"));
check('update_online.php is loaded by the bootstrap', str_contains((string)file_get_contents($root . '/app/core/bootstrap.php'), "require_once __DIR__.'/update_online.php';"));

fn_harness_finish('v270_contract');
