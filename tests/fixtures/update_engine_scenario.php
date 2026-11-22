<?php

declare(strict_types=1);

/*
 * UE-2026-11 — child process for tests/v170_update_engine_hardening_test.php. NOT a test on its own: the runner only
 * executes tests/*.php, this folder is only linted.
 *
 * Usage: php update_engine_scenario.php <temporary root> <operation>
 * Runs the REAL functions of a byte-for-byte copy of app/core/system_updates.php placed in <temporary root>/app/core.
 * Only functions that live in OTHER files are replaced here (t, current_user, require_perm, add_history,
 * app_relative_path_text, db, migration_table_ready, migration_files, migration_backup, run_pending_migrations).
 * db() is a disposable SQLite file next to the root (users + schema_migrations); no real database is touched.
 * The scenario options are read from <temporary root>/../scenario.json. Prints one JSON line with the outcome.
 */

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "usage: update_engine_scenario.php <root> <operation>\n");
    exit(2);
}

$root = (string)$argv[1];
$op = (string)$argv[2];
$tmpBase = realpath(sys_get_temp_dir());
$realRoot = realpath($root);
if ($tmpBase === false || $realRoot === false || !str_starts_with($realRoot, $tmpBase . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "refusing: root is not inside the temporary directory\n");
    exit(3);
}
$GLOBALS['UE_ROOT'] = $realRoot;
$GLOBALS['UE_OPT'] = json_decode((string)file_get_contents($realRoot . '/../scenario.json'), true) ?: [];
$GLOBALS['UE_CALLS'] = ['migration_backup' => 0, 'run_pending_migrations' => 0];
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

/** No author key in this fixture: signature checks are covered by tests/v140pl6_update_signing_test.php. */
function product_update_public_keys(): array
{
    return [];
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . $GLOBALS['UE_ROOT'] . '/../test.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    return $pdo;
}

function migration_table_ready(): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(120) PRIMARY KEY, applied_at TEXT, checksum CHAR(64))');
}

/** @return list<string> */
function migration_files(): array
{
    return array_map(static fn (string $f): string => $GLOBALS['UE_ROOT'] . '/sql/migrations/' . $f, (array)($GLOBALS['UE_OPT']['migration_files'] ?? []));
}

function migration_backup(): string
{
    $GLOBALS['UE_CALLS']['migration_backup']++;
    $mode = (string)($GLOBALS['UE_OPT']['dump'] ?? 'valid');
    $dir = $GLOBALS['UE_ROOT'] . '/storage/backups';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $path = $dir . '/cmr-before-migrations-UE.sql.gz';
    $gz = gzencode(str_repeat("-- Table shipments\nCREATE TABLE `shipments` (`sh` varchar(20));\nINSERT INTO `shipments` (`sh`) VALUES ('SH1');\n", 40));
    if ($mode === 'corrupt') {
        $gz = substr($gz, 0, (int)(strlen($gz) / 2));
    } elseif ($mode === 'empty') {
        $gz = '';
    } elseif ($mode === 'no_tables') {
        $gz = gzencode("-- no table\n");
    } elseif ($mode === 'garbage') {
        $gz = str_repeat('not gzip ', 100);
    }
    file_put_contents($path, $gz);
    if (($GLOBALS['UE_OPT']['block_state_in'] ?? '') === 'backup') {
        // UE-2026-11 round 2: from now on the run state cannot be written (a folder where its temporary file goes),
        // so the next phase write ("deploy") fails for real.
        mkdir($GLOBALS['UE_ROOT'] . '/storage/updates/run-state.json.tmp');
    }
    if (($GLOBALS['UE_OPT']['block_in'] ?? '') === 'backup') {
        file_put_contents($GLOBALS['UE_ROOT'] . '/../blocked', 'backup');
        sleep(60); // the parent kills this process now (interrupted update during the backup phase)
    }
    return basename($path);
}

/** @return list<string> */
function run_pending_migrations(): array
{
    $GLOBALS['UE_CALLS']['run_pending_migrations']++;
    if (($GLOBALS['UE_OPT']['block_in'] ?? '') === 'migrations') {
        // half of the migrations are recorded, then the process is killed by the parent
        migration_table_ready();
        db()->prepare('INSERT INTO schema_migrations(version,checksum) VALUES(?,?)')->execute(['024_first.sql', str_repeat('a', 64)]);
        file_put_contents($GLOBALS['UE_ROOT'] . '/../blocked', 'migrations');
        sleep(60);
    }
    if (($GLOBALS['UE_OPT']['block_state_in'] ?? '') === 'migrations') {
        mkdir($GLOBALS['UE_ROOT'] . '/storage/updates/run-state.json.tmp'); // "migration_failed" cannot be recorded
    }
    if (!empty($GLOBALS['UE_OPT']['migration_fail'])) {
        throw new RuntimeException('simulated migration failure');
    }
    migration_table_ready();
    $ran = (array)($GLOBALS['UE_OPT']['migrations_result'] ?? []);
    foreach ($ran as $v) {
        db()->prepare('INSERT INTO schema_migrations(version,checksum) VALUES(?,?)')->execute([$v, str_repeat('b', 64)]);
    }
    return array_values($ran);
}

