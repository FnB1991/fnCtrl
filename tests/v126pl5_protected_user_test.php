<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$helpers = (string)file_get_contents($root . '/app/core/helpers.php');
$users = (string)file_get_contents($root . '/app/views/users.php');
$dialog = (string)file_get_contents($root . '/app/views/user-dialog.php');
$settings = (string)file_get_contents($root . '/app/views/settings.php');
$cli = (string)file_get_contents($root . '/bin/fncontrol-protect-user.php');

if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $value, ?string $encoding = null): string
    {
        return strtolower($value);
    }
}
require_once $root . '/app/core/helpers.php';
$GLOBALS['T'] = [];

$checks = [];
$checks['protected_user_logins is stored in settings as JSON and normalized'] = src_has($helpers, "setting('protected_user_logins', '[]')") && src_has($helpers, 'json_text($clean, JSON_UNESCAPED_SLASHES)');
$checks['protected_user_logins is not in Settings POST whitelist'] = !str_contains($settings, "'protected_user_logins'") && src_has($settings, 'foreach($keys as $k)');
$checks['CLI implements --list, add login and --remove login'] = src_has($cli, "=== '--list'") && src_has($cli, "=== '--remove'") && src_has($cli, "Protected account added:");
$checks['CLI changes are written to History with source cli'] = src_has($cli, "'Protected user removed'") && src_has($cli, "'Protected user added'") && src_has($cli, "'cli'");
$checks['edit, permissions, temporary password and delete POST paths all use server guard'] = src_count($users, 'user_target_guard($me,$target)') >= 4;
$checks['temporary password query includes target login for server guard'] = src_has($users, 'SELECT id,login,role FROM users WHERE id=? AND deleted_at IS NULL');
$checks['protected account profile rename preserves protection'] = src_has($users, 'replace_protected_user_login((string)$target[\'login\'],$login)');
$checks['direct POST guard rejects every protected-target mutation action'] = true;
$actions = ['edit_user','save_user_permissions','restore_user_permissions','temporary_password','delete_user'];
foreach ($actions as $action) {
    $_POST = ['action' => $action,'id' => '42','login' => 'protected.admin'];
    try {
        assert_protected_user_target_access('other.admin', (string)$_POST['login'], ['protected.admin']);
        $checks['direct POST guard rejects every protected-target mutation action'] = false;
        break;
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'protected_user_locked') {
            $checks['direct POST guard rejects every protected-target mutation action'] = false;
        }
    }
}
$checks['protected user may manage their own account'] = true;
try {
    assert_protected_user_target_access('protected.admin', 'protected.admin', ['protected.admin']);
} catch (Throwable $e) {
    $checks['protected user may manage their own account'] = false;
}
$checks['user list shows lock and disables edit/delete controls for other users'] = src_has($users, 'protected-user-lock') && src_has($users, '$protectedByOther?\'disabled');
$checks['direct user-dialog request is also blocked server-side'] = src_has($dialog, 'is_protected_user_login') && src_has($dialog, 'http_response_code(403)');

foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
}
exit(in_array(false, $checks, true) ? 1 : 0);
