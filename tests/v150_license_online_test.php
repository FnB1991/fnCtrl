<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.5.0: online licence check — signed status answers, replay/forgery protection, block rules, offline tolerance.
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
    echo "SKIP online licence test (sodium not available)\n";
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

$pair = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey($pair);
$keys = ['L1' => base64_encode(sodium_crypto_sign_publickey($pair))];
$other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
$now = 1_800_000_000;
$inst = str_repeat('ab', 32);
$nonce = str_repeat('0f', 16);
// what fnAdmin answers
$answer = static function (array $over = [], ?string $key = null, string $prefix = "fncontrol-status-v1\n") use ($sk, $inst, $nonce, $now): string {
    $p = $over + ['v' => 1, 'lic' => 'FN2611NL000001', 'install' => $inst, 'nonce' => $nonce, 'at' => $now, 'status' => 'active', 'current' => 'FN2611NL000001', 'license' => null];
    $raw = (string)json_encode($p, JSON_UNESCAPED_SLASHES);
    return (string)json_encode(['format' => 'fncontrol-status', 'v' => 1, 'kid' => 'L1', 'payload' => base64_encode($raw), 'sig' => base64_encode(sodium_crypto_sign_detached($prefix . $raw, $key ?? $sk))]);
};
$v = static fn (string $body, string $n = '') => license_online_verify($body, $keys, 'FN2611NL000001', $inst, $n !== '' ? $n : $nonce, $now);
check('a signed "active" answer is accepted', $v($answer())['ok'] && $v($answer())['data']['status'] === 'active');
check('a signed "revoked" answer is accepted', $v($answer(['status' => 'revoked']))['data']['status'] === 'revoked');
check('an answer signed with another key is refused', $v($answer([], $other))['error'] === 'signature');
check('a licence signature (other prefix) cannot be reused as a status answer', $v($answer([], null, "fncontrol-license-v1\n"))['error'] === 'signature');
$env = json_decode($answer(['status' => 'revoked']), true);
$p = json_decode(base64_decode($env['payload']), true);
$p['status'] = 'active';
$env['payload'] = base64_encode((string)json_encode($p));
check('turning "revoked" into "active" breaks the signature', $v((string)json_encode($env))['error'] === 'signature');
check('a replayed answer (other nonce) is refused', $v($answer(), str_repeat('11', 16))['error'] === 'mismatch');
check('an answer for another licence is refused', $v($answer(['lic' => 'FN2611NL000002']))['error'] === 'mismatch');
check('an answer for another installation is refused', $v($answer(['install' => str_repeat('cd', 32)]))['error'] === 'mismatch');
check('an old answer (20 min) is refused', $v($answer(['at' => $now - 1200]))['error'] === 'time');
check('an unknown status is refused', $v($answer(['status' => 'free']))['error'] === 'format');
check('garbage and HTML error pages are refused', $v('<html>502</html>')['ok'] === false && $v('')['ok'] === false);
check('a new licence in the answer is passed on', $v($answer(['current' => 'FN2611NL000002', 'license' => '{"x":1}']))['data']['license'] === '{"x":1}');

// block rules
$lic = ['lic' => 'FN2611NL000001', 'customer' => 'X', 'plan' => 'cmr_labels', 'modules' => ['dock'], 'users' => 5, 'issued' => '2026-11-20', 'until' => '2099-12-31', 'domains' => ['a.test']];
$state = license_compute_state($lic, 0, $now, '2027-01-15');
$ap = static fn (string $st, string $l, int $okAt) => license_apply_online($state, ['status' => $st, 'lic' => $l, 'ok_at' => $okAt], $now);
check('active answer: licensed and writable', $ap('active', 'FN2611NL000001', $now)['status'] === 'licensed' && $ap('active', 'FN2611NL000001', $now)['writable']);
foreach (['revoked', 'suspended', 'unknown'] as $st) {
    check("$st: blocked and not writable", $ap($st, 'FN2611NL000001', $now)['status'] === 'blocked' && !$ap($st, 'FN2611NL000001', $now)['writable'] && $ap($st, 'FN2611NL000001', $now)['block_reason'] === $st);
}
check('a revocation of an older licence does not block the new one', $ap('revoked', 'LIC-0004', $now)['status'] === 'licensed');
check('2 days without contact: still fine, no warning', $ap('active', 'FN2611NL000001', $now - 2 * 86400)['status'] === 'licensed' && !$ap('active', 'FN2611NL000001', $now - 2 * 86400)['online']['warn']);
check('4 days without contact: warning for admins, still writable', $ap('active', 'FN2611NL000001', $now - 4 * 86400)['online']['warn'] && $ap('active', 'FN2611NL000001', $now - 4 * 86400)['writable']);
check('8 days without contact: blocked (offline)', $ap('active', 'FN2611NL000001', $now - 8 * 86400)['block_reason'] === 'offline');
check('no licence (trial) is not affected by the online state', license_apply_online(license_compute_state(null, $now, $now, '2027-01-15'), ['status' => 'revoked', 'lic' => 'FN2611NL000001', 'ok_at' => 1], $now)['status'] === 'trial');

// wiring
$auth = (string)file_get_contents($root . '/app/core/auth.php');
check('require_login runs the check and the block gate', src_has($auth, 'license_online_maybe_check();') && src_has($auth, 'license_block_gate($u);'));
$prod = (string)file_get_contents($root . '/app/core/product.php');
check('the check URL is fixed in product.php (https)', src_has($prod, "'https://licence.fnsolutions.online/api/check.php'"));
check('cron script exists and is CLI-only', src_has((string)file_get_contents($root . '/bin/fncontrol-license-check.php'), "PHP_SAPI !== 'cli'"));
foreach (['en', 'nl', 'pt'] as $lg) {
    $L = require $root . "/lang/$lg.php";
    check("$lg has the online licence texts", isset($L['license_blocked_revoked'], $L['license_blocked_offline'], $L['license_online_check_now'], $L['license_status_blocked'], $L['license_online_result_updated']));
}
exit($fail ? 1 : 0);
