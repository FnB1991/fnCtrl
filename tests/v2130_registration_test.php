<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2.13.0: installation registration with fnAdmin -- signed requests, signed answers, blocked state, wiring.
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
    echo "SKIP registration test (sodium not available)\n";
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

// ------------------------------------------------------------------ request (what fnAdmin receives)
$inst = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
$req = license_register_request(['install_code' => 'FNC-7K2P-9XQM-4TDA-H3WN', 'nonce' => str_repeat('ab', 16), 'at' => 1_800_000_000, 'host' => 'cmr.example.com',
    'version' => '2.13.0', 'php' => '8.5.0', 'db' => '11.8.10-MariaDB', 'users' => 2, 'company' => 'Example Logistics BV', 'email' => 'ops@example.com'], $inst);
$env = json_decode($req, true);
$raw = (string)base64_decode((string)($env['payload'] ?? ''), true);
$p = json_decode($raw, true);
check('request has the registration format', ($env['format'] ?? '') === 'fncontrol-register' && ($env['v'] ?? 0) === 1 && is_array($p) && ($p['v'] ?? 0) === 1);
check(
    'request signature verifies with the public key it carries ("fncontrol-register-v1\n")',
    sodium_crypto_sign_verify_detached((string)base64_decode((string)$env['sig']), "fncontrol-register-v1\n" . $raw, (string)base64_decode((string)$p['pub']))
);
check('request carries the installation key, not its secret', base64_decode((string)$p['pub']) === sodium_crypto_sign_publickey_from_secretkey($inst) && !str_contains($req, base64_encode($inst)));
check('request carries only the agreed fields', array_keys($p) === ['v', 'install_code', 'pub', 'nonce', 'at', 'host', 'version', 'php', 'db', 'users', 'company', 'email']);
check('company and e-mail are capped', mb_strlen((string)json_decode((string)base64_decode((string)json_decode(license_register_request(['company' => str_repeat('é', 400)], $inst), true)['payload']), true)['company']) === 190);

// ------------------------------------------------------------------ answer (what fnAdmin sends back)
$pair = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey($pair);
$keys = ['L1' => base64_encode(sodium_crypto_sign_publickey($pair))];
$now = 1_800_000_000;
$hash = str_repeat('cd', 32);
$nonce = str_repeat('0f', 16);
$answer = static function (array $over = [], ?string $key = null) use ($sk, $hash, $nonce, $now): string {
    $p = $over + ['v' => 1, 'kind' => 'register', 'install' => $hash, 'nonce' => $nonce, 'at' => $now, 'status' => 'pending', 'license' => null];
    $raw = (string)json_encode($p, JSON_UNESCAPED_SLASHES);
    return (string)json_encode(['format' => 'fncontrol-status', 'v' => 1, 'kid' => 'L1', 'payload' => base64_encode($raw), 'sig' => base64_encode(sodium_crypto_sign_detached("fncontrol-status-v1\n" . $raw, $key ?? $sk))]);
};
$v = static fn (string $b, string $n = '') => license_register_verify($b, $keys, $hash, $n !== '' ? $n : $nonce, $now);
check('a signed "pending" answer is accepted', $v($answer())['ok'] && $v($answer())['data']['status'] === 'pending');
check('a signed "blocked" answer is accepted', $v($answer(['status' => 'blocked']))['data']['status'] === 'blocked');
check('an "approved" answer passes its licence on', $v($answer(['status' => 'approved', 'license' => '{"x":1}']))['data']['license'] === '{"x":1}');
check('a licence in a "pending" answer is ignored', $v($answer(['license' => '{"x":1}']))['data']['license'] === null);
check('an answer signed with another key is refused', $v($answer([], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())))['error'] === 'signature');
check('an answer for another installation is refused', $v($answer(['install' => str_repeat('ef', 32)]))['error'] === 'mismatch');
check('a replayed answer (other nonce) is refused', $v($answer(), str_repeat('11', 16))['error'] === 'mismatch');
check('an old answer is refused', $v($answer(['at' => $now - 1200]))['error'] === 'time');
check('an unknown status is refused', $v($answer(['status' => 'active']))['error'] === 'format');
check('a normal check answer (no kind) cannot be used as a registration answer', $v($answer(['kind' => null]))['error'] === 'format');
check('garbage is refused', !$v('<html>502</html>')['ok'] && !$v('')['ok']);
// and the other way round: a registration answer is no licence-check answer (it has no licence number)
check('a registration answer cannot be used as a licence-check answer', !license_online_verify($answer(), $keys, 'FN2612NL000001', $hash, $nonce, $now)['ok']);

// ------------------------------------------------------------------ state
$trial = license_compute_state(null, $now - 3600, $now, '2027-01-15');
check('pending keeps the local trial', license_apply_register($trial, 'pending')['status'] === 'trial' && license_apply_register($trial, 'pending')['writable'] === true);
$b = license_apply_register($trial, 'blocked');
check('blocked by the supplier blocks the installation, even during the trial', $b['status'] === 'blocked' && $b['writable'] === false && $b['block_reason'] === 'registration');
$lic = license_compute_state(['lic' => 'FN1', 'plan' => 'cmr', 'modules' => [], 'users' => 3, 'until' => '2027-12-31'], 0, $now, '2027-01-15');
check('a licensed installation ignores an old "blocked" registration', license_apply_register($lic, 'blocked')['status'] === 'licensed');
check('the blocked message exists', isset($T['license_blocked_registration']) && $T['license_blocked_registration'] !== '');

// ------------------------------------------------------------------ wiring
$state = (string)file_get_contents($root . '/app/core/license.php');
$cron = (string)file_get_contents($root . '/bin/fncontrol-license-check.php');
$online = (string)file_get_contents($root . '/app/core/license_online.php');
$reg = (string)file_get_contents($root . '/app/core/license_register.php');
check('licence state applies the registration only without a licence', src_has($state, "\$state = license_apply_register(\$state, setting('license_register_status', ''));"));
check('cron registers when there is no licence', src_has($cron, "if (\$r === 'no-licence') {") && src_has($cron, "license_register_check(true)"));
check('pages register when cron is not running', src_has($online, 'license_register_maybe();') && src_has($reg, "(int)setting('license_online_cron_at', '0') > time() - 900"));
check('a delivered licence passes the same check as a pasted one', src_has($reg, "license_verify_text(\$v['data']['license'], product_license_public_keys(), \$code,"));
check('registration URL is fixed in product.php', src_has((string)file_get_contents($root . '/app/core/product.php'), "return 'https://licence.fnsolutions.online/api/register.php';"));
check('the Licence page explains what is sent', src_has((string)file_get_contents($root . '/app/views/license.php'), "t('license_register_privacy')"));
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require $root . "/lang/$l.php";
    $missing = array_filter(['license_register_title', 'license_register_status_pending', 'license_register_status_approved', 'license_register_status_blocked', 'license_register_status_none',
        'license_register_help', 'license_register_privacy', 'license_register_now', 'license_register_result_pending', 'license_register_result_blocked', 'license_register_result_activated',
        'license_register_result_skipped', 'license_register_result_licensed', 'license_register_result_error', 'license_blocked_registration', 'install_done_registration'], static fn ($k) => !isset($L[$k]) || $L[$k] === '');
    check("$l: registration texts present", $missing === []);
}
exit($fail ? 1 : 0);
