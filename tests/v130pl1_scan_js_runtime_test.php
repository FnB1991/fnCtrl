<?php

declare(strict_types=1);
// v1.3.0-pl1: executes loading-scan.js in Node with a fake page: start-up must not throw, a typed scan is sent with
// expected_user and CSRF, and another user's stored item is neither sent nor deleted.
$node = trim((string)shell_exec('command -v node'));
if ($node === '') {
    echo "SKIP node not installed\n";
    exit(0);
}
$out = trim((string)shell_exec(escapeshellarg($node).' '.escapeshellarg(__DIR__.'/js/loading_scan_runtime.js').' 2>&1'));
$r = json_decode($out, true);
$fail = 0;
foreach (['initialised' => 'script starts without errors','sent' => 'typed pallet is sent','expectedUser' => 'request carries expected_user','csrf' => 'request carries the CSRF token','foreignKept' => "other user's stored item is kept",'foreignNotSent' => "other user's item is not sent"] as $k => $label) {
    $ok = is_array($r) && !empty($r[$k]);
    echo ($ok ? 'PASS' : 'FAIL')." $label\n";
    if (!$ok) {
        $fail++;
    }
}
if ($fail) {
    echo "  node output: $out\n";
}
exit($fail === 0 ? 0 : 1);
