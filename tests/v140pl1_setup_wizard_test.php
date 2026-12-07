<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.0-pl1: first-access wizard (admins of a NEW installation only) and the installation's own time zone.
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
$read = fn (string $p) => (string)file_get_contents("$root/$p");
$auth = $read('app/core/auth.php');
$view = $read('app/views/setup.php');
$index = $read('public/index.php');
$boot = $read('app/core/bootstrap.php');
check('admins of a new installation are sent to the wizard', src_has($auth, "(\$u['role']??'')==='admin' && setting('setup_wizard_pending','0')==='1'"));
check('existing installations never see it (default 0)', src_has($auth, "setting('setup_wizard_pending','0')") && !str_contains($read('sql/schema.sql'), 'setup_wizard_pending'));
check('password change and 2FA come before the wizard', src_pos($auth, 'must_change_pw') < src_pos($auth, 'setup_wizard_pending') && src_pos($auth, 'admin_2fa_enrollment_required($u)') < src_pos($auth, 'setup_wizard_pending'));
check('wizard does not trap the password, session and page setup pages', src_has($auth, "['setup','password','keepalive','session-status','update-database','page-setup']"));
// TST-01: checked by request in tests/front_controller_behaviour_test.php (setup is a registered page route)
check('wizard needs admin.settings', src_has($view, "require_perm('admin.settings')"));
check('steps: sender (box 1), place of issue (box 21), label printer', src_has($view, "save_setting('sender_name', \$name)") && src_has($view, "save_setting('place_city', \$city)") && src_has($view, "app_url('page-setup', ['tab' => 'label'])"));
check('finish and skip both close the wizard and are recorded', src_count($view, '$finish(') >= 2 && src_has($view, "save_setting('setup_wizard_pending', '0')") && src_has($view, "add_history(null, 'Setup wizard '"));
check('every POST is CSRF-checked', src_has($view, "csrf_check();"));
check('changes recorded in history', src_count($view, "add_history(null, 'Settings changed'") === 2);
check('prefix validated as 1-4 letters', src_has($view, "preg_match('/^[A-Z]{1,4}\$/', \$prefix)"));
check('time zone from config (Amsterdam when missing or invalid)', src_has($boot, "\$tz=(string)(\$GLOBALS['CONFIG']['app']['timezone']??'Europe/Amsterdam');") && src_has($boot, "in_array(\$tz,timezone_identifiers_list(),true)?\$tz:'Europe/Amsterdam'") && !str_contains($boot, "date_default_timezone_set('Europe/Amsterdam');"));
check('wizard CSS present', src_has($read('public/assets/app.css'), '/* 1.4.0-pl1: first-access wizard */'));
exit($fail ? 1 : 0);