require $realRoot . '/app/core/system_updates.php';
if (realpath(update_root()) !== $realRoot) {
    fwrite(STDERR, "refusing: update_root() does not point at the temporary root\n");
    exit(3);
}

$result = ['exception' => null, 'value' => null];
$password = (string)($GLOBALS['UE_OPT']['password'] ?? 'Admin12345');
try {
    switch ($op) {
        case 'apply':
            $manifest = json_decode((string)file_get_contents($realRoot . '/../manifest.json'), true);
            update_apply($realRoot . '/../package.zip', $manifest);
            break;
        case 'recover':
            $result['value'] = update_recover_latest($password);
            break;
        case 'exit':
            update_exit_maintenance($password);
            break;
        case 'revert':
            update_rollback_latest($password, false);
            break;
        case 'revert_ack':
            update_rollback_latest($password, true);
            break;
        case 'blockers':
            $result['value'] = update_maintenance_exit_blockers();
            break;
        case 'interrupted':
            $result['value'] = update_interrupted_state();
            break;
        case 'history_many':
            for ($i = 0; $i < 150; $i++) {
                update_history_add('started', '1.6.0', '1.6.1', 'entry ' . $i, '20261122-000000-' . sprintf('%08x', $i));
            }
            break;
        case 'unit_safe_path':
            $result['value'] = [
                'public/install/index.php' => update_safe_path('public/install/index.php'),
                'public/install' => update_safe_path('public/install'),
                'public/installer.php' => update_safe_path('public/installer.php'),
                'app/install/x.php' => update_safe_path('app/install/x.php'),
                'storage/x' => update_safe_path('storage/x'),
                'app/core/x.php' => update_safe_path('app/core/x.php'),
            ];
            break;
        case 'unit_verify_deleted':
            // update_verify_deployed() must fail when a path the package deletes still exists.
            $ctx = new UpdateApplyContext($realRoot, '1.6.0', '1.6.1', '20261122-000000-00000000', '', '', '', "1.6.0\n");
            file_put_contents($realRoot . '/still-here.txt', 'x');
            update_verify_deployed($ctx, ['files' => [], 'delete' => ['still-here.txt']]);
            break;
        case 'unit_flag_manual':
            $result['value'] = [update_flag_is_manual('manual maintenance 2026'), update_flag_is_manual('manual'), update_flag_is_manual('{"from":"1.6.0"}'), update_flag_is_manual(' {"rollback_incomplete":"x"}')];
            break;
        case 'validate_set':
            // update_manifest() on every crafted package in <base>/zips (invalid packages must be refused).
            $out = [];
            foreach (glob($realRoot . '/../zips/*.zip') ?: [] as $zipFile) {
                try {
                    update_manifest($zipFile);
                    $out[basename($zipFile, '.zip')] = 'ok';
                } catch (Throwable $e) {
                    $out[basename($zipFile, '.zip')] = $e->getMessage();
                }
            }
            $result['value'] = $out;
            break;
        case 'unit_conclude_incomplete':
            // UE-2026-11 round 2: an unverified rollback whose "rollback_incomplete" state cannot be written. The run
            // state must keep the phase it had ("rollback"), the maintenance flag must stay and the history must say
            // rollback_incomplete. The parent prepared run-state.json (phase rollback) and blocked its temporary file.
            $st = json_decode((string)file_get_contents(update_run_state_path()), true);
            $base = $st;
            unset($base['phase']);
            $flag = update_storage('maintenance.flag');
            $result['value'] = update_rollback_conclude(['verified' => false, 'summary' => 'Rollback incomplete: simulated', 'report_path' => null], (string)$st['from'], (string)$st['to'], (string)$st['update_id'], $flag, 'simulated unverified rollback', ['state' => $base, 'previous_flag' => null, 'previous_state' => null]);
            break;
        case 'unit_verify_dump':
            $result['value'] = update_verify_db_backup(migration_backup());
            break;
        default:
            throw new LogicException('unknown operation ' . $op);
    }
} catch (Throwable $e) {
    $result['exception'] = ['class' => get_class($e), 'message' => $e->getMessage()];
}
$result['calls'] = $GLOBALS['UE_CALLS'];
echo json_encode($result) . "\n";
exit(0);
