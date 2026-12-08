<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/*
 * v1.6.1 (Entrega 1C.2) — verifiable rollback: automatic rollback (update_rollback_files) and manual Revert
 * (update_revert_latest_files) on disposable installations with real files.
 *
 * Each scenario builds an installation in the system temporary directory in a known state ("partial": an update that
 * failed half-way, or "applied": a finished update), with a real backup folder and inventory.json, copies the REAL
 * app/core/system_updates.php into it (SHA-256 checked) and runs the rollback in a child process
 * (tests/fixtures/update_rollback_scenario.php). Failures are produced for real: chmod, a sticky folder owned by
 * another user (rename failure), path collisions, corrupted backup copies, changed files, a held lock.
 * As root, the child runs as "nobody" through runuser; scenarios that need it print SKIP otherwise (never PASS).
 *
 * Checked principles: nothing outside "created" is ever deleted; content that is neither the original nor the
 * deployed file is never overwritten; "rolled back" only with a written report and every operation verified;
 * incomplete recovery keeps maintenance on and keeps backup/staging; legacy backups are refused; retries are
 * idempotent. Limitation: no database is involved (migrations are not part of the rollback).
 *
 * Review round (1C.2): the Revert takes the lock before reading history/inventory (manual_lock_first); the inventory
 * must be consistent with itself, with the stored manifest.json, VERSION.before and the backup copies
 * (manual_inventory_*); a history entry that cannot be written prevents declaring the rollback done
 * (*_history_write_fail); every destructive operation re-checks the path first (stale: files changed by another
 * process between the pre-check and the operation); the cleanup keeps backups whose incomplete rollback is only
 * visible in a history/ fallback report or in the history (cleanup_fallback_and_history).
 *
 * Final review round (1C.2): update_history_add() returns false and leaves the file untouched when json_encode() fails
 * (history_encode_fail); the cleanup keeps a backup when the history exists but is unreadable or malformed
 * (cleanup_history_unreadable / _malformed / _bad_entries), while a missing history keeps the previous behaviour
 * (cleanup_history_missing).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
$source = $repo . '/app/core/system_updates.php';
$fixture = __DIR__ . '/fixtures/update_rollback_scenario.php';
$tmp = realpath(sys_get_temp_dir());
$failures = 0;
$skips = 0;
$created = [];
const UR_ID = '20261121-100000-aaaaaaaa';
const UR_ID2 = '20261121-110000-bbbbbbbb';

function ur_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    @chmod($dir, 0755);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        @chmod($f->getPathname(), $f->isDir() ? 0755 : 0644);
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

register_shutdown_function(static function () use (&$created): void {
    foreach ($created as $dir) {
        ur_rmtree($dir);
    }
});

function ur_check(string $scenario, string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        echo "FAIL [{$scenario}] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function ur_read(string $path): ?string
{
    clearstatcache(true, $path);
    return is_file($path) ? (string)@file_get_contents($path) : null;
}

function ur_t(string $key, array $vars = []): string
{
    return $key . ($vars === [] ? '' : json_encode($vars));
}

function ur_sha(string $content): string
{
    return hash('sha256', $content);
}

/** @return list<string> history statuses, oldest first */
function ur_history(string $root): array
{
    $rows = json_decode((string)ur_read($root . '/storage/updates/history/updates.json'), true);
    return is_array($rows) ? array_reverse(array_column($rows, 'status')) : [];
}

/** @return list<array<string,mixed>> */
function ur_reports(string $root): array
{
    $files = array_merge(glob($root . '/storage/updates/backup/*/rollback-report-*.json') ?: [], glob($root . '/storage/updates/history/rollback-report-*.json') ?: []);
    sort($files, SORT_STRING);
    return array_values(array_filter(array_map(static fn (string $f): mixed => json_decode((string)file_get_contents($f), true), $files), 'is_array'));
}

/** @return array<string,array{0:string,1:?string}> operation per path: [op, error] */
function ur_ops(array $report): array
{
    $out = [];
    foreach (array_merge($report['operations'] ?? [], $report['problems'] ?? []) as $o) {
        $out[$o['path']] = [$o['op'], $o['error'] ?? null];
    }
    return $out;
}

/** @return list<string> */
function ur_tmp_leftovers(string $root): array
{
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (str_ends_with($f->getFilename(), '.rollback.tmp') || str_ends_with($f->getFilename(), '.json.tmp')) {
            $out[] = $f->getPathname();
        }
    }
    return $out;
}

$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
$runuser = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
$dropToNobody = $isRoot && $runuser !== '';

$original = ['VERSION' => "1.6.0\n", 'app/a.php' => 'old a', 'public/index.php' => 'old index', 'old.txt' => 'to delete'];
$deployedContent = ['VERSION' => "1.6.1\n", 'app/a.php' => 'new a', 'app/new/b.php' => 'new b', 'public/index.php' => 'new index'];
$inventoryFor = static function (string $id) use ($original, $deployedContent): array {
    return [
        'format' => 1, 'created_at' => '2026-11-21T10:00:00+01:00', 'backup_complete' => true,
        'update_id' => $id, 'from' => '1.6.0', 'to' => '1.6.1',
        'existing' => array_map('ur_sha', $original),
        'created' => ['app/new/b.php' => ur_sha('new b')],
        'deployed' => array_map('ur_sha', $deployedContent),
        'deleted' => ['old.txt'],
        'version_before' => "1.6.0\n",
    ];
};

