<?php
declare(strict_types=1);
// v1.6.1: the migration runner must hold one named lock for the whole run and release it in a finally block,
// so two concurrent runs cannot apply the same DDL twice. Source contract: the runner needs a live MariaDB to execute.
$src = (string)file_get_contents(dirname(__DIR__) . '/app/core/migrations.php');
$checks = [
    "GET_LOCK('fncontrol_migrations', 0)" => 'runner takes the named migration lock without waiting',
    "RELEASE_LOCK('fncontrol_migrations')" => 'runner releases the named migration lock',
    'function run_pending_migrations_locked(' => 'the body is separated from the lock wrapper',
    'finally {' => 'lock release happens in a finally block',
];
foreach ($checks as $needle => $why) {
    if (!str_contains($src, $needle)) { throw new RuntimeException('FAIL: ' . $why . ' (missing: ' . $needle . ')'); }
}
$wrapper = strpos($src, 'function run_pending_migrations(): array');
$locked  = strpos($src, 'function run_pending_migrations_locked(PDO $pdo, string $sqlMode): array');
if ($wrapper === false || $locked === false || $locked < $wrapper) { throw new RuntimeException('FAIL: locked body must follow the wrapper'); }
echo "ok v161_migration_lock_contract\n";
