<?php

declare(strict_types=1);
/*
 * 2.13.1 (LIC-02, LIC-03): a refusal caused by the licence says so (read-only mode, missing module), and recording a
 * proof of delivery stays allowed in read-only mode on purpose (owner decision 2026-12-16).
 */
require __DIR__ . '/_harness.php';
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$licenseSrc = (string)file_get_contents($root . '/app/core/license.php');
$authSrc = (string)file_get_contents($root . '/app/core/auth.php');

// ---------------------------------------------------------------- LIC-02: behaviour of license_denial_message()
$GLOBALS['T2131'] = ['writable' => false, 'features' => ['dock' => true, 'analytics' => true]];
function t(string $k, array $v = []): string
{
    return $k . ($v ? ':' . implode(',', $v) : '');
}
function license_writable(): bool
{
    return $GLOBALS['T2131']['writable'];
}
function license_perm_allowed(string $perm): bool
{
    $s = $GLOBALS['T2131'];
    if (!$s['writable'] && in_array($perm, FN_LICENSE_WRITE_PERMS, true)) {
        return false;
    }
    if (str_starts_with($perm, 'loading.') && empty($s['features']['dock'])) {
        return false;
    }
    if (str_starts_with($perm, 'reports.') && empty($s['features']['analytics'])) {
        return false;
    }
    return true;
}
function permission_dependencies(string $perm): array
{
    return ['shipments.templates' => ['shipments.create'], 'shipments.pod' => ['shipments.view'], 'reports.export' => ['reports.view']][$perm] ?? [];
}
preg_match('/const FN_LICENSE_WRITE_PERMS = \[[^\]]*\];/', $licenseSrc, $m);
eval(($m[0] ?? '') . "\n" . (string)src_function($licenseSrc, 'license_denial_message'));

check('read-only: a write permission explains read-only mode', license_denial_message('loading.confirm') === 'license_readonly_denied');
check('read-only: a dependency on a write permission also explains it (Save as template)', license_denial_message('shipments.templates') === 'license_readonly_denied');
check('read-only: templates are a write permission of their own (admins skip dependencies in can())', license_denial_message('shipments.templates') === 'license_readonly_denied' && str_contains((string)($m[0] ?? ''), "'shipments.templates'"));
check('read-only: printing is not refused by the licence', license_denial_message('shipments.print') === null);
check('read-only: recording a POD is not refused by the licence (LIC-03)', license_denial_message('shipments.pod') === null);
$GLOBALS['T2131'] = ['writable' => true, 'features' => ['dock' => false, 'analytics' => false]];
check('missing Dock Control names the module', license_denial_message('loading.confirm') === 'license_module_missing:license_module_dock');
check('missing Analytics names the module, also through a dependency', license_denial_message('reports.export') === 'license_module_missing:license_module_analytics');
$GLOBALS['T2131'] = ['writable' => true, 'features' => ['dock' => true, 'analytics' => true]];
check('active licence: no licence reason (role permissions decide)', license_denial_message('shipments.create') === null);

// ---------------------------------------------------------------- LIC-02: where it is used
$req = (string)src_function($authSrc, 'require_perm');
check('require_perm() shows the licence reason on pages and in JSON', src_has($req, "\$denied = (\$perm === FN_ADMIN_ROLE_ONLY || !function_exists('license_denial_message') ? null : license_denial_message(\$perm)) ?? t('permission_denied');") && src_has($req, "json_encode(['ok' => false,'error' => \$denied])") && src_has($req, "h(\$denied)"));
check('domain_require() uses the same reason', src_has((string)file_get_contents($root . '/app/core/authz.php'), 'license_denial_message($perm)'));
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require $root . '/lang/' . $l . '.php';
    check("read-only message present in $l", ($L['license_readonly_denied'] ?? '') !== '');
}

// ---------------------------------------------------------------- LIC-03: POD in read-only, only for loaded shipments
check('shipments.pod is not a read-only write permission (on purpose)', !str_contains((string)($m[0] ?? ''), "'shipments.pod'") && src_has($licenseSrc, 'recording a proof of delivery (shipments.pod, and the receiver\'s page) also'));
$pod = (string)src_function((string)file_get_contents($root . '/app/core/pod.php'), 'pod_record');
check('a POD is accepted only for a loaded shipment without a POD', src_has($pod, "if (to_str(\$s['loading_status']) !== 'Loaded') {") && src_has($pod, "t('pod_err_answered')"));

