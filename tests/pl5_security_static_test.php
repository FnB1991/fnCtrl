<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// PL6 regression coverage for security controls introduced in PL5 and refined in PL6.
$root = dirname(__DIR__);
$read = static fn (string $p): string => (string)file_get_contents($root.'/'.$p);
$checks = [];
$bootstrap = $read('app/core/bootstrap.php');
$checks['CSP nonce helper remains compatible'] = src_has($bootstrap, "base64_encode(random_bytes(16))") && src_has($bootstrap, 'function csp_nonce()');
$checks['CSP Report-Only script-src is self only'] = src_has($bootstrap, "script-src 'self'") && !str_contains($bootstrap, "script-src 'self' 'nonce-");
$checks['CSP enforcement is configured from config.php, not CSP_ENFORCE'] = src_has($bootstrap, '$GLOBALS[\'CONFIG\'][\'csp_enforce\'] ?? true') && !str_contains($bootstrap, 'CSP_ENFORCE');
$checks['CSP enforcement policy retains frame-ancestors self'] = src_has($bootstrap, "frame-ancestors 'self'") && src_has($bootstrap, "header('Content-Security-Policy: ' . \$cspPolicy)");
foreach (['Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()','Cross-Origin-Opener-Policy: same-origin','X-Robots-Tag: noindex, nofollow','X-XSS-Protection: 0'] as $header) {
    $checks['security header '.$header] = src_has($bootstrap, $header);
}
$checks['Host session cookie name'] = src_has($bootstrap, "session_name('__Host-fnc')");
$checks['session cookie Secure, HttpOnly, SameSite=Lax, path=/'] = src_has($bootstrap, "['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']");
foreach (['app/views/customers.php' => 'customers.js','app/views/new.php' => 'shipment-form.js','app/views/shipments.php' => 'shipments.js','app/views/update-database.php' => 'update-database.js'] as $view => $asset) {
    $checks['external script loaded by '.$view] = src_has($read($view), "assets/{$asset}");
}
$checks['no runScripts or nonce meta in views'] = !str_contains(implode('', array_map(static fn ($f) => (string)file_get_contents($f), glob($root.'/app/views/*.php') ?: [])), 'runScripts') && !str_contains($read('app/core/render.php'), 'csp-nonce') && !str_contains($read('public/login.php'), 'csp-nonce');
// TST-01: login-attempt retention (30 days) is checked by behaviour in tests/v127pl22_security_integration_test.php (privacy_housekeeping deletes 30-day-old attempts)
$css = $read('public/assets/app.css');// v1.4.0-pl3: three self-hosted Inter faces (variable up to 400, static Medium 500-700, Black 800-900); fonts never come from an external host
preg_match_all('/@font-face\{[^}]*\}/', $css, $ff);
$checks['three self-hosted Inter @font-face rules, no external fonts'] = count($ff[0]) === 3 && !array_filter($ff[0], fn ($r) => !preg_match('/font-family:Inter;src:url\(fonts\/Inter-[A-Za-z]+\.woff2\)/', $r)) && !preg_match('/@import|fonts\.googleapis|url\(https?:/i', $css);
foreach (['Inter-SemiBold.woff2','Inter-Bold.woff2','Inter-ExtraBold.woff2'] as $font) {
    $checks['removed '.$font] = !is_file($root.'/public/assets/fonts/'.$font);
}
foreach (['app/core/render.php','public/login.php'] as $file) {
    $src = $read($file);
    $checks['font preload unversioned in '.$file] = src_has($src, 'assets/fonts/Inter-Variable.woff2') && !str_contains($src, 'Inter-Variable.woff2?v=');
}
$checks['installer endpoint removed'] = !is_file($root.'/public/install/index.php') && src_has($read('app/core/system_updates.php'), 'public/install/install.lock');
$checks['CMR missing SH is translated HTTP 404'] = src_has($read('app/core/documents.php'), "http_response_code(404)") && src_has($read('app/core/documents.php'), "exit(t('err_shipment_not_found'))");
$checks['login username and password autocomplete'] = src_has($read('public/login.php'), 'autocomplete="username"') && src_has($read('public/login.php'), 'autocomplete="current-password"');
$checks['password change autocomplete'] = src_has($read('app/views/password.php'), 'autocomplete="current-password"') && src_count($read('app/views/password.php'), 'autocomplete="new-password"') === 2;
$checks['user creation password autocomplete'] = src_has($read('app/views/user-dialog.php'), 'autocomplete="new-password"');
$checks['system update password fields use current-password'] = src_count($read('app/views/system-update.php'), 'autocomplete="current-password"') >= 4;
$failed = 0;
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
    if (!$ok) {
        $failed++;
    }
}
echo count($checks).' checks, '.$failed." failed\n";
exit($failed ? 1 : 0);
