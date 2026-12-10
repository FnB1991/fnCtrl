<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.2.3: fixes from the 2.2.2 functional audit (bugs 1-7, design D1/D2/D6) and phase 1 of the 2.2.2 security review
 * (F-01, F-02, F-03, F-06, F-11, F-13). Code only: no migration, no new permission.
 *
 * Part 1 runs the real helpers (user_error_message, format_weight_compact, shipment_plate_normalize,
 * history_detail_text) and the real auth.php permission/2FA helpers against SQLite.
 * Part 2 is static wiring for the view-level changes (requests, CSS, routes) that need a web server to execute.
 * SQLite only: nothing here is MariaDB or a real HTTP request.
 */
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
$read = static fn (string $p): string => (string)src_file($root . '/' . $p);
if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP v223_audit_security (pdo_sqlite not available)\n";
    exit(0);
}

// ---- Part 1: real code ---------------------------------------------------------------------------------
ini_set('error_log', sys_get_temp_dir() . '/fn-v223-test-error.log'); // user_error_message() logs; keep the test output clean
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT, description TEXT)');
$pdo->exec('CREATE TABLE role_permissions(role_key TEXT, perm TEXT, allowed INTEGER, PRIMARY KEY(role_key,perm))');
$pdo->exec('CREATE TABLE user_permissions(user_id INTEGER, perm TEXT, allowed INTEGER, PRIMARY KEY(user_id,perm))');
$GLOBALS['pdo'] = $pdo;
function db(): PDO
{
    return $GLOBALS['pdo'];
}
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/history_text.php';
require $root . '/app/core/planned_transport.php';
require $root . '/app/core/auth.php';
$GLOBALS['CONFIG'] = ['app' => []];

// F-06
$generic = user_error_message(new PDOException("SQLSTATE[23000]: Duplicate entry 'x' for key 'uniq_users_login'"));
check('F-06: a PDOException is replaced by the generic message with a reference', str_starts_with($generic, 'Something went wrong.') && !str_contains($generic, 'SQLSTATE') && preg_match('/reference: [0-9a-f]{12}\.$/', $generic) === 1);
check('F-06: a domain RuntimeException keeps its own (translated) message', user_error_message(new RuntimeException(t('admin_role_admin_only'))) === t('admin_role_admin_only'));
check('F-06 (2.3.0): an InvalidArgumentException is a programming check, so it is generic too', str_starts_with(user_error_message(new InvalidArgumentException('Bad value')), 'Something went wrong.'));
check('F-06: an Error (TypeError) is generic', str_starts_with(user_error_message(new TypeError('Argument #1 must be of type string')), 'Something went wrong.'));

// D6
check('D6: weight KPI "3,645 kg" in English', format_weight_compact('3645.00') === '3,645 kg');
check('D6: weight KPI keeps real decimals', format_weight_compact('1250.50') === '1,250.5 kg' && format_weight_compact('12.25') === '12.25 kg');

// bug 7
check('bug 7: actual truck plate is trimmed, spaces collapsed, upper-cased', shipment_plate_normalize("  ab-123  c ") === 'AB-123 C');
check('bug 7: planned plates use the same normalisation', shipment_planned_transport(['planned_truck_plate' => ' xy-12 ', 'planned_trailer_plate' => 'or-9'])['planned_truck_plate'] === 'XY-12');

// bug 6
check('bug 6: "Customer reused" is shown in the UI language (new English entry)', history_detail_text(['details' => 'Existing customer reused (#5)']) === 'Existing customer reused (#5)');
check('bug 6: older Portuguese entries are translated as well', history_detail_text(['details' => 'cliente existente reutilizado (#7)']) === 'Existing customer reused (#7)');

// F-01
$pdo->exec("INSERT INTO role_permissions VALUES ('custom-a','admin.updates',1),('custom-a','shipments.view',1),('custom-b','shipments.view',1),('custom-b','admin.users',0)");
check('F-01: a role carrying admin.updates grants an admin permission', role_grants_admin_permission('custom-a'));
check('F-01: Operator / Viewer / a plain custom role grant none', !role_grants_admin_permission('operator') && !role_grants_admin_permission('viewer') && !role_grants_admin_permission('custom-b'));
check('F-01: the Admin role always grants them', role_grants_admin_permission('admin'));
$pdo->exec("INSERT INTO user_permissions VALUES (11,'admin.database',1),(12,'admin.updates',0)");
check('F-01: a user with a per-user admin.database exception holds an admin permission', user_holds_admin_permission(['id' => 11, 'role' => 'operator']));
check('F-01: a per-user denial removes the role\'s admin permission', !user_holds_admin_permission(['id' => 12, 'role' => 'custom-a']));
check('F-01: a user of an admin-carrying role holds one', user_holds_admin_permission(['id' => 13, 'role' => 'custom-a']));
check('F-01: a plain Operator holds none', !user_holds_admin_permission(['id' => 14, 'role' => 'operator']));

