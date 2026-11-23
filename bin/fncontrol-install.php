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
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }

$root = dirname(__DIR__);
$opts = getopt('', ['check', 'yes', 'demo', 'lang:', 'db-host:', 'db-port:', 'db-name:', 'db-user:', 'db-pass:', 'base-url:',
    'timezone:', 'admin-login:', 'admin-name:', 'admin-email:', 'help']) ?: [];

$lang = (string)($opts['lang'] ?? 'en');
if (!in_array($lang, ['en', 'pt', 'nl'], true)) $lang = 'en';
$T = require $root . '/lang/' . $lang . '.php';
$_SESSION = [];
foreach (['db', 'helpers', 'references', 'customer_verification', 'customer_quality', 'auth', 'totp', 'pdf', 'shipments', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install'] as $f) {
    require $root . '/app/core/' . $f . '.php';
}

$out = static function (string $s = ''): void { fwrite(STDOUT, $s . PHP_EOL); };
$err = static function (string $s): void { fwrite(STDERR, $s . PHP_EOL); };
$fail = static function (string $s) use ($err): never { $err('✗ ' . $s); exit(1); };

if (isset($opts['help'])) {
    $out(t('install_help'));
    exit(0);
}
if (isset($opts['db-pass'])) $fail(t('install_err_pass_option'));
// never as root: files created by root cannot be read by the website (no override option on purpose).
// Without posix_geteuid() the user cannot be confirmed, so the installer refuses instead of guessing.
if (!function_exists('posix_geteuid')) $fail(t('install_err_posix'));
if (posix_geteuid() === 0) $fail(t('install_err_root'));

$out('fnControl ' . install_app_version() . ' — ' . t('install_title'));
$out(str_repeat('─', 60));

// 1) checks that need no database
$checks = install_preflight($root);
foreach ($checks as $c) $out(($c['ok'] ? '✓ ' : '✗ ') . t('install_check_' . $c['key']) . ($c['detail'] !== '' ? '  (' . $c['detail'] . ')' : ''));
if (!install_preflight_ok($checks)) $fail(t('install_err_checks'));

$interactive = !isset($opts['yes']);
$readLine = static function (string $prompt): string {
    if (function_exists('readline')) { $l = readline($prompt); return $l === false ? '' : (string)$l; }
    fwrite(STDOUT, $prompt); $l = fgets(STDIN); return $l === false ? '' : rtrim($l, "\r\n");
};
$ask = static function (string $key, string $default = '') use ($interactive, $readLine): string {
    if (!$interactive) return $default;
    $line = trim($readLine(t($key) . ($default !== '' ? ' [' . $default . ']' : '') . ': '));
    return $line === '' ? $default : $line;
};
$askHidden = static function (string $key) use ($out): string {
    $env = getenv('FNCONTROL_DB_PASS');
    if (is_string($env) && $env !== '') return $env;
    fwrite(STDOUT, t($key) . ': ');
    $tty = stream_isatty(STDIN);
    if ($tty) @shell_exec('stty -echo 2>/dev/null');
    $line = fgets(STDIN);
    if ($tty) { @shell_exec('stty echo 2>/dev/null'); $out(); }
    return $line === false ? '' : rtrim($line, "\r\n");
};

// 2) answers
$in = [
    'db_host' => $ask('install_q_db_host', (string)($opts['db-host'] ?? '127.0.0.1')),
    'db_port' => $ask('install_q_db_port', (string)($opts['db-port'] ?? '3306')),
    'db_name' => $ask('install_q_db_name', (string)($opts['db-name'] ?? '')),
    'db_user' => $ask('install_q_db_user', (string)($opts['db-user'] ?? '')),
    'base_url' => $ask('install_q_base_url', (string)($opts['base-url'] ?? '')),
    'timezone' => $ask('install_q_timezone', (string)($opts['timezone'] ?? 'Europe/Amsterdam')),
    'lang' => $lang,
    'admin_login' => strtolower($ask('install_q_admin_login', (string)($opts['admin-login'] ?? ''))),
    'admin_name' => $ask('install_q_admin_name', (string)($opts['admin-name'] ?? '')),
    'admin_email' => $ask('install_q_admin_email', (string)($opts['admin-email'] ?? '')),
];
$errors = install_validate($in);
if ($errors) { foreach ($errors as $e) $err('✗ ' . t($e)); exit(1); }
$dbPass = $askHidden('install_q_db_pass');
if ($dbPass === '') $fail(t('install_err_db_pass'));

// 3) database reachable and EMPTY (before anything is written)
$GLOBALS['CONFIG'] = ['db' => ['host' => $in['db_host'], 'port' => (int)$in['db_port'], 'name' => $in['db_name'], 'user' => $in['db_user'], 'pass' => $dbPass, 'charset' => 'utf8mb4'],
    'app' => ['timezone' => $in['timezone'], 'base_url' => rtrim($in['base_url'], '/')]];
date_default_timezone_set($in['timezone']);
// Refuses before any database work when the site is already configured (the header promises this).
$configExists = file_exists($root . '/config.php') || is_link($root . '/config.php');
if ($configExists) $fail(t('install_err_config_exists'));
$tables = [];
$serverVersion = '';
try {
    $tables = install_existing_tables(db());
    $serverVersion = (string)db()->query('SELECT VERSION()')->fetchColumn();
} catch (Throwable $e) {
    $fail(t('install_err_db_connect') . ' ' . $e->getMessage());
}
$out('✓ ' . t('install_check_db_connect'));
$versionError = install_mariadb_error($serverVersion);
if ($versionError !== null) $fail(t($versionError, ['version' => $serverVersion]));
$out('✓ ' . t('install_check_db_version', ['version' => $serverVersion]));
// Tables without config.php: a stopped earlier install or another system's database. Never dropped automatically.
if (install_is_partial($tables, $configExists)) $fail(t('install_err_db_partial', ['db' => $in['db_name'], 'count' => (string)count($tables)]));
if ($tables !== []) $fail(t('install_err_db_not_empty') . ' (' . count($tables) . ')');
$out('✓ ' . t('install_check_db_empty'));

if (isset($opts['check'])) { $out(); $out(t('install_check_only_done')); exit(0); }

$demo = isset($opts['demo']);
$out();
$out(t('install_summary', ['url' => $in['base_url'], 'db' => $in['db_name'], 'admin' => $in['admin_login']]) . ($demo ? ' · ' . t('install_demo_on') : ''));
if ($interactive) {
    $confirm = strtolower(trim($readLine(t('install_q_confirm') . ' [y/N]: ')));
    if (!in_array($confirm, ['y', 'yes', 's', 'sim', 'j', 'ja'], true)) $fail(t('install_cancelled'));
}

// 4) install (config.php is written only at the very end)
try {
    $result = install_run($root, $in, static function (string $key) use ($out): void { $out('… ' . t($key)); }, $demo);
    install_write_config($root, install_config_php($in, $dbPass, bin2hex(random_bytes(32))));
} catch (Throwable $e) {
    $err('✗ ' . t('install_err_failed') . ' ' . $e->getMessage());
    $err(t('install_err_cleanup', ['db' => $in['db_name']]));
    exit(1);
}

// 5) self-check and summary
$ok = true;
foreach (install_verify($root, $result['admin_id']) as $c) { $ok = $ok && $c['ok']; $out(($c['ok'] ? '✓ ' : '✗ ') . t('install_' . $c['key']) . ($c['detail'] !== '' ? '  (' . $c['detail'] . ')' : '')); }
$out(str_repeat('─', 60));
$out(t($ok ? 'install_done' : 'install_done_warnings'));
$out(t('install_done_url', ['url' => rtrim($in['base_url'], '/') . '/login.php']));
$out(t('install_done_login', ['login' => $in['admin_login']]));
$out(t('install_done_password', ['password' => $result['admin_password']]));
$out(t('install_done_password_once'));
$out();
$out(t('install_done_cron'));
$out('  17 3 * * * php ' . $root . '/bin/fncontrol-housekeeping.php');
$out();
$out(t('install_done_backup_key', ['path' => $root . '/storage/secrets/totp.key']));
exit($ok ? 0 : 2);
