<?php
declare(strict_types=1);
/*
 * fnCtrl installer panel: site probe. Runs AS THE SITE USER inside one fnCtrl installation and prints one JSON object.
 * It is sent by fnctrl-server.php through standard input, so it works on any fnCtrl 2.x installation without being
 * part of it:
 *   sudo -u <site-user> -H php -- <site-root> check|migrate < site-probe.php
 *
 *   check    database migrations, licence, settings the panel shows, 2FA key. Changes nothing.
 *   migrate  takes the application's own database backup, then applies pending migrations (same code as the
 *            Update database page).
 * It never prints passwords, keys or licence text.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$args = array_slice($argv ?? [], 1);
if (($args[0] ?? '') === '--') array_shift($args);
$root = rtrim((string)($args[0] ?? ''), '/');
$action = (string)($args[1] ?? 'check');
$out = static function (array $o): never { echo json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n"; exit(($o['ok'] ?? false) ? 0 : 1); };
if ($root === '' || !is_file($root . '/VERSION') || !is_file($root . '/app/core/bootstrap.php')) $out(['ok' => false, 'error' => 'not an fnCtrl installation']);
if (!is_file($root . '/config.php')) $out(['ok' => false, 'error' => 'config.php missing (not installed)', 'installed' => false]);
chdir($root);
ini_set('display_errors', '0');
try {
    require $root . '/app/core/bootstrap.php';
    require_once $root . '/app/core/migrations.php';
} catch (Throwable $e) {
    $out(['ok' => false, 'error' => 'the application could not start: ' . $e->getMessage()]);
}

$pending = static function (): array {
    $files = array_map('basename', migration_files());
    migration_table_ready();
    $done = array_map('strval', db()->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
    return ['total' => count($files), 'applied' => count(array_intersect($files, $done)), 'pending' => array_values(array_diff($files, $done))];
};

try {
    if ($action === 'migrate') {
        $before = $pending();
        if ($before['pending'] === []) $out(['ok' => true, 'applied' => [], 'backup' => '']);
        $backup = migration_backup('before-migrations', 'cli');
        $ran = run_pending_migrations();
        $out(['ok' => true, 'applied' => array_values($ran), 'backup' => basename((string)$backup)]);
    }
    if ($action !== 'check') $out(['ok' => false, 'error' => 'unknown action']);

    $m = $pending();
    $lic = function_exists('license_state') ? license_state() : [];
    $key = $root . '/storage/secrets/totp.key';
    $backups = glob($root . '/storage/backups/*') ?: [];
    $newest = 0; foreach ($backups as $b) if (is_file($b)) $newest = max($newest, (int)filemtime($b));
    $out(['ok' => true, 'installed' => true, 'version' => trim((string)file_get_contents($root . '/VERSION')),
        'migrations' => $m,
        'license' => ['status' => (string)($lic['status'] ?? 'unknown'), 'licensed' => (bool)($lic['licensed'] ?? false), 'until' => (string)($lic['until'] ?? ''),
            'max_users' => is_int($lic['max_users'] ?? null) && $lic['max_users'] < PHP_INT_MAX ? $lic['max_users'] : null, 'days_left' => (int)($lic['days_left'] ?? 0),
            'install_code' => (string)($lic['install_code'] ?? ''), 'active_users' => function_exists('license_active_users') ? license_active_users(db()) : null],
        'totp_key' => ['exists' => is_file($key) && !is_link($key), 'mode' => is_file($key) ? sprintf('%04o', fileperms($key) & 0777) : ''],
        'cron' => ['license_check_at' => (int)setting('license_online_cron_at', '0'), 'backup_at' => (int)setting('backup_scheduled_at', '0')],
        'newest_backup_at' => $newest, 'base_url' => (string)($GLOBALS['CONFIG']['app']['base_url'] ?? '')]);
} catch (Throwable $e) {
    $out(['ok' => false, 'error' => $e->getMessage()]);
}