/*
 * name => [mode, state, needs]  (needs: '' | 'perm' (chmod enforced) | 'owner' (root needed to set another owner))
 */
$scenarios = [
    'auto_complete' => ['auto', 'partial', ''],
    'auto_repeat' => ['auto_twice', 'partial', ''],
    'auto_original_missing' => ['auto', 'partial', ''],
    'auto_copy_fail' => ['auto', 'partial', 'perm'],
    'auto_rename_fail' => ['auto', 'partial', 'owner'],
    'auto_hash_divergent' => ['auto', 'partial', ''],
    'auto_backup_copy_missing' => ['auto', 'partial', ''],
    'auto_created_blocked' => ['auto', 'partial', 'perm'],
    'auto_created_modified' => ['auto', 'partial', ''],
    'auto_version_fail' => ['auto', 'partial', ''],
    'auto_report_fail' => ['auto', 'partial', 'perm'],
    'manual_complete' => ['manual', 'applied', ''],
    'manual_multi_dirs' => ['manual', 'applied', ''],
    'manual_legacy_no_id' => ['manual', 'applied', ''],
    'manual_legacy_no_inventory' => ['manual', 'applied', ''],
    'manual_inventory_incomplete' => ['manual', 'applied', ''],
    'manual_state_changed' => ['manual', 'applied', ''],
    'manual_backup_corrupt' => ['manual', 'applied', ''],
    'manual_created_modified' => ['manual', 'applied', ''],
    'manual_migration_failed' => ['manual', 'applied', ''],
    'manual_already_reverted' => ['manual', 'applied', ''],
    'manual_lock_busy' => ['manual', 'applied', ''],
    'manual_incomplete_then_retry' => ['manual', 'applied', 'perm'],
    'cleanup_keeps_incomplete' => ['cleanup', 'applied', ''],
    'cleanup_fallback_and_history' => ['cleanup', 'applied', ''],
    'manual_lock_first' => ['manual', 'applied', ''],
    'manual_inventory_vs_manifest' => ['manual', 'applied', ''],
    'manual_inventory_conflict' => ['manual', 'applied', ''],
    'manual_inventory_created_sha' => ['manual', 'applied', ''],
    'manual_history_write_fail' => ['manual', 'applied', 'owner'],
    'auto_history_write_fail' => ['auto', 'partial', ''],
    'stale' => ['stale', 'partial', ''],
    'history_encode_fail' => ['history_encode', 'applied', ''],
    'cleanup_history_missing' => ['cleanup', 'applied', ''],
    'cleanup_history_malformed' => ['cleanup', 'applied', ''],
    'cleanup_history_bad_entries' => ['cleanup', 'applied', ''],
    'cleanup_history_unreadable' => ['cleanup', 'applied', 'perm'],
];

if ($tmp === false || str_starts_with($tmp . '/', $repo . '/')) {
    echo "FAIL temporary directory is missing or inside the project\n";
    exit(1);
}

