<?php

declare(strict_types=1);

/*
 * v1.6.1 (Entrega 1B) — child process for tests/v161_update_apply_regression_test.php. NOT a test on its own: the runner
 * only executes tests/*.php, this folder is only linted.
 *
 * Usage: php update_apply_scenario.php <temporary root> <scenario>
 * Runs the REAL update_apply() from a byte-for-byte copy of app/core/system_updates.php placed in <temporary root>/app/core
 * (update_root() is dirname(__DIR__, 2) of that copy). Only functions that live in OTHER files are replaced here:
 * t, current_user, add_history, app_relative_path_text, migration_backup and run_pending_migrations. No database is used.
 * Prints one JSON line with the outcome; the parent checks the files.
 */

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "usage: update_apply_scenario.php <root> <scenario>\n");
    exit(2);
}

$root = (string)$argv[1];
$scenario = (string)$argv[2];
$tmpBase = realpath(sys_get_temp_dir());
$realRoot = realpath($root);
if ($tmpBase === false || $realRoot === false || !str_starts_with($realRoot, $tmpBase . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "refusing: root is not inside the temporary directory\n");
    exit(3);
}

$GLOBALS['UA_CALLS'] = ['migration_backup' => 0, 'run_pending_migrations' => 0];
$GLOBALS['UA_WARNINGS'] = [];
set_error_handler(static function (int $no, string $message): bool {
    $GLOBALS['UA_WARNINGS'][] = $message;
    return true;
});

function t(string $key, array $vars = []): string
{
    return $key . ($vars === [] ? '' : json_encode($vars));
}

function current_user(): ?array
{
    return null;
}

function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null): string
{
    return '';
}

function app_relative_path_text(string $value): string
{
    return $value;
}

