<?php

declare(strict_types=1);

/*
 * UE-2026-11 — child process for tests/v170_update_engine_mariadb_test.php. NOT a test on its own.
 *
 * Usage: php update_engine_mariadb_scenario.php <temporary root> <operation> [package dir]
 * Loads byte-for-byte copies of the REAL app/core/db.php, sql_statements.php, migrations.php and system_updates.php
 * from <temporary root>/app/core and runs them against a DISPOSABLE MariaDB server started by the parent on 127.0.0.1
 * (connection data in <temporary root>/../db.json). Only t, current_user, require_perm, add_history and
 * app_relative_path_text are stubbed. Prints one JSON line.
 */

if (PHP_SAPI !== 'cli' || $argc < 3) {
    fwrite(STDERR, "usage: update_engine_mariadb_scenario.php <root> <operation> [package dir]\n");
    exit(2);
}
$root = (string)$argv[1];
$op = (string)$argv[2];
$pkg = (string)($argv[3] ?? '');
$tmpBase = realpath(sys_get_temp_dir());
$realRoot = realpath($root);
if ($tmpBase === false || $realRoot === false || !str_starts_with($realRoot, $tmpBase . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "refusing: root is not inside the temporary directory\n");
    exit(3);
}
$GLOBALS['CONFIG'] = ['db' => json_decode((string)file_get_contents($realRoot . '/../db.json'), true)];
if (($GLOBALS['CONFIG']['db']['host'] ?? '') !== '127.0.0.1' || !str_starts_with((string)($GLOBALS['CONFIG']['db']['name'] ?? ''), 'fnctrl_ue_test_')) {
    fwrite(STDERR, "refusing: not the disposable test database\n");
    exit(3);
}
set_error_handler(static fn (): bool => true);

function t(string $key, array $vars = []): string
{
    return $key . ($vars === [] ? '' : json_encode($vars));
}
function current_user(): ?array
{
    return ['id' => 1, 'login' => 'admin', 'role' => 'admin'];
}
function require_perm(string $perm): array
{
    return current_user();
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null): string
{
    return '';
}
function app_relative_path_text(string $value): string
{
    return $value;
}

require $realRoot . '/app/core/db.php';
require $realRoot . '/app/core/sql_statements.php';
require $realRoot . '/app/core/migrations.php';
require $realRoot . '/app/core/system_updates.php';

$result = ['exception' => null, 'value' => null];
try {
    switch ($op) {
        case 'migrate':
            $result['value'] = run_pending_migrations();
            break;
        case 'apply':
            $manifest = json_decode((string)file_get_contents($pkg . '/manifest.json'), true);
            update_apply($pkg . '/package.zip', $manifest);
            break;
        case 'exit':
            update_exit_maintenance('Admin12345');
            break;
        case 'revert_ack':
            update_rollback_latest('Admin12345', true);
            break;
        case 'blockers':
            $result['value'] = update_maintenance_exit_blockers();
            break;
        default:
            throw new LogicException('unknown operation ' . $op);
    }
} catch (Throwable $e) {
    $result['exception'] = ['class' => get_class($e), 'message' => $e->getMessage()];
}
echo json_encode($result) . "\n";
exit(0);