// F-03
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'] = false;
$pdo->exec("INSERT INTO settings(setting_key,setting_value) VALUES('admin_2fa_required','1')");
check('F-03: required 2FA with unreadable keys refuses the admin sign-in', admin_2fa_fail_closed_refusal());
$GLOBALS['CONFIG']['app']['admin_2fa_fail_open'] = true;
check('F-03: only the config.php opt-out lets it through', !admin_2fa_fail_closed_refusal());
$GLOBALS['CONFIG']['app'] = [];
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'] = true;
check('F-03: with readable keys nothing is refused', !admin_2fa_fail_closed_refusal());

// ---- Part 2: static wiring -----------------------------------------------------------------------------
$auth = $read('app/core/auth.php');
check('bug 1: must_change_pw exempts session-status, keepalive and csrf-token', src_has($auth, '!in_array(to_str($_GET[\'p\']??\'\'),[\'password\',\'keepalive\',\'session-status\',\'csrf-token\'],true)) { flash(\'warn\',t(\'temporary_password_change\'))'));
$history = $read('app/views/history.php');
check('bug 2 (2.3.0): the History view no longer defines its own value formatter', !str_contains($history, 'function history_mask_value('));
check('bug 2: history_value_text() formats cmr_date / planned_pickup_date as dd-mm-yyyy', (bool)preg_match("/function history_value_text\(string \\\$key.*?'cmr_date', 'planned_pickup_date'.*?date\('d-m-Y'/s", $read('app/core/history_text.php')));
$render = $read('app/core/render.php');
$index = $read('public/index.php');
check('bug 3: sidebar entry and breadcrumb use admin_settings_entry_route()', src_count($render, 'admin_settings_entry_route()') >= 2 && src_has($render, "\$p==='settings'?admin_settings_entry_route():\$p"));
// TST-01: checked by request in tests/front_controller_behaviour_test.php (General Settings without admin.settings goes to the first allowed tab)
$inline = [];
foreach (array_merge(glob($root . '/app/views/*.php') ?: [], glob($root . '/app/views/partials/*.php') ?: [], [$root . '/app/core/render.php']) as $f) {
    $code = (string)preg_replace('#/\*.*?\*/|<!--.*?-->#s', '', (string)src_file($f));
    if (preg_match('/\sstyle="/', $code)) {
        $inline[] = basename($f);
    }
}
check('bug 4: no view renders an inline style="..." attribute (CSP style-src has no unsafe-inline)' . ($inline ? ': ' . implode(', ', $inline) : ''), $inline === []);
$css = $read('public/assets/app.css');
$light = substr($css, 0, (int)src_pos($css, '/* 1.7.0 DM-2 dark theme: BEGIN.'));
check('bug 4: the replacement classes exist in app.css', src_has($light, '.report-filter-actions{') && src_has($light, '.report-save-filter{') && src_has($light, '.report-filter-delete{') && src_has($light, '.loading-refresh-actions{'));
$reports = $read('app/views/reports.php');
check('bug 5: both Analytics tables use the compact table without the 900px minimum', src_count($reports, 'class="grid report-compact-table"') === 3 /* 2.3.0: + lead time */ && src_has($light, '.grid.report-compact-table{min-width:0'));
check('bug 6: new "Customer reused" entries are stored in English', src_has($read('app/core/shipments.php'), "'Existing customer reused (#'.\$customerId.')'") && !str_contains($read('app/core/shipments.php'), 'cliente existente'));
check('bug 7: mark_loaded() stores the normalised plate', src_has($read('app/core/shipments.php'), '$truckPlate=shipment_plate_normalize(to_str($d[\'truck_plate\']??\'\'));'));
check('D1: the empty batch bar takes no space and the bar floats out of the flow', src_has($light, '.loading-batch-bar.is-empty{display:none}') && src_has($light, '.loading-batch-bar{position:fixed;') && !str_contains($light, '.loading-batch-bar.is-empty{visibility:hidden}'));
check('D2: from 1280px the Outbound table sizes columns to content; SH/quantity/pickup on one line, CRNs unbreakable', src_has($light, "@media(min-width:1280px){\n #loading-table{table-layout:auto}") && src_has($light, '@media(min-width:900px) and (max-width:1279px){') && src_has($light, '#loading-table .loading-crn{white-space:nowrap}') && src_has($light, '#loading-table .loading-carrier-name{white-space:normal;'));
check('D2: server and auto-refresh rows render one span per CRN', src_has($read('app/views/loading.php'), '<span class="loading-crn">') && src_has($read('public/assets/app.js'), "s.className='loading-crn'"));
$detail = $read('app/views/detail.php');
check('D6: detail KPI row has its gap, status pills and the compact weight', src_has($detail, 'class="cards detail-kpis"') && src_count($detail, 'detail-kpi-pill') === 3 && src_has($detail, "format_weight_compact(\$s['gross_kg'])") && src_has($light, '.cards.detail-kpis{margin-bottom:16px}'));
$users = $read('app/views/users.php');
check('F-01: add and role change go through user_role_assign_guard()', src_count($users, 'user_role_assign_guard($me,') === 2);
check('F-01: user_target_guard() refuses other users holding admin.* to a non-admin', src_has($users, "user_holds_admin_permission(\$target))throw new RuntimeException(t('admin_user_admin_perm_only'))"));
$password = $read('app/views/password.php');
check('F-02: own password change rotates the session and revokes the others', src_has($password, 'session_rotate_after_password_change(to_int($u[\'id\']))') && (bool)preg_match("/function session_rotate_after_password_change.*?DELETE FROM user_sessions WHERE user_id=\?.*?session_regenerate_id\(true\).*?user_session_register\(/s", $auth));
check('F-03: attempt_login() refuses an admin when 2FA keys are unavailable, before the success is recorded', (bool)preg_match('/'.src_code_regex('admin_2fa_fail_closed_refusal()){').'.*?'.src_code_regex('return t(\'admin_2fa_unavailable_login\');}').'\s*'.src_code_regex('login_attempt_record($ip,$login,true);').'/s', $auth));
$settings = $read('app/views/settings.php');
check('F-03: the 2FA policy change needs the Admin role and password, checked before anything is saved', (bool)preg_match('/'.src_code_regex('csrf_check();try{').'.*?'.src_code_regex('$new2fa=($u[\'role\']??\'\')===\'admin\'').'.*?'.src_code_regex('password_verify(to_str($_POST[\'admin_2fa_confirm_password\']').'.*?'.src_code_regex('if(isset($_POST[\'remove_system_logo\']))').'/s', $settings));
$views = '';
foreach (['detail', 'reports', 'settings', 'customers-review', 'password', 'references', 'setup', 'users', 'new', 'customers', 'carriers', 'page-setup', 'shipments'] as $v) {
    $views .= $read("app/views/$v.php");
}
check('F-06: no user-facing flash or JSON error echoes a raw exception message', !preg_match("/flash\('error',\\\$e->getMessage\(\)\)|'(?:error|message)'=>\\\$e->getMessage\(\)|\\\$partialError=\\\$e->getMessage\(\)/", $views . $index));
$image = $read('public/image.php');
check('F-11: image.php sends nosniff', src_has($image, "header('X-Content-Type-Options: nosniff');"));
check('F-11: upload_setting_replace() deletes only a previous file inside storage/uploads', (bool)preg_match('/function upload_setting_replace.*?str_starts_with\(\$old, \'storage\/uploads\/\'\).*?basename\(\$old\) !== substr\(\$old, 16\).*?@unlink/s', $read('app/core/helpers.php')));
check('F-11: logo / background uploads replace through upload_setting_replace()', src_has($settings, "upload_setting_replace(\$settingKey,") && src_has($read('app/views/page-setup.php'), 'upload_setting_replace($key,'));
$updates = $read('app/core/system_updates.php');
check('F-13: the manifest size is checked before it is decompressed', (bool)preg_match("/statName\('manifest.json'\).*?1048576.*?getFromName\('manifest.json'\)/s", $updates));
check('2.2.3 added no migration (028 is the 2.2.2 one; 029 belongs to 2.3.0)', is_file($root . '/sql/migrations/028_assign_responsible_permissions.sql') && count(glob($root . '/sql/migrations/029_*.sql') ?: []) <= 1 && (glob($root . '/sql/migrations/03[0-9]_*.sql') ?: []) === array_merge(glob($root . '/sql/migrations/030_email_and_api.sql') ?: [], glob($root . '/sql/migrations/031_print_templates_pod.sql') ?: [], glob($root . '/sql/migrations/032_scan_events_group_scope.sql') ?: [])); // 030 belongs to 2.8.0, 031 to 2.9.0, 032 to 2.11.3
check('VERSION is 2.2.3 or later', version_compare(trim($read('VERSION')), '2.2.3', '>='));

echo $fail === 0 ? "v223 audit/security: all checks passed\n" : "v223 audit/security: $fail check(s) FAILED\n";
exit($fail === 0 ? 0 : 1);
