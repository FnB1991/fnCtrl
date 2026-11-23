<?php
declare(strict_types=1);
// Installer hardening (2026-11-23): the preflight checks every extension the application uses at run time, and the
// site address rule accepts plain HTTP only for the loopback addresses. Pure functions only; no database.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }

require_once $root . '/app/core/install.php';

// ---- 1. preflight covers the extensions the code uses ----
$required = ['zip', 'curl', 'iconv', 'fileinfo'];
foreach ($required as $ext) {
    check("FN_INSTALL_EXTENSIONS lists $ext", in_array($ext, FN_INSTALL_EXTENSIONS, true));
}
$tmp = sys_get_temp_dir() . '/fn-hardening-' . bin2hex(random_bytes(4));
mkdir($tmp . '/sql', 0700, true);
file_put_contents($tmp . '/sql/schema.sql', '-- test');
$allExt = array_fill_keys(FN_INSTALL_EXTENSIONS, true);
check('preflight passes with every extension', install_preflight_ok(install_preflight($tmp, '8.5.0', $allExt)));
foreach ($required as $ext) {
    $without = $allExt;
    $without[$ext] = false;
    check("preflight refuses a missing $ext", !install_preflight_ok(install_preflight($tmp, '8.5.0', $without)));
}

// ---- 2. site address: https for any host, http only for loopback ----
$good = ['db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => 'fn_test', 'db_user' => 'fn_user',
    'timezone' => 'Europe/Amsterdam', 'lang' => 'en', 'admin_login' => 'admin', 'admin_name' => 'Admin'];
$urlErr = static fn (string $url): bool => in_array('install_err_base_url', install_validate(['base_url' => $url] + $good), true);
check('https address accepted', !$urlErr('https://teste.example.com'));
check('https address with port and path accepted', !$urlErr('https://teste.example.com:8443/fnctrl/'));
check('http 127.0.0.1 with port accepted', !$urlErr('http://127.0.0.1:8080/'));
check('http localhost accepted', !$urlErr('http://localhost/'));
check('http on a public host refused', $urlErr('http://x.com'));
check('http on a private LAN address refused', $urlErr('http://192.168.1.10/'));
check('http on a lookalike loopback name refused', $urlErr('http://127.0.0.1.example.com/'));
check('no scheme refused', $urlErr('teste.example.com'));

// ---- 3. texts exist in en, pt and nl ----
$langs = ['en' => require $root . '/lang/en.php', 'pt' => require $root . '/lang/pt.php', 'nl' => require $root . '/lang/nl.php'];
foreach (['zip', 'curl', 'iconv', 'fileinfo'] as $ext) {
    foreach ($langs as $code => $T) {
        check("install_check_ext_$ext exists in $code", isset($T['install_check_ext_' . $ext]) && $T['install_check_ext_' . $ext] !== '');
    }
}
foreach ($langs as $code => $T) {
    check("install_err_base_url mentions loopback in $code", str_contains((string)($T['install_err_base_url'] ?? ''), '127.0.0.1'));
}

// clean up the temporary folder
@unlink($tmp . '/sql/schema.sql');
@rmdir($tmp . '/sql');
@rmdir($tmp);

echo $fail === 0 ? "ALL OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