function migration_backup(): string
{
    $GLOBALS['UA_CALLS']['migration_backup']++;
    $scenario = $GLOBALS['UA_SCENARIO'];
    if ($scenario === 'dbbackup_fail') {
        throw new RuntimeException('simulated database dump failure');
    }
    // 1C.1: path collisions that make a later write or mkdir fail for real. migration_backup() runs right after the
    // backup/staging folders are created and before the file backup, so it is the place to prepare them.
    $updates = $GLOBALS['UA_ROOT'] . '/storage/updates';
    $backupDir = (glob($updates . '/backup/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];
    $stageDir = (glob($updates . '/staging/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];
    if ($scenario === 'backup_mkdir_fail') {
        file_put_contents($backupDir . '/app', 'a file where the backup needs a folder');
    } elseif ($scenario === 'backup_notes_fail') {
        mkdir($backupDir . '/DATABASE_BACKUP.txt');
    } elseif ($scenario === 'stage_mkdir_fail') {
        file_put_contents($stageDir . '/app', 'a file where staging needs a folder');
    } elseif ($scenario === 'version_write_fail') {
        mkdir($GLOBALS['UA_ROOT'] . '/VERSION.tmp');
    }
    // UE-2026-11: update_apply() now verifies the dump (complete gzip stream with at least one table section), so the
    // stub writes a real one. dbbackup_corrupt cuts the gzip stream short; dbbackup_empty writes an empty file;
    // dbbackup_no_tables writes a valid gzip stream without any table section.
    $dir = $GLOBALS['UA_ROOT'] . '/storage/backups';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $path = $dir . '/cmr-before-migrations-TEST.sql.gz';
    $gz = gzencode(str_repeat("-- Table shipments\nCREATE TABLE `shipments` (`sh` varchar(20));\nINSERT INTO `shipments` (`sh`) VALUES ('SH1');\n", 50));
    if ($scenario === 'dbbackup_corrupt') {
        $gz = substr($gz, 0, (int)(strlen($gz) / 2));
    } elseif ($scenario === 'dbbackup_empty') {
        $gz = '';
    } elseif ($scenario === 'dbbackup_no_tables') {
        $gz = gzencode("-- nothing\n");
    }
    file_put_contents($path, $gz);
    return $path;
}

/** @return list<string> */
function run_pending_migrations(): array
{
    $GLOBALS['UA_CALLS']['run_pending_migrations']++;
    if ($GLOBALS['UA_SCENARIO'] === 'migration_fail') {
        throw new RuntimeException('simulated migration failure');
    }
    if ($GLOBALS['UA_SCENARIO'] === 'finalize_history_fail') {
        // UE-2026-11: "started" must be recordable (otherwise the update stops before any change, see
        // history_start_fail), so the history file is replaced by a folder only now, after the boundary.
        $h = $GLOBALS['UA_ROOT'] . '/storage/updates/history/updates.json';
        @unlink($h);
        mkdir($h);
    }
    if ($GLOBALS['UA_SCENARIO'] === 'tamper_after_migration') {
        // 1C.3a: a deployed file changes AFTER the boundary (during the migrations). Files are never restored then.
        file_put_contents($GLOBALS['UA_ROOT'] . '/app/a.php', 'tampered');
    }
    return ['20261121_test_migration'];
}

// 1C.3a review: opcache_reset() is an external (extension) function. These scenarios run the child with "php -n"
// (OPcache not loaded), so it can be replaced to return false / throw / return true.
if (!function_exists('opcache_reset') && in_array($scenario, ['opcache_false', 'opcache_throws', 'opcache_true'], true)) {
    function opcache_reset(): bool
    {
        if ($GLOBALS['UA_SCENARIO'] === 'opcache_throws') {
            throw new RuntimeException('simulated OPcache failure');
        }
        return $GLOBALS['UA_SCENARIO'] === 'opcache_true';
    }
}

$GLOBALS['UA_ROOT'] = $realRoot;
$GLOBALS['UA_SCENARIO'] = $scenario;
require $realRoot . '/app/core/system_updates.php';

if ($scenario === 'unit_backup_copy_verified') {
    // 1C.1: the copy check itself. A copy whose hash differs from the original must be refused and removed.
    $src = $realRoot . '/app/a.php';
    $okDst = $realRoot . '/../unit/ok/a.php';
    $badDst = $realRoot . '/../unit/bad/a.php';
    $correct = true;
    try {
        update_backup_copy_verified($src, $okDst, 'app/a.php', (string)hash_file('sha256', $src));
    } catch (Throwable $e) {
        $correct = false;
    }
    $wrong = null;
    try {
        update_backup_copy_verified($src, $badDst, 'app/a.php', str_repeat('0', 64));
    } catch (Throwable $e) {
        $wrong = $e->getMessage();
    }
    echo json_encode([
        'correct_accepted' => $correct && is_file($okDst) && hash_file('sha256', $okDst) === hash_file('sha256', $src),
        'wrong_message' => $wrong,
        'bad_copy_left' => file_exists($badDst),
        'original' => file_get_contents($src),
    ]) . "\n";
    exit(0);
}

if (realpath(update_root()) !== $realRoot) {
    fwrite(STDERR, "refusing: update_root() does not point at the temporary root\n");
    exit(3);
}

$manifest = json_decode((string)file_get_contents($realRoot . '/../manifest.json'), true);
$zipPath = $scenario === 'zip_reopen_fail' ? $realRoot . '/../missing.zip' : $realRoot . '/../package.zip';

$streamsBefore = count(get_resources('stream'));
$exception = null;
try {
    update_apply($zipPath, $manifest);
} catch (Throwable $e) {
    $exception = [
        'class' => get_class($e),
        'message' => $e->getMessage(),
        'previous' => $e->getPrevious() === null ? null : get_class($e->getPrevious()),
    ];
}
$streamsAfter = count(get_resources('stream'));

// Lock state after the call: a separate open file description must be able to take it at once.
$probe = fopen(update_lock_path(), 'c');
$lockFree = $probe !== false && flock($probe, LOCK_EX | LOCK_NB);
if ($probe !== false) {
    if ($lockFree) {
        flock($probe, LOCK_UN);
    }
    fclose($probe);
}

echo json_encode([
    'exception' => $exception,
    'calls' => $GLOBALS['UA_CALLS'],
    'warnings' => $GLOBALS['UA_WARNINGS'],
    'last_backup' => $GLOBALS['LAST_UPDATE_BACKUP'] ?? null,
    'streams_before' => $streamsBefore,
    'streams_after' => $streamsAfter,
    'lock_free_after' => $lockFree,
    'opcache_loaded' => extension_loaded('Zend OPcache'),
]) . "\n";
exit(0);
