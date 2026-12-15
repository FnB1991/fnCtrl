<?php

declare(strict_types=1);
/*
 * fnControl installer (v1.4.0-pl1). Command line only: nothing is reachable on the web until it has finished.
 *
 * Run AS THE SITE USER (never as root), from the site folder:
 *   sudo -u <site-user> -H php bin/fncontrol-install.php                 # asks everything
 *   sudo -u <site-user> -H php bin/fncontrol-install.php --check         # only the checks, installs nothing
 *   ... --lang=pt --db-name=x --db-user=y --base-url=https://... --admin-login=z --admin-name="Name" --yes [--demo]
 *
 * The database password is NEVER accepted as an option (it would be visible in the shell history and in the process
 * list). It is typed without echo, or read from the environment variable FNCONTROL_DB_PASS (for scripts).
 * Refuses to run over an existing installation (config.php present) or over a database that has tables.
 *
 * --answers=<file> reads every answer, including the database and admin passwords, from a JSON
 * file that only the site user can read (0600). The file is deleted as soon as it is read. --json prints one JSON
 * object per line (steps, checks, result) for the installer panel instead of text. A password chosen in the panel is
 * never printed; only a generated temporary password is shown, once.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}

$root = dirname(__DIR__);
$opts = getopt('', ['check', 'yes', 'demo', 'lang:', 'db-host:', 'db-port:', 'db-name:', 'db-user:', 'db-pass:', 'base-url:',
    'timezone:', 'admin-login:', 'admin-name:', 'admin-email:', 'answers:', 'json', 'help']) ?: [];
// getopt() gives an array when an option is repeated (the last one wins) and false for a flag without a value
$option = static function (string $name, string $default = '') use ($opts): string {
    $v = $opts[$name] ?? null;
    if (is_array($v)) {
        $v = end($v);
    }
    return is_string($v) ? $v : $default;
};

$lang = $option('lang', 'en');
if (!in_array($lang, ['en', 'pt', 'nl'], true)) {
    $lang = 'en';
}
$T = require $root . '/lang/' . $lang . '.php';
$_SESSION = [];
foreach (['db', 'helpers', 'references', 'customer_verification', 'customer_quality', 'auth', 'totp', 'pdf', 'shipments', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install'] as $f) {
    require $root . '/app/core/' . $f . '.php';
}

$json = isset($opts['json']);
$emit = static function (array $event) use ($json): void {
    if ($json) {
        fwrite(STDOUT, json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    }
};
$out = static function (string $s = '') use ($json): void {
    if (!$json) {
        fwrite(STDOUT, $s . PHP_EOL);
    }
};
$err = static function (string $s) use ($json, $emit): void {
    if ($json) {
        $emit(['event' => 'error', 'message' => $s]);
    } else {
        fwrite(STDERR, $s . PHP_EOL);
    }
};
$fail = static function (string $s) use ($err): never {
    $err('✗ ' . $s);
    exit(1);
};

if (isset($opts['help'])) {
    $out(t('install_help'));
    exit(0);
}
if (isset($opts['db-pass'])) {
    $fail(t('install_err_pass_option'));
}
// never as root: files created by root cannot be read by the website (no override option on purpose).
// Without posix_geteuid() the user cannot be confirmed, so the installer refuses instead of guessing.
if (!function_exists('posix_geteuid')) {
    $fail(t('install_err_posix'));
}
if (posix_geteuid() === 0) {
    if (isset($opts['answers']) && is_file($option('answers')) && !is_link($option('answers'))) {
        @unlink($option('answers'));
    } $fail(t('install_err_root'));
}

// answers file (read and deleted before anything else happens)
$answers = null;
if (isset($opts['answers'])) {
    try {
        $answers = install_read_answers($option('answers'));
    } catch (Throwable $e) {
        $fail($e->getMessage());
    }
    $lang = in_array($answers['in']['lang'], ['en', 'pt', 'nl'], true) ? $answers['in']['lang'] : 'en';
    $T = require $root . '/lang/' . $lang . '.php';
    $GLOBALS['T'] = $T;
}

$out('fnControl ' . install_app_version() . ' — ' . t('install_title'));
$emit(['event' => 'start', 'version' => install_app_version()]);
$out(str_repeat('─', 60));

// 1) checks that need no database
$checks = install_preflight($root);
foreach ($checks as $c) {
    $out(($c['ok'] ? '✓ ' : '✗ ') . t('install_check_' . $c['key']) . ($c['detail'] !== '' ? '  (' . $c['detail'] . ')' : ''));
    $emit(['event' => 'check', 'key' => $c['key'], 'ok' => $c['ok'], 'text' => t('install_check_' . $c['key']), 'detail' => $c['detail']]);
}
if (!install_preflight_ok($checks)) {
    $fail(t('install_err_checks'));
}

$interactive = !isset($opts['yes']) && $answers === null && !$json;
$readLine = static function (string $prompt): string {
    if (function_exists('readline')) {
        $l = readline($prompt);
        return $l === false ? '' : (string)$l;
    }
    fwrite(STDOUT, $prompt);
    $l = fgets(STDIN);
    return $l === false ? '' : rtrim($l, "\r\n");
};
$ask = static function (string $key, string $default = '') use ($interactive, $readLine): string {
    if (!$interactive) {
        return $default;
    }
    $line = trim($readLine(t($key) . ($default !== '' ? ' [' . $default . ']' : '') . ': '));
    return $line === '' ? $default : $line;
};
$askHidden = static function (string $key) use ($out): string {
    $env = getenv('FNCONTROL_DB_PASS');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    fwrite(STDOUT, t($key) . ': ');
    $tty = stream_isatty(STDIN);
    if ($tty) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($tty) {
        @shell_exec('stty echo 2>/dev/null');
        $out();
    }
    return $line === false ? '' : rtrim($line, "\r\n");
};

// 2) answers
$in = $answers !== null ? $answers['in'] : [
    'db_host' => $ask('install_q_db_host', $option('db-host', '127.0.0.1')),
    'db_port' => $ask('install_q_db_port', $option('db-port', '3306')),
    'db_name' => $ask('install_q_db_name', $option('db-name', '')),
    'db_user' => $ask('install_q_db_user', $option('db-user', '')),
    'base_url' => $ask('install_q_base_url', $option('base-url', '')),
    'timezone' => $ask('install_q_timezone', $option('timezone', 'Europe/Amsterdam')),
    'lang' => $lang,
    'admin_login' => strtolower($ask('install_q_admin_login', $option('admin-login', ''))),
    'admin_name' => $ask('install_q_admin_name', $option('admin-name', '')),
    'admin_email' => $ask('install_q_admin_email', $option('admin-email', '')),
];
$errors = install_validate($in);
if ($errors) {
    foreach ($errors as $e) {
        $err('✗ ' . t($e));
    } exit(1);
}
$dbPass = $answers !== null ? $answers['db_pass'] : $askHidden('install_q_db_pass');
if ($dbPass === '') {
    $fail(t('install_err_db_pass'));
}

// 3) database reachable and EMPTY (before anything is written)
$GLOBALS['CONFIG'] = ['db' => ['host' => $in['db_host'], 'port' => to_int($in['db_port']), 'name' => $in['db_name'], 'user' => $in['db_user'], 'pass' => $dbPass, 'charset' => 'utf8mb4'],
    'app' => ['timezone' => $in['timezone'], 'base_url' => rtrim(to_str($in['base_url']), '/')]];
date_default_timezone_set(to_str($in['timezone']));
$tables = [];
try {
    $tables = install_existing_tables(db());
} catch (Throwable $e) {
    $fail(t('install_err_db_connect') . ' ' . $e->getMessage());
}
$out('✓ ' . t('install_check_db_connect'));
$emit(['event' => 'check', 'key' => 'db_connect', 'ok' => true, 'text' => t('install_check_db_connect'), 'detail' => '']);
if ($tables !== []) {
    $fail(t('install_err_db_not_empty') . ' (' . count($tables) . ')');
}
$out('✓ ' . t('install_check_db_empty'));
$emit(['event' => 'check', 'key' => 'db_empty', 'ok' => true, 'text' => t('install_check_db_empty'), 'detail' => '']);

if (isset($opts['check'])) {
    $out();
    $out(t('install_check_only_done'));
    $emit(['event' => 'result', 'ok' => true, 'check_only' => true]);
    exit(0);
}

$demo = $answers !== null ? $answers['demo'] : isset($opts['demo']);
$out();
$out(t('install_summary', ['url' => $in['base_url'], 'db' => $in['db_name'], 'admin' => $in['admin_login']]) . ($demo ? ' · ' . t('install_demo_on') : ''));
if ($interactive) {
    $confirm = strtolower(trim($readLine(t('install_q_confirm') . ' [y/N]: ')));
    if (!in_array($confirm, ['y', 'yes', 's', 'sim', 'j', 'ja'], true)) {
        $fail(t('install_cancelled'));
    }
}

// 4) install (config.php is written only at the very end)
try {
    $result = install_run($root, $in, static function (string $key) use ($out, $emit): void {
        $out('… ' . t($key));
        $emit(['event' => 'step', 'key' => $key, 'text' => t($key)]);
    }, $demo);
    install_write_config($root, install_config_php($in, $dbPass, bin2hex(random_bytes(32))));
    $emit(['event' => 'step', 'key' => 'install_step_config', 'text' => t('install_step_config')]);
} catch (Throwable $e) {
    $err('✗ ' . t('install_err_failed') . ' ' . $e->getMessage());
    $err(t('install_err_cleanup', ['db' => $in['db_name']]));
    exit(1);
}

// 4b) licence from the answers file. A licence that does not fit is reported, never fatal: the installation
// is complete and starts in the trial, and the licence can be pasted on the Licence page afterwards.
$licenseResult = ['given' => false, 'ok' => false, 'error' => ''];
if ($answers !== null && $answers['license_text'] !== '') {
    $licenseResult['given'] = true;
    $emit(['event' => 'step', 'key' => 'install_step_license', 'text' => t('install_step_license')]);
    $out('… ' . t('install_step_license'));
    try {
        $GLOBALS['CONFIG'] = array_replace_recursive(to_arr($GLOBALS['CONFIG']), ['app' => ['base_url' => rtrim(to_str($in['base_url']), '/')]]);
        $licErr = license_install($answers['license_text']);
    } catch (Throwable $e) {
        $licErr = 'license_err_format';
    }
    $licenseResult['ok'] = $licErr === '';
    $licenseResult['error'] = $licErr === '' ? '' : t($licErr);
    $out(($licErr === '' ? '✓ ' : '✗ ') . ($licErr === '' ? t('install_license_ok') : t('install_license_failed') . ' ' . t($licErr)));
}

// 4b2) 2.14.0: hosted installations e-mail the administrator a link to choose a password (72 hours) instead of a
// temporary password. Never fatal: when the e-mail cannot be sent the temporary password is shown as before.
$inviteSent = false;
if (!empty($in['admin_send_invite'])) {
    $emit(['event' => 'step', 'key' => 'install_step_invite', 'text' => t('install_step_invite')]);
    $out('… ' . t('install_step_invite'));
    try {
        require_once $root . '/app/core/mailer.php';
        require_once $root . '/app/core/password_links.php';
        $GLOBALS['CONFIG'] = array_replace_recursive(to_arr($GLOBALS['CONFIG']), ['app' => ['base_url' => rtrim(to_str($in['base_url']), '/')]], to_arr($in['platform'] ?? []));
        unset($GLOBALS['_settings_cache']);
        $inviteSent = password_invite_send(to_int($result['admin_id']));
    } catch (Throwable $e) {
        $inviteSent = false;
        $err('! ' . t('install_invite_failed') . ' ' . $e->getMessage());
    }
    $out(($inviteSent ? '✓ ' : '! ') . t($inviteSent ? 'install_invite_ok' : 'install_invite_failed'));
    if ($inviteSent) {
        // the administrator chooses a password from the e-mail: the temporary one is never shown
        $result['admin_password'] = '';
    }
}

// 4c) 2.11.2 (MON-01): the integrity baseline of the installed files. Before 2.11.2 only an update wrote it, so the
// Integrity page of a new installation said "No integrity baseline found" until the first update. Never fatal: the
// installation is complete; a problem is reported as a warning and the next update writes the baseline again.
$baselineProblems = [];
try {
    $baselineProblems = update_integrity_baseline(install_app_version());
} catch (Throwable $e) {
    $baselineProblems = [$e->getMessage()];
}
$out(($baselineProblems === [] ? '✓ ' : '! ') . t($baselineProblems === [] ? 'install_integrity_baseline_ok' : 'install_integrity_baseline_failed') . ($baselineProblems === [] ? '' : '  (' . implode('; ', $baselineProblems) . ')'));

// 5) self-check and summary
$ok = true;
$checksOut = [];
foreach (install_verify($root, $result['admin_id'], $result['must_change']) as $c) {
    $ok = $ok && $c['ok'];
    $checksOut[] = ['key' => $c['key'], 'ok' => $c['ok'], 'text' => t('install_' . $c['key'])];
    $out(($c['ok'] ? '✓ ' : '✗ ') . t('install_' . $c['key']) . ($c['detail'] !== '' ? '  (' . $c['detail'] . ')' : ''));
}
if ($json) {
    $installCode = '';
    try {
        $installCode = license_install_code();
    } catch (Throwable $e) {
    }
    $emit(['event' => 'result', 'ok' => $ok, 'version' => install_app_version(), 'login_url' => rtrim(to_str($in['base_url']), '/') . '/login.php',
        'admin_login' => $in['admin_login'], 'admin_password' => $result['admin_password'], 'must_change_password' => $result['must_change'],
        'admin_invite_sent' => $inviteSent, 'hosted' => is_array($in['platform'] ?? null) && isset($in['platform']['hosted']),
        'install_code' => $installCode, 'license' => $licenseResult, 'migrations' => count($result['migrations']), 'verify' => $checksOut,
        'setup_wizard' => setting('setup_wizard_pending', '1') === '1']);
    exit($ok ? 0 : 2);
}
$out(str_repeat('─', 60));
$out(t($ok ? 'install_done' : 'install_done_warnings'));
$out(t('install_done_url', ['url' => rtrim(to_str($in['base_url']), '/') . '/login.php']));
$out(t('install_done_login', ['login' => $in['admin_login']]));
if ($inviteSent) {
    $out(t('install_invite_ok'));
} elseif ($result['admin_password'] !== '') {
    $out(t('install_done_password', ['password' => $result['admin_password']]));
    $out(t('install_done_password_once'));
}
$out();
$out(t('install_done_cron'));
// 2.11.2: every scheduled job of release/production/INSTALL.md §7, not only housekeeping (the licence check is required)
$out('  * * * * * php ' . $root . '/bin/fncontrol-license-check.php >/dev/null 2>&1');
$out('  17 3 * * * php ' . $root . '/bin/fncontrol-housekeeping.php >/dev/null 2>&1');
$out(t('install_done_cron_optional'));
$out('  40 2 * * * php ' . $root . '/bin/fncontrol-backup.php >/dev/null 2>&1');
$out('  */5 * * * * php ' . $root . '/bin/fncontrol-housekeeping.php --webhooks >/dev/null 2>&1');
$out();
$out(t('install_done_backup_key', ['path' => $root . '/storage/secrets/totp.key']));
$out();
$out(t('install_done_registration'));
exit($ok ? 0 : 2);
