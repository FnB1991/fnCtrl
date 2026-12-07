<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.6.0: licence page details from fnAdmin (sanitised), product names, coloured states.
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
$T = require $root . '/lang/en.php';
function t(string $k, array $v = []): string
{
    $s = $GLOBALS['T'][$k] ?? $k;
    foreach ($v as $a => $b) {
        $s = str_replace('{' . $a . '}', (string)$b, $s);
    } return $s;
}
require $root . '/app/core/license.php';
$c = license_online_clean_info(['licence' => 'FN2611NL000006', 'customer' => ['company' => 'ACME BV', 'number' => '7', 'email' => 'a@b.nl', 'evil' => '<script>'], 'plan' => 'fnCtrl Dispatch Plus',
    'modules' => ['Dock Control', ['x'], str_repeat('m', 500)], 'users' => '10', 'supplier' => ['name' => 'FN Solutions', 'website' => 'https://fnsolutions.online'], 'extra' => 'dropped']);
check('known fields are kept', $c['customer']['company'] === 'ACME BV' && $c['customer']['number'] === 7 && $c['plan'] === 'fnCtrl Dispatch Plus' && $c['users'] === 10);
check('unknown fields are dropped', !isset($c['extra']) && !isset($c['customer']['evil']));
check('module list keeps only short strings', $c['modules'][0] === 'Dock Control' && count($c['modules']) === 2 && mb_strlen($c['modules'][1]) === 80);
check('garbage info becomes empty strings, not errors', license_online_clean_info(['customer' => 'x', 'supplier' => 5])['customer']['company'] === '');
$pub = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey($pub);
$keys = ['L1' => base64_encode(sodium_crypto_sign_publickey($pub))];
$raw = json_encode(['v' => 1, 'lic' => 'FN1', 'install' => str_repeat('a', 64), 'nonce' => str_repeat('b', 32), 'at' => 1000, 'status' => 'active', 'current' => 'FN1', 'license' => null, 'info' => ['customer' => ['company' => 'X']]]);
$env = json_encode(['format' => 'fncontrol-status', 'v' => 1, 'kid' => 'L1', 'payload' => base64_encode($raw), 'sig' => base64_encode(sodium_crypto_sign_detached("fncontrol-status-v1\n" . $raw, $sk))]);
$v = license_online_verify($env, $keys, 'FN1', str_repeat('a', 64), str_repeat('b', 32), 1000);
check('the signed answer carries the customer details', $v['ok'] && $v['data']['info']['customer']['company'] === 'X');
$view = (string)file_get_contents($root . '/app/views/license.php');
check('page shows coloured state pills and the fnAdmin details', src_has($view, 'lic-pill') && src_has($view, 'license_online_info()') && src_has($view, "'license_customer_title'"));
check('page never prints fnAdmin values without escaping', src_count($view, "h(\$cust") >= 5 && !str_contains($view, "'>' . \$cust"));
foreach (['en', 'nl', 'pt'] as $lg) {
    $L = require $root . "/lang/$lg.php";
    check("$lg: product names and new labels", $L['license_plan_cmr_labels'] === 'fnCtrl Dispatch Plus' && isset($L['license_customer_title'], $L['license_support_title'], $L['license_number'], $L['license_upload_help']));
}
check('licence page styles exist', src_has((string)file_get_contents($root . '/public/assets/app.css'), '.lic-pill.ok'));
exit($fail ? 1 : 0);