// ---------------------------------------------------------------- LIC-05: short licences are not "expiring" from day one
foreach (['FN_LICENSE_TRIAL_DAYS', 'FN_LICENSE_TRIAL_USERS', 'FN_LICENSE_WARN_DAYS', 'FN_LICENSE_GRACE_DAYS'] as $c) {
    if (preg_match('/const ' . $c . ' = \d+;/', $licenseSrc, $cm) && !defined($c)) {
        eval($cm[0]);
    }
}
if (!function_exists('to_str')) {
    function to_str(mixed $v): string
    {
        return is_scalar($v) ? (string)$v : '';
    }
    function to_arr(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }
    function to_int(mixed $v): int
    {
        return is_numeric($v) ? (int)$v : 0;
    }
}
eval((string)src_function($licenseSrc, 'license_compute_state'));
$lic14 = ['plan' => 'cmr', 'modules' => [], 'users' => 10, 'issued' => '2027-01-01', 'until' => '2027-01-15'];
check('14-day licence on day 1 is "licensed", not "expiring"', license_compute_state($lic14, 0, 0, '2027-01-01')['status'] === 'licensed');
check('14-day licence warns in its last 3 days', license_compute_state($lic14, 0, 0, '2027-01-12')['status'] === 'expiring' && license_compute_state($lic14, 0, 0, '2027-01-11')['status'] === 'licensed');
$lic365 = ['plan' => 'cmr', 'modules' => [], 'users' => 10, 'issued' => '2027-01-01', 'until' => '2028-01-01'];
check('a one-year licence still warns 30 days before the end', license_compute_state($lic365, 0, 0, '2027-12-02')['status'] === 'expiring' && license_compute_state($lic365, 0, 0, '2027-12-01')['status'] === 'licensed');

// ---------------------------------------------------------------- INP-01 (#55), LOG-04 (#57), R-01 (#50)
$files = (string)src_function((string)file_get_contents($root . '/app/core/shipment_files.php'), 'shipment_file_commit');
check('#55 files are refused for an empty, unknown or cancelled shipment, inside the locked commit', src_has($files, "if (\$sh === '' || \$status === false || to_str(\$status) === 'Cancelled') {") && src_pos($files, 'SELECT cmr_status FROM shipments WHERE sh=?') < src_pos($files, 'INSERT INTO shipment_files'));
$al = (string)src_function($authSrc, 'attempt_login');
check('#57 failed sign-ins are counted and stored under login_attempt_key()', src_has($al, '$attemptKey = login_attempt_key($login);') && src_has($al, 'login_attempt_record($ip, $attemptKey, false);') && !src_has($al, 'login_attempt_record($ip, $login, false);'));
check('#57 an unknown sign-in name is stored as a keyed hash, never as typed', src_has((string)src_function($authSrc, 'login_attempt_key'), "hash_hmac('sha256', \$login,"));
check('#57 the Users page shows "Not a user login (hidden)" for those rows', src_has((string)file_get_contents($root . '/app/views/users.php'), "str_starts_with(to_str(\$attempt['login']), '?')") && src_has($authSrc, "const FN_LOGIN_ATTEMPT_UNKNOWN_PREFIX = '?';"));
$restoreSrc = (string)file_get_contents($root . '/app/core/restore.php');
check('#50 files already present with the same content are counted', substr_count((string)src_function($restoreSrc, 'restore_files'), "\$r['skipped_identical']++;") === 2 && src_has((string)file_get_contents($root . '/bin/fncontrol-restore.php'), "'skipped_identical' => \$f['skipped_identical']"));

// ---------------------------------------------------------------- LIC-06 registration switch
$regSrc = (string)file_get_contents($root . '/app/core/license_register.php');
if (!function_exists('config_value')) {
    function config_value(string $section, string $key): mixed
    {
        $c = $GLOBALS['CONFIG'] ?? null;
        return is_array($c) && is_array($c[$section] ?? null) ? ($c[$section][$key] ?? null) : null;
    }
}
eval((string)src_function($regSrc, 'license_register_enabled'));
$GLOBALS['CONFIG'] = ['app' => []];
check('LIC-06 registration is on without a "license" section', license_register_enabled());
$GLOBALS['CONFIG'] = ['license' => ['register' => false]];
check('LIC-06 license.register false switches it off', !license_register_enabled());
$GLOBALS['CONFIG'] = ['license' => ['register' => 'false']];
check('LIC-06 only the boolean false switches it off', license_register_enabled());
$chk = (string)src_function($regSrc, 'license_register_check');
check('LIC-06 nothing is sent when switched off (checked before any request)', src_has($chk, "if (!license_register_enabled()) {\n            return 'disabled';") && src_pos($chk, 'license_register_enabled()') < src_pos($chk, 'license_online_post('));
check('LIC-06 page requests skip it too', src_has((string)src_function($regSrc, 'license_register_maybe'), '!license_register_enabled()'));
$view = (string)file_get_contents($root . '/app/views/license.php');
check('LIC-06 the Licence page says registration is off and hides "Register now"', src_has($view, '$regOn = license_register_enabled();') && src_has($view, "t('license_register_disabled_help')"));
check('LIC-06 the "Register now" result knows "disabled"', src_has((string)file_get_contents($root . '/app/actions/license.php'), "'licensed', 'disabled', 'error'"));
check('LIC-06 config.sample.php documents the switch', src_has((string)file_get_contents($root . '/config.sample.php'), "// 'license' => ['register' => false],"));
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require $root . '/lang/' . $l . '.php';
    check("LIC-06 texts in {$l}", isset($L['license_register_status_disabled'], $L['license_register_disabled_help'], $L['license_register_result_disabled'], $L['install_err_license_register']));
}

fn_harness_finish('v2131_license_message');