foreach ($scenarios as $s => [$mode, $state, $needs]) {
    if ($needs === 'owner' && !$dropToNobody) {
        $skips++;
        echo "SKIP [{$s}] needs root with runuser to make a file owned by another user\n";
        continue;
    }
    if ($needs === 'perm' && $isRoot && !$dropToNobody) {
        $skips++;
        echo "SKIP [{$s}] running as root without runuser: permission failures cannot be produced\n";
        continue;
    }

    $base = $tmp . '/fnctrl-ur-' . bin2hex(random_bytes(6));
    $created[] = $base;
    $root = $base . '/root';
    $bk = $root . '/storage/updates/backup/1.6.1-' . UR_ID;
    $flag = $root . '/storage/updates/maintenance.flag';
    try {
        // ---- installation in the requested state
        $files = $state === 'applied'
            ? $deployedContent
            : ['VERSION' => "1.6.0\n", 'app/a.php' => 'new a', 'app/new/b.php' => 'new b', 'public/index.php' => 'old index', 'old.txt' => 'to delete'];
        $files['app/keep.php'] = 'keep';
        $files['app/stray.php'] = 'not in any inventory';
        foreach ($files as $rel => $content) {
            @mkdir(dirname($root . '/' . $rel), 0755, true);
            file_put_contents($root . '/' . $rel, $content);
        }
        foreach (['staging/1.6.1-' . UR_ID, 'history', 'incoming'] as $d) {
            mkdir($root . '/storage/updates/' . $d, 0750, true);
        }
        mkdir($root . '/app/core', 0755, true);
        copy($source, $root . '/app/core/system_updates.php');
        // 2.8.2: the updater reads mixed values through app/core/typed.php (PHPStan level 9)
        copy($repo . '/app/core/typed.php', $root . '/app/core/typed.php');
        copy($fixture, $base . '/update_rollback_scenario.php');
        ur_check($s, 'copied system_updates.php is byte-identical to the project file', hash_file('sha256', $source) === hash_file('sha256', $root . '/app/core/system_updates.php'));

        // ---- backup folder with verified copies and inventory
        foreach ($original as $rel => $content) {
            @mkdir(dirname($bk . '/' . $rel), 0750, true);
            file_put_contents($bk . '/' . $rel, $content);
        }
        file_put_contents($bk . '/VERSION.before', "1.6.0\n");
        $manifestFiles = [];
        foreach ($deployedContent as $rel => $content) {
            $manifestFiles[] = ['path' => $rel, 'sha256' => ur_sha($content)];
        }
        file_put_contents($bk . '/manifest.json', json_encode(['app' => 'fnControl', 'version' => '1.6.1', 'requires' => '1.6.0', 'files' => $manifestFiles, 'delete' => ['old.txt'], 'migrations' => []]));
        file_put_contents($bk . '/inventory.json', json_encode($inventoryFor(UR_ID)));

        // ---- history
        $history = [
            ['at' => '2026-11-21T10:00:05+01:00', 'status' => 'applied', 'from' => '1.6.0', 'to' => '1.6.1', 'user' => 'admin', 'detail' => 'Backup', 'update_id' => UR_ID],
            ['at' => '2026-11-21T10:00:00+01:00', 'status' => 'started', 'from' => '1.6.0', 'to' => '1.6.1', 'user' => 'admin', 'detail' => 'Package validated'],
        ];
        if (in_array($mode, ['auto', 'auto_twice', 'stale'], true)) {
            $history = [];
            file_put_contents($flag, '{"from":"1.6.0","to":"1.6.1"}');
        }

        // ---- scenario-specific changes
        switch ($s) {
            case 'auto_original_missing':
                unlink($root . '/app/a.php');
                break;
            case 'auto_hash_divergent':
            case 'manual_backup_corrupt':
                file_put_contents($bk . '/app/a.php', 'CORRUPT backup copy');
                break;
            case 'auto_backup_copy_missing':
                unlink($bk . '/app/a.php');
                break;
            case 'auto_created_modified':
            case 'manual_created_modified':
                file_put_contents($root . '/app/new/b.php', 'edited after the update');
                break;
            case 'auto_version_fail':
                file_put_contents($root . '/VERSION', "1.6.1\n");
                mkdir($root . '/VERSION.rollback.tmp');
                break;
            case 'manual_multi_dirs':
                $bk2 = $root . '/storage/updates/backup/1.6.1-' . UR_ID2;
                mkdir($bk2 . '/app', 0750, true);
                file_put_contents($bk2 . '/app/a.php', 'WRONG: copy of a later failed attempt');
                $inv2 = $inventoryFor(UR_ID2);
                $inv2['existing']['app/a.php'] = ur_sha('WRONG: copy of a later failed attempt');
                file_put_contents($bk2 . '/inventory.json', json_encode($inv2));
                array_unshift(
                    $history,
                    ['at' => '2026-11-21T11:00:09+01:00', 'status' => 'rolled back', 'from' => '1.6.1', 'to' => '1.6.1', 'user' => 'admin', 'detail' => 'auto', 'update_id' => UR_ID2],
                    ['at' => '2026-11-21T11:00:08+01:00', 'status' => 'failed', 'from' => '1.6.1', 'to' => '1.6.1', 'user' => 'admin', 'detail' => 'x', 'update_id' => UR_ID2],
                    ['at' => '2026-11-21T11:00:00+01:00', 'status' => 'started', 'from' => '1.6.1', 'to' => '1.6.1', 'user' => 'admin', 'detail' => 'Package validated']
                );
                break;
            case 'manual_legacy_no_id':
                unset($history[0]['update_id']);
                break;
            case 'manual_legacy_no_inventory':
                unlink($bk . '/inventory.json');
                break;
            case 'manual_inventory_incomplete':
                $inv = $inventoryFor(UR_ID);
                $inv['backup_complete'] = false;
                file_put_contents($bk . '/inventory.json', json_encode($inv));
                break;
            case 'manual_state_changed':
                file_put_contents($root . '/app/a.php', 'hotfix made after the update');
                break;
            case 'manual_migration_failed':
                $history[0]['status'] = 'migration_failed';
                break;
            case 'cleanup_keeps_incomplete':
                // Two backups older than 90 days: the cleanup must keep the one whose latest rollback is incomplete.
                $old = $root . '/storage/updates/backup/1.6.0-20260101-100000-cccccccc';
                mkdir($old, 0750, true);
                file_put_contents($old . '/rollback-report-20260101-100000-000001-aaaaaa.json', json_encode(['result' => 'verified']));
                file_put_contents($bk . '/rollback-report-20260101-100000-000001-aaaaaa.json', json_encode(['result' => 'verified']));
                file_put_contents($bk . '/rollback-report-20260101-100001-000001-bbbbbb.json', json_encode(['result' => 'incomplete']));
                touch($old, time() - 100 * 86400);
                touch($bk, time() - 100 * 86400);
                break;
            case 'cleanup_fallback_and_history':
                // Four backups older than 90 days, none with a report inside the folder:
                //  K1 incomplete report only in history/ (fallback)  -> keep
                //  K2 history says rollback_incomplete, no report     -> keep
                //  D1 verified report only in history/ (fallback)     -> delete
                //  D2 history: failed then rolled back (verified)     -> delete
                $ids = ['K1' => '20260101-100000-11111111', 'K2' => '20260101-100000-22222222', 'D1' => '20260101-100000-33333333', 'D2' => '20260101-100000-44444444'];
                foreach ($ids as $id) {
                    mkdir($root . '/storage/updates/backup/1.5.0-' . $id, 0750, true);
                }
                $hdir = $root . '/storage/updates/history';
                file_put_contents($hdir . '/rollback-report-' . $ids['K1'] . '-20260101-100000-000001-aaaaaa.json', json_encode(['result' => 'incomplete']));
                file_put_contents($hdir . '/rollback-report-' . $ids['D1'] . '-20260101-100000-000001-aaaaaa.json', json_encode(['result' => 'verified']));
                $history = [
                    ['at' => '2026-01-01T10:00:09+01:00', 'status' => 'rollback_incomplete', 'from' => '1.4.0', 'to' => '1.5.0', 'user' => 'admin', 'detail' => 'x', 'update_id' => $ids['K2']],
                    ['at' => '2026-01-01T10:00:08+01:00', 'status' => 'failed', 'from' => '1.4.0', 'to' => '1.5.0', 'user' => 'admin', 'detail' => 'x', 'update_id' => $ids['K2']],
                    ['at' => '2026-01-01T10:00:07+01:00', 'status' => 'rolled back', 'from' => '1.4.0', 'to' => '1.5.0', 'user' => 'admin', 'detail' => 'x', 'update_id' => $ids['D2']],
                    ['at' => '2026-01-01T10:00:06+01:00', 'status' => 'failed', 'from' => '1.4.0', 'to' => '1.5.0', 'user' => 'admin', 'detail' => 'x', 'update_id' => $ids['D2']],
                ];
                foreach ($ids as $id) {
                    touch($root . '/storage/updates/backup/1.5.0-' . $id, time() - 100 * 86400);
                }
                break;
            case 'cleanup_history_missing':
            case 'cleanup_history_malformed':
            case 'cleanup_history_bad_entries':
            case 'cleanup_history_unreadable':
                // One backup older than 90 days with an update_id and no rollback report: only the history can tell.
                mkdir($root . '/storage/updates/backup/1.5.0-20260101-100000-55555555', 0750, true);
                touch($root . '/storage/updates/backup/1.5.0-20260101-100000-55555555', time() - 100 * 86400);
                $history = [];
                break;
            case 'manual_lock_first':
                unlink($bk . '/inventory.json'); // with the lock held, the Revert must stop at the lock, before reading it
                break;
            case 'manual_inventory_vs_manifest':
                $m = json_decode((string)file_get_contents($bk . '/manifest.json'), true);
                $m['files'][1]['sha256'] = str_repeat('1', 64);
                file_put_contents($bk . '/manifest.json', json_encode($m));
                break;
            case 'manual_inventory_conflict':
                $inv = $inventoryFor(UR_ID);
                $inv['existing']['app/new/b.php'] = ur_sha('new b');
                @mkdir($bk . '/app/new', 0750, true);
                file_put_contents($bk . '/app/new/b.php', 'new b'); // valid copy: only the list conflict is wrong
                file_put_contents($bk . '/inventory.json', json_encode($inv));
                break;
            case 'manual_inventory_created_sha':
                $inv = $inventoryFor(UR_ID);
                $inv['created']['app/new/b.php'] = str_repeat('2', 64);
                file_put_contents($bk . '/inventory.json', json_encode($inv));
                break;
            case 'manual_already_reverted':
                array_unshift($history, ['at' => '2026-11-21T10:30:00+01:00', 'status' => 'rolled back', 'from' => '1.6.0', 'to' => '1.6.1', 'user' => 'admin', 'detail' => 'Manual revert', 'update_id' => UR_ID]);
                break;
        }
        if ($history !== []) {
            file_put_contents($root . '/storage/updates/history/updates.json', json_encode($history));
        }
        if ($s === 'cleanup_history_malformed') {
            file_put_contents($root . '/storage/updates/history/updates.json', '{"truncated": [');
        } elseif ($s === 'cleanup_history_bad_entries') {
            file_put_contents($root . '/storage/updates/history/updates.json', '[1, "x"]');
        } elseif ($s === 'cleanup_history_unreadable') {
            file_put_contents($root . '/storage/updates/history/updates.json', '[]');
        }
        $historyBytes = ur_read($root . '/storage/updates/history/updates.json');
        $ctxData = [
            'from' => '1.6.0', 'to' => '1.6.1', 'update_id' => UR_ID, 'backup' => $bk, 'stage' => $root . '/storage/updates/staging/1.6.1-' . UR_ID,
            'maintenance' => $flag, 'version_before' => "1.6.0\n",
            'existing' => $inventoryFor(UR_ID)['existing'], 'created' => $inventoryFor(UR_ID)['created'],
            'deployed' => $inventoryFor(UR_ID)['deployed'], 'deleted' => ['old.txt'],
        ];
        file_put_contents($base . '/context.json', json_encode($ctxData));
        $before = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!src_has($f->getPathname(), '/storage/')) {
                $before[substr($f->getPathname(), strlen($root) + 1)] = (string)file_get_contents($f->getPathname());
            }
        }

        if ($dropToNobody) {
            exec('chown -R nobody ' . escapeshellarg($base));
        }
        $locks = [];
        $perm = [
            'auto_copy_fail' => [[$root . '/app', 0555]],
            'auto_created_blocked' => [[$root . '/app/new', 0555]],
            'auto_report_fail' => [[$bk, 0555], [$root . '/storage/updates/history', 0555]],
            'manual_incomplete_then_retry' => [[$root . '/app/new', 0555]],
            'cleanup_history_unreadable' => [[$root . '/storage/updates/history/updates.json', 0000]],
        ][$s] ?? [];
        if ($s === 'auto_history_write_fail') {
            // A folder where the history file should be: every write fails, whoever runs the update.
            mkdir($root . '/storage/updates/history/updates.json');
        }
        if ($s === 'manual_history_write_fail') {
            // Readable (the Revert must find the update) but owned by root and read-only, so "nobody" cannot write it
            // and cannot chmod it back either.
            chown($root . '/storage/updates/history/updates.json', 'root');
            chmod($root . '/storage/updates/history/updates.json', 0444);
        }
        if ($s === 'auto_report_fail') {
            file_put_contents($root . '/storage/updates/history/updates.json', '[]');
            if ($dropToNobody) {
                chown($root . '/storage/updates/history/updates.json', 'nobody');
            }
        }
        foreach ($perm as [$path, $mode2]) {
            chmod($path, $mode2);
        }
        clearstatcache();
        if ($perm !== [] && !$dropToNobody && (is_file($perm[0][0]) ? is_readable($perm[0][0]) : is_writable($perm[0][0]))) {
            $skips++;
            echo "SKIP [{$s}] the file system does not enforce the permission change\n";
            continue;
        }
        if ($s === 'auto_rename_fail') {
            // Sticky folder owned by root, app/a.php owned by root: nobody may create the temp file but not rename it
            // over a file of another user.
            chown($root . '/app', 'root');
            chown($root . '/app/a.php', 'root');
            chmod($root . '/app', 01777);
            chmod($root . '/app/a.php', 0644);
        }
        if ($s === 'manual_lock_busy' || $s === 'manual_lock_first') {
            $locks[] = $h = fopen($root . '/storage/updates/update.lock', 'c');
            flock($h, LOCK_EX);
            if ($dropToNobody) {
                chown($root . '/storage/updates/update.lock', 'nobody');
            }
        }

        $histBefore = ur_history($root);
        $run = static function () use ($dropToNobody, $runuser, $base, $root, $mode, $s): ?array {
            $cmd = ($dropToNobody ? escapeshellarg($runuser) . ' -u nobody -- ' : '') . escapeshellarg(PHP_BINARY) . ' '
                . escapeshellarg($base . '/update_rollback_scenario.php') . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($mode);
            $out = [];
            exec('timeout 60 ' . $cmd . ' 2>&1', $out, $rc);
            $r = json_decode((string)end($out), true);
            if ($rc !== 0 || !is_array($r)) {
                ur_check($s, 'child process ran', false, 'rc=' . $rc . ' ' . implode(' | ', $out));
                return null;
            }
            return $r;
        };
        $r = $run();
        foreach ($locks as $h) {
            flock($h, LOCK_UN);
            fclose($h);
        }
        if ($s === 'auto_rename_fail') {
            chmod($root . '/app', 0755);
        }
        foreach ($perm as [$path]) {
            chmod($path, 0755);
        }
        if ($s === 'manual_incomplete_then_retry' && $r !== null) {
            $first = $r;
            $firstHist = ur_history($root);
            $firstB = ur_read($root . '/app/new/b.php');
            $firstFlag = is_file($flag);
            $r = $run(); // permission given back: the retry must finish the job
        }
        clearstatcache();
        if ($r === null) {
            continue;
        }

        $hist = ur_history($root);
        $reports = ur_reports($root);
        $last = $reports === [] ? [] : $reports[count($reports) - 1];
        $ops = ur_ops($last);
        $exc = $r['exception'];
        $tmpLeft = ur_tmp_leftovers($root);
        $isOriginal = static function (array $skip = []) use ($root, $original): bool {
            foreach ($original as $rel => $content) {
                if (!in_array($rel, $skip, true) && ur_read($root . '/' . $rel) !== $content) {
                    return false;
                }
            }
            return in_array('app/new/b.php', $skip, true) || !file_exists($root . '/app/new/b.php');
        };
        $unchanged = static function () use ($root, $before): bool {
            foreach ($before as $rel => $content) {
                if (ur_read($root . '/' . $rel) !== $content) {
                    return false;
                }
            }
            return true;
        };

        // ---- common: never outside the inventory, no temporary files left
        ur_check($s, 'files outside the inventory untouched (app/keep.php, app/stray.php)', ur_read($root . '/app/keep.php') === 'keep' && ur_read($root . '/app/stray.php') === 'not in any inventory');
        ur_check($s, 'no .rollback.tmp / .json.tmp left', $tmpLeft === [], implode(', ', $tmpLeft));
        if ($mode === 'auto' || $mode === 'auto_twice') {
            ur_check($s, 'update_rollback_files() never throws (the caller rethrows the original exception)', $r['threw'] === false, json_encode($exc));
            ur_check($s, 'report trigger is the original exception', ($last['trigger']['message'] ?? null) === 'original failure' || $s === 'auto_report_fail');
        }

        $verifiedAuto = static function () use ($s, $hist, $last, $flag, $isOriginal): void {
            ur_check($s, 'history = failed, rolled back', $hist === ['failed', 'rolled back'], implode(',', $hist));
            ur_check($s, 'report verified with every operation and final check ok', ($last['result'] ?? '') === 'verified' && array_filter(array_merge($last['operations'] ?? [], $last['final'] ?? []), static fn (array $o): bool => $o['ok'] !== true) === []);
            ur_check($s, 'all files back to the original, created file removed', $isOriginal());
            ur_check($s, 'maintenance.flag removed', !is_file($flag));
        };
        $incompleteAuto = static function (string $path, string $error) use ($s, $hist, $last, $ops, $flag, $bk): void {
            ur_check($s, 'history = failed, rollback_incomplete', $hist === ['failed', 'rollback_incomplete'], implode(',', $hist));
            ur_check($s, 'report result incomplete', ($last['result'] ?? '') === 'incomplete');
            ur_check($s, "{$path} reported with {$error}", ($ops[$path][1] ?? null) === $error, json_encode($ops[$path] ?? null));
            ur_check($s, 'maintenance.flag kept on', is_file($flag));
            ur_check($s, 'backup folder and staging preserved', is_file($bk . '/inventory.json') && is_dir(dirname($bk, 2) . '/staging/1.6.1-' . UR_ID));
        };
        $refused = static function (string $message) use ($s, $exc, $hist, $histBefore, $flag, $unchanged): void {
            ur_check($s, "refused with {$message}", $exc !== null && str_starts_with($exc['message'], $message), json_encode($exc));
            ur_check($s, 'nothing changed in the installation', $unchanged());
            ur_check($s, 'no new history entry, no maintenance flag', $hist === $histBefore && !is_file($flag), implode(',', $hist));
        };

        switch ($s) {
            case 'auto_complete':
                $verifiedAuto();
                ur_check($s, 'operations: restore app/a.php, intact index/old.txt/VERSION, remove b.php', $ops['app/a.php'][0] === 'restore' && $ops['public/index.php'][0] === 'intact' && $ops['old.txt'][0] === 'intact' && $ops['VERSION'][0] === 'intact' && $ops['app/new/b.php'][0] === 'remove');
                $restore = array_values(array_filter($last['operations'], static fn (array $o): bool => $o['path'] === 'app/a.php'))[0] ?? [];
                ur_check($s, 'report holds expected and before hashes', ($restore['expected_sha'] ?? '') === ur_sha('old a') && ($restore['before_sha'] ?? '') === ur_sha('new a'));
                break;
            case 'auto_repeat':
                ur_check($s, 'history = failed, rolled back, failed, rolled back', $hist === ['failed', 'rolled back', 'failed', 'rolled back'], implode(',', $hist));
                ur_check($s, 'two reports, both verified', count($reports) === 2 && $reports[0]['result'] === 'verified' && $reports[1]['result'] === 'verified');
                ur_check($s, 'second attempt only finds intact/absent paths (nothing rewritten)', array_filter($last['operations'], static fn (array $o): bool => !in_array($o['op'], ['intact', 'absent'], true)) === []);
                ur_check($s, 'files original after the repetition', $isOriginal());
                break;
            case 'auto_original_missing':
                $verifiedAuto();
                ur_check($s, 'missing original recreated from the backup', $ops['app/a.php'][0] === 'restore');
                break;
            case 'auto_copy_fail':
                $incompleteAuto('app/a.php', 'copy_failed');
                ur_check($s, 'app/a.php left as it was (not overwritten, not deleted)', ur_read($root . '/app/a.php') === 'new a');
                ur_check($s, 'the other safe operations were still done', !file_exists($root . '/app/new/b.php') && ur_read($root . '/old.txt') === 'to delete');
                break;
            case 'auto_rename_fail':
                $incompleteAuto('app/a.php', 'rename_failed');
                ur_check($s, 'app/a.php left as it was', ur_read($root . '/app/a.php') === 'new a');
                break;
            case 'auto_hash_divergent':
                $incompleteAuto('app/a.php', 'backup_copy_invalid');
                ur_check($s, 'a corrupt backup copy is never written over production', ur_read($root . '/app/a.php') === 'new a');
                break;
            case 'auto_backup_copy_missing':
                $incompleteAuto('app/a.php', 'backup_copy_invalid');
                ur_check($s, 'app/a.php kept (no copy to restore from, nothing deleted)', ur_read($root . '/app/a.php') === 'new a');
                break;
            case 'auto_created_blocked':
                $incompleteAuto('app/new/b.php', 'unlink_failed');
                ur_check($s, 'b.php still there, other files restored', ur_read($root . '/app/new/b.php') === 'new b' && $isOriginal(['app/new/b.php']));
                break;
            case 'auto_created_modified':
                $incompleteAuto('app/new/b.php', 'unexpected_content');
                ur_check($s, 'a created file with other content is NOT deleted', ur_read($root . '/app/new/b.php') === 'edited after the update');
                break;
            case 'auto_version_fail':
                $incompleteAuto('VERSION', 'copy_failed');
                ur_check($s, 'final check reports VERSION not restored', in_array(['VERSION', false], array_map(static fn (array $f): array => [$f['path'], $f['ok']], $last['final'] ?? []), true));
                break;
            case 'auto_report_fail':
                ur_check($s, 'history = failed, rollback_incomplete', $hist === ['failed', 'rollback_incomplete'], implode(',', $hist));
                ur_check($s, 'no report could be written', $reports === []);
                $rows = json_decode((string)ur_read($root . '/storage/updates/history/updates.json'), true);
                ur_check($s, 'history says the report was NOT WRITTEN', src_has((string)($rows[0]['detail'] ?? ''), 'report NOT WRITTEN'));
                ur_check($s, 'files were restored but recovery is not declared without evidence', $isOriginal());
                ur_check($s, 'maintenance.flag kept on', is_file($flag));
                break;
            case 'manual_complete':
            case 'manual_multi_dirs':
                ur_check($s, 'no exception', $exc === null, json_encode($exc));
                ur_check($s, 'history ends with rolled back', end($hist) === 'rolled back', implode(',', $hist));
                $rows = json_decode((string)ur_read($root . '/storage/updates/history/updates.json'), true);
                ur_check($s, 'rolled back entry carries the update_id and says migrations are not reverted', ($rows[0]['update_id'] ?? '') === UR_ID && src_has((string)$rows[0]['detail'], 'Database migrations are NOT reverted'));
                ur_check($s, 'report kind manual, verified, in the backup of this update', ($last['kind'] ?? '') === 'manual' && ($last['result'] ?? '') === 'verified' && ($last['backup_dir'] ?? '') === $bk && $r['report'] === $bk . '/' . basename((string)$r['report']));
                ur_check($s, 'all files back to the original (old.txt restored, b.php removed)', $isOriginal());
                ur_check($s, 'maintenance.flag removed again', !is_file($flag));
                if ($s === 'manual_multi_dirs') {
                    ur_check($s, 'the backup of THIS update was used, not the newest folder of the same version', ur_read($root . '/app/a.php') === 'old a');
                }
                break;
            case 'manual_legacy_no_id':
            case 'manual_legacy_no_inventory':
            case 'manual_inventory_incomplete':
                $refused(ur_t('err_revert_legacy_backup'));
                ur_check($s, 'no report written for a legacy backup', $reports === []);
                break;
            case 'manual_backup_corrupt':
            case 'manual_inventory_vs_manifest':
            case 'manual_inventory_conflict':
            case 'manual_inventory_created_sha':
                // The inventory is only evidence when it agrees with itself, the stored manifest and the backup copies.
                $refused(ur_t('err_revert_legacy_backup'));
                ur_check($s, 'no report written for an inconsistent backup', $reports === []);
                break;
            case 'manual_lock_first':
                $refused(ur_t('err_update_running'));
                break;
            case 'manual_history_write_fail':
                ur_check($s, 'err_rollback_history_write raised', ($exc['message'] ?? '') === ur_t('err_rollback_history_write'), json_encode($exc));
                ur_check($s, 'files restored and verified (report verified)', $isOriginal() && ($last['result'] ?? '') === 'verified');
                ur_check($s, 'history unchanged (nothing could be written) and maintenance kept on', $hist === $histBefore && is_file($flag));
                break;
            case 'auto_history_write_fail':
                ur_check($s, 'files restored and verified (report verified)', $isOriginal() && ($last['result'] ?? '') === 'verified');
                ur_check($s, 'rollback NOT declared done: maintenance kept on', is_file($flag));
                ur_check($s, 'no history entry could be written', $hist === []);
                break;
            case 'stale':
                ur_check($s, 'the plan itself had no problem', ($r['plan_problems'] ?? null) === 0);
                ur_check($s, 'app/a.php changed after the check: not overwritten (changed_since_check)', ($ops['app/a.php'][1] ?? null) === 'changed_since_check' && ur_read($root . '/app/a.php') === 'changed concurrently');
                ur_check($s, 'app/new/b.php changed after the check: not deleted (changed_since_check)', ($ops['app/new/b.php'][1] ?? null) === 'changed_since_check' && ur_read($root . '/app/new/b.php') === 'changed concurrently');
                ur_check($s, 'report incomplete', ($last['result'] ?? '') === 'incomplete');
                break;
            case 'history_encode_fail':
                ur_check($s, 'update_history_add() reports failure on a json_encode() error', $r['report'] === 'false');
                ur_check($s, 'existing history file preserved byte for byte (not truncated)', ur_read($root . '/storage/updates/history/updates.json') === $historyBytes && $historyBytes !== null && $historyBytes !== '');
                break;
            case 'cleanup_history_missing':
                ur_check($s, 'no history file: previous behaviour, old backup without rollback evidence removed', !is_dir($root . '/storage/updates/backup/1.5.0-20260101-100000-55555555'));
                break;
            case 'cleanup_history_malformed':
            case 'cleanup_history_bad_entries':
            case 'cleanup_history_unreadable':
                ur_check($s, 'history exists but cannot be trusted: old backup kept', is_dir($root . '/storage/updates/backup/1.5.0-20260101-100000-55555555'));
                break;
            case 'cleanup_fallback_and_history':
                $bdir = $root . '/storage/updates/backup/1.5.0-';
                ur_check($s, 'kept: incomplete report only in the history/ fallback', is_dir($bdir . '20260101-100000-11111111'));
                ur_check($s, 'kept: rollback_incomplete only in the history (no report at all)', is_dir($bdir . '20260101-100000-22222222'));
                ur_check($s, 'deleted: verified fallback report', !is_dir($bdir . '20260101-100000-33333333'));
                ur_check($s, 'deleted: failed then verified rolled back in the history', !is_dir($bdir . '20260101-100000-44444444'));
                break;
            case 'manual_state_changed':
            case 'manual_created_modified':
                $refused('err_revert_state_changed');
                ur_check($s, 'a refused report documents the problem', ($last['result'] ?? '') === 'refused' && ($last['problems'] ?? []) !== []);
                break;
            case 'manual_migration_failed':
                $refused(ur_t('err_revert_migration_failed'));
                break;
            case 'manual_already_reverted':
                $refused(ur_t('err_no_update_revert'));
                break;
            case 'manual_lock_busy':
                $refused(ur_t('err_update_running'));
                break;
            case 'cleanup_keeps_incomplete':
                ur_check($s, 'old backup with a verified rollback removed', !is_dir($root . '/storage/updates/backup/1.6.0-20260101-100000-cccccccc'));
                ur_check($s, 'old backup whose latest rollback is incomplete kept as evidence', is_file($bk . '/inventory.json') && $r['report'] === '1');
                break;
            case 'manual_incomplete_then_retry':
                ur_check($s, 'first attempt: err_rollback_incomplete', ($first['exception']['message'] ?? '') !== '' && str_starts_with($first['exception']['message'], 'err_rollback_incomplete'), json_encode($first['exception']));
                ur_check($s, 'first attempt: history rollback_incomplete, b.php kept, maintenance on', end($firstHist) === 'rollback_incomplete' && $firstB === 'new b' && $firstFlag);
                ur_check($s, 'retry: no exception, history ends with rolled back', $exc === null && end($hist) === 'rolled back', json_encode($exc));
                ur_check($s, 'retry: everything original, maintenance off', $isOriginal() && !is_file($flag));
                ur_check($s, 'retry: restored files recognised as intact (not rewritten), b.php removed', ($ops['app/a.php'][0] ?? '') === 'intact' && ($ops['app/new/b.php'][0] ?? '') === 'remove');
                ur_check($s, 'two reports: incomplete then verified', count($reports) === 2 && $reports[0]['result'] === 'incomplete' && $reports[1]['result'] === 'verified');
                break;
        }
        echo "PASS [{$s}] checks done\n";
    } catch (Throwable $e) {
        ur_check($s, 'scenario ran without an internal error', false, $e->getMessage() . ' @' . $e->getLine());
    } finally {
        ur_rmtree($base);
        $created = array_values(array_diff($created, [$base]));
    }
}

ur_check('cleanup', 'no fnctrl-ur-* folder left in the temporary directory', glob($tmp . '/fnctrl-ur-*') === []);
echo 'update rollback: ' . count($scenarios) . ' scenarios, ' . $skips . ' skipped, ' . $failures . " failed checks\n";
exit($failures === 0 ? 0 : 1);
