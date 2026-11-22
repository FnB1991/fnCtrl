<?php

declare(strict_types=1);

/*
 * v1.6.1 (Entrega 1C.2) — child process for tests/v161_update_rollback_test.php. NOT a test on its own.
 *
 * Usage: php update_rollback_scenario.php <temporary root> <auto|auto_twice|manual|cleanup|stale|history_encode>
 * Loads a byte-for-byte copy of app/core/system_updates.php from <temporary root>/app/core and calls the REAL
 * update_rollback_files() (with an UpdateApplyContext built from <root>/../context.json) or update_revert_latest_files().
 * Only functions from other files are stubbed (t, current_user, add_history, app_relative_path_text). No database.
 */

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "usage: update_rollback_scenario.php <root> <mode>\n");
    exit(2);
}

$tmpBase = realpath(sys_get_temp_dir());
$realRoot = realpath((string)$argv[1]);
$mode = (string)$argv[2];
if ($tmpBase === false || $realRoot === false || !str_starts_with($realRoot, $tmpBase . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, "refusing: root is not inside the temporary directory\n");
    exit(3);
}

$GLOBALS['UR_WARNINGS'] = [];
set_error_handler(static function (int $no, string $message): bool {
    $GLOBALS['UR_WARNINGS'][] = $message;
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

require $realRoot . '/app/core/system_updates.php';
if (realpath(update_root()) !== $realRoot) {
    fwrite(STDERR, "refusing: update_root() does not point at the temporary root\n");
    exit(3);
}

$result = ['exception' => null, 'threw' => false, 'report' => null];
try {
    if ($mode === 'auto' || $mode === 'auto_twice') {
        $c = json_decode((string)file_get_contents($realRoot . '/../context.json'), true);
        $runs = $mode === 'auto_twice' ? 2 : 1;
        for ($i = 0; $i < $runs; $i++) {
            $ctx = new UpdateApplyContext($realRoot, $c['from'], $c['to'], $c['update_id'], $c['backup'], $c['stage'], $c['maintenance'], $c['version_before']);
            $ctx->existing = $c['existing'];
            $ctx->created = array_fill_keys(array_keys($c['created']), true);
            $ctx->deployed = $c['deployed'];
            $ctx->deleted = $c['deleted'];
            update_rollback_files($ctx, new RuntimeException('original failure'));
        }
    } elseif ($mode === 'stale') {
        // Another process changes files AFTER the pre-check and BEFORE the operations: the real plan is computed, the
        // files are changed, then the real executor runs with that plan. It must touch neither file.
        $c = json_decode((string)file_get_contents($realRoot . '/../context.json'), true);
        $inv = ['update_id' => $c['update_id'], 'from' => $c['from'], 'to' => $c['to'], 'existing' => $c['existing'], 'created' => $c['created'],
            'deployed' => $c['deployed'], 'deleted' => $c['deleted'], 'version_before' => $c['version_before']];
        $plan = update_rollback_plan($realRoot, $c['backup'], $inv);
        file_put_contents($realRoot . '/app/a.php', 'changed concurrently');
        file_put_contents($realRoot . '/app/new/b.php', 'changed concurrently');
        $run = update_rollback_run('manual', $realRoot, $c['backup'], $c['stage'], $inv, null, $plan);
        $result['report'] = (string)$run['report_path'];
        $result['plan_problems'] = count($plan['problems']);
    } elseif ($mode === 'history_encode') {
        // Invalid UTF-8 makes json_encode() fail for real: the call must report failure and leave the file as it was.
        $result['report'] = update_history_add('failed', '1.6.0', '1.6.1', "bad bytes \xB1\x31", '20261121-100000-aaaaaaaa') ? 'true' : 'false';
    } elseif ($mode === 'cleanup') {
        $result['report'] = (string)update_cleanup_old_backups();
    } elseif ($mode === 'manual') {
        // UE-2026-11: these scenarios test the file restore itself; the schema acknowledgement is given (the refusal
        // without it is tested by mode manual_noack).
        $result['report'] = update_revert_latest_files(true);
    } elseif ($mode === 'manual_noack') {
        $result['report'] = update_revert_latest_files(false);
    }
} catch (Throwable $e) {
    // update_rollback_files() must never throw; for the manual revert an exception is the refusal/failure message.
    $result['threw'] = true;
    $result['exception'] = ['class' => get_class($e), 'message' => $e->getMessage()];
}
$result['warnings'] = $GLOBALS['UR_WARNINGS'];
echo json_encode($result) . "\n";
exit(0);
