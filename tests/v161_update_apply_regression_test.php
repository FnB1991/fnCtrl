<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/*
 * v1.6.1 (Entrega 1B) — regression tests for update_apply() and its step functions in app/core/system_updates.php.
 *
 * Each scenario builds a disposable installation in the system temporary directory, copies the REAL
 * app/core/system_updates.php into it byte for byte (SHA-256 checked) and runs update_apply() in a child process
 * (tests/fixtures/update_apply_scenario.php). Only functions from other files are stubbed there; no database is used.
 * Failures are caused for real (chmod, wrong hash, missing zip, held lock) except the database dump and the
 * migrations, which are stubs. When the test runs as root, the child runs as "nobody" through runuser so that the
 * permission failures happen; without runuser those scenarios print SKIP (never PASS).
 *
 * LEGACY RISK blocks pin DEFECTS reproduced on purpose, not desired behaviour. When a defect is fixed, the assertion
 * in its LEGACY RISK block must be inverted or removed so the test proves the safe behaviour instead.
 *
 * Entrega 1C.1 (file protection): the backup-copy defect is fixed, its LEGACY RISK blocks were converted into SAFE
 * checks, and scenarios were added for backup/staging/VERSION write failures and for a package path that is an
 * existing folder. Write failures are produced by path collisions prepared in the migration_backup() stub, which runs
 * after the backup/staging folders exist and before the file backup. A copy that is written but has a different hash
 * cannot happen naturally, so update_backup_copy_verified() is checked directly (scenario unit_backup_copy_verified).
 *
 * Entrega 1C.2 (verifiable rollback): every rollback must leave a rollback report; "rolled back" only with a verified
 * report, otherwise "rollback_incomplete" with maintenance kept. The suppressed-error LEGACY RISK blocks were converted
 * into SAFE checks. post_integrity_fail now ends in rollback_incomplete: the stub changed app/a.php to content that is
 * neither the original nor the package file, and the safe rollback refuses to overwrite unexpected content. The
 * rollback internals (copy/rename/remove/VERSION/report failures) and the manual Revert are tested in
 * tests/v161_update_rollback_test.php.
 *
 * Entrega 1C.3a (irreversible boundary): the deployed files are verified BEFORE the migrations, and once the migrations
 * start no failure restores old files. post_integrity_fail now fails before the migrations (the package's VERSION file
 * differs from the VERSION that update_apply() writes) and is a plain verified rollback without any migration call.
 * tamper_after_migration (a file changed during the migrations) ends "applied" without restoring files;
 * finalize_baseline_warn / finalize_baseline_throws (CHECKSUMS cannot be written / the baseline scan throws) end
 * "applied" with a WARNING; finalize_history_fail ("applied" cannot be persisted) keeps maintenance on, throws
 * UpdateAppliedHistoryFailure and restores nothing. The former 1C.3 LEGACY RISK block was converted into SAFE checks.
 *
 * 1C.3a review: opcache_reset() returning false or throwing is a WARNING in "applied" (opcache_false / opcache_throws,
 * with opcache_true as control; these children run with "php -n -d extension=zip" so OPcache is not loaded and the
 * function can be replaced, SKIP if ZipArchive is then unavailable). The CHECKSUMS baseline is written atomically and
 * read back: baseline_absent_fail (no previous files, writing fails), baseline_replace_fail (previous files kept
 * byte for byte when replacement fails), baseline_replace_ok (new contents equal the expected baseline) and
 * baseline_partial (file size limit: the write is cut short; it must not count as written and the previous files stay).
 * In normal runs the CLI has OPcache loaded with opcache.enable_cli=0, so opcache_reset() returns false and every
 * "applied" entry carries the OPcache warning; that is correct (the cache was not cleared).
 * baseline_hash_fail: an unreadable file makes hash_file() fail; the scan throws, update_finalize() records the warning
 * and neither CHECKSUMS file is replaced (needs the permission change to be enforced, SKIP otherwise).
 *
 * Known limitations (documented, not asserted):
 * - run_pending_migrations() is a stub: the test proves when it is (not) called and that files are never rolled back
 *   after it, it does NOT prove anything about the database schema.
 * - No time limit exists in update_apply(); not testable without waiting.
 * - Unchecked file_put_contents() calls (maintenance.flag, staging, VERSION.tmp) would need a full disk to fail.
 * - migration_backup() lives in app/core/migrations.php and is a stub here; its own defects are not covered.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
$source = $repo . '/app/core/system_updates.php';
$fixture = __DIR__ . '/fixtures/update_apply_scenario.php';
$tmp = realpath(sys_get_temp_dir());
$failures = 0;
$skips = 0;
$created = [];

function ua_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    // Give back the permissions a scenario took away before deleting.
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    @chmod($dir, 0755);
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
        ua_rmtree($dir);
    }
});

function ua_check(string $scenario, string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        echo "FAIL [{$scenario}] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function ua_legacy(string $scenario, string $label, bool $ok): void
{
    ua_check($scenario, 'LEGACY RISK ' . $label, $ok);
    if ($ok) {
        echo "PASS [{$scenario}] LEGACY RISK (defect reproduced on purpose, NOT desired behaviour; invert when fixed): {$label}\n";
    }
}

function ua_read(string $path): ?string
{
    return is_file($path) ? (string)file_get_contents($path) : null;
}

/** @return list<string> history statuses, oldest first */
function ua_history(string $root): array
{
    $raw = ua_read($root . '/storage/updates/history/updates.json');
    if ($raw === null) {
        return [];
    }
    $rows = json_decode($raw, true);
    return is_array($rows) ? array_reverse(array_column($rows, 'status')) : [];
}

/** @return list<string> */
function ua_tmp_leftovers(string $root): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $name = $f->getFilename();
        if (str_ends_with($name, '.fnupdate.tmp') || str_ends_with($name, '.rollback.tmp') || $name === 'VERSION.tmp') {
            $out[] = $f->getPathname();
        }
    }
    return $out;
}

/** @return list<array<string,mixed>> rollback reports, oldest first (backup folder and history/ fallback) */
function ua_reports(string $root): array
{
    $files = array_merge(glob($root . '/storage/updates/backup/*/rollback-report-*.json') ?: [], glob($root . '/storage/updates/history/rollback-report-*.json') ?: []);
    sort($files, SORT_STRING);
    return array_values(array_filter(array_map(static fn (string $f): mixed => json_decode((string)file_get_contents($f), true), $files), 'is_array'));
}

/** Expected integrity baseline of an installation, computed independently of update_integrity_baseline(). */
function ua_expected_baseline(string $root): string
{
    $lines = [];
    foreach (['app', 'public', 'lang', 'bin'] as $dir) {
        if (!is_dir($root . '/' . $dir)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && !$f->isLink()) {
                $rel = $dir . '/' . substr($f->getPathname(), strlen($root . '/' . $dir) + 1);
                if (!str_starts_with($rel, 'app/Lib/QR/cache/')) {
                    $lines[] = hash_file('sha256', $f->getPathname()) . '  ' . $rel;
                }
            }
        }
    }
    sort($lines, SORT_STRING);
    return implode("\n", $lines) . "\n";
}

function ua_t(string $key, array $vars = []): string
{
    return $key . ($vars === [] ? '' : json_encode($vars));
}

$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
$runuser = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
$dropToNobody = $isRoot && $runuser !== '';

$initial = [
    'VERSION' => "1.6.0\n",
    'app/a.php' => 'old a',
    'app/keep.php' => 'keep',
    'public/index.php' => 'old index',
    'public/install/install.lock' => 'installed',
    'lang/en.php' => 'en',
    'bin/x.php' => 'x',
    'old.txt' => 'to delete',
    'locked/old2.txt' => 'to delete 2',
    'app/conflict/inner.php' => 'inner',
];
$package = [
    'VERSION' => "1.6.1\n",
    'app/a.php' => 'new a',
    'app/new/b.php' => 'new b',
    'public/index.php' => 'new index',
];
$dbBackupName = 'cmr-before-migrations-TEST.sql.gz';
$permissionScenarios = ['mkdir_fail', 'backup_copy_fail', 'swap_fail', 'delete_fail'];
$scenarios = ['success', 'lock_busy', 'mkdir_fail', 'dbbackup_fail', 'backup_copy_fail', 'zip_reopen_fail', 'stage_hash_fail', 'swap_fail', 'delete_fail', 'migration_fail', 'post_integrity_fail',
    'backup_mkdir_fail', 'backup_notes_fail', 'stage_mkdir_fail', 'version_write_fail', 'existing_dir_path', 'unit_backup_copy_verified',
    'tamper_after_migration', 'finalize_baseline_warn', 'finalize_baseline_throws', 'finalize_history_fail',
    'opcache_false', 'opcache_throws', 'opcache_true', 'baseline_absent_fail', 'baseline_replace_fail', 'baseline_replace_ok', 'baseline_partial',
    'baseline_hash_fail'];
$permissionScenarios[] = 'baseline_hash_fail';
$bareZip = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -n -d extension=zip -r ' . escapeshellarg('echo class_exists("ZipArchive") ? 1 : 0;') . ' 2>/dev/null')) === '1';
// PHP 8.5 made OPcache a mandatory part of PHP: even "php -n" has opcache_reset(), so it cannot be replaced by the
// test double. The opcache_* scenarios then cannot run here; they still run on PHP 8.3 (CI matrix).
$opcacheBuiltIn = trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('echo function_exists("opcache_reset") ? 1 : 0;') . ' 2>/dev/null')) === '1';
$permissionScenarios[] = 'finalize_baseline_throws';

if ($tmp === false || str_starts_with($tmp . '/', $repo . '/')) {
    echo "FAIL temporary directory is missing or inside the project\n";
    exit(1);
}

foreach ($scenarios as $s) {
    if (str_starts_with($s, 'opcache_') && !$bareZip) {
        $skips++;
        echo "SKIP [{$s}] php -n -d extension=zip has no ZipArchive here: OPcache cannot be unloaded to replace opcache_reset()\n";
        continue;
    }
    if (str_starts_with($s, 'opcache_') && $opcacheBuiltIn) {
        $skips++;
        echo "SKIP [{$s}] OPcache is built into this PHP (8.5+) and cannot be unloaded to replace opcache_reset()\n";
        continue;
    }
    if (in_array($s, $permissionScenarios, true) && $isRoot && !$dropToNobody) {
        $skips++;
        echo "SKIP [{$s}] running as root without runuser: permission failures cannot be produced\n";
        continue;
    }

    $base = $tmp . '/fnctrl-ua-' . bin2hex(random_bytes(6));
    $created[] = $base;
    $root = $base . '/root';
    try {
        // ---- build the disposable installation
        foreach ($initial as $rel => $content) {
            @mkdir(dirname($root . '/' . $rel), 0755, true);
            file_put_contents($root . '/' . $rel, $content);
        }
        mkdir($root . '/app/core', 0755, true);
        foreach (['backup', 'staging', 'history', 'incoming'] as $d) {
            mkdir($root . '/storage/updates/' . $d, 0750, true);
        }
        mkdir($root . '/storage/backups', 0750, true);
        copy($source, $root . '/app/core/system_updates.php');
        // 2.8.2: the updater reads mixed values through app/core/typed.php (PHPStan level 9)
        copy($repo . '/app/core/typed.php', $root . '/app/core/typed.php');
        copy($fixture, $base . '/update_apply_scenario.php');
        ua_check($s, 'copied system_updates.php is byte-identical to the project file', hash_file('sha256', $source) === hash_file('sha256', $root . '/app/core/system_updates.php'));
        ua_check($s, 'temporary root is outside the project', !str_starts_with((string)realpath($root) . '/', $repo . '/'));

        $pkg = $package;
        if ($s === 'post_integrity_fail') {
            // The package's VERSION file lacks the trailing newline that update_write_version() writes: the deployed
            // VERSION no longer matches the manifest hash, so the integrity check fails (before any migration).
            $pkg['VERSION'] = '1.6.1';
        }
        if ($s === 'finalize_baseline_warn') {
            mkdir($root . '/storage/updates/CHECKSUMS-1.6.1.sha256'); // a folder where the baseline file must go
        }
        if ($s === 'finalize_baseline_throws') {
            mkdir($root . '/app/sealed', 0755); // unreadable folder: the baseline scan throws
        }
        if ($s === 'finalize_history_fail') {
            mkdir($root . '/storage/updates/history/updates.json'); // a folder where the history file must go
        }
        $oldBaseline = "OLD BASELINE of 1.6.0\n";
        if ($s === 'baseline_hash_fail') {
            file_put_contents($root . '/app/secret.php', 'cannot be read by the update'); // made unreadable below
        }
        if (in_array($s, ['baseline_replace_fail', 'baseline_replace_ok', 'baseline_partial', 'baseline_hash_fail'], true)) {
            file_put_contents($root . '/storage/updates/CHECKSUMS-1.6.1.sha256', $oldBaseline);
            file_put_contents($root . '/storage/updates/CHECKSUMS.sha256', $oldBaseline);
        }
        if (in_array($s, ['baseline_absent_fail', 'baseline_replace_fail'], true)) {
            // folders where the temporary files must go: the atomic write cannot even start
            mkdir($root . '/storage/updates/CHECKSUMS-1.6.1.sha256.tmp');
            mkdir($root . '/storage/updates/CHECKSUMS.sha256.tmp');
        }
        if ($s === 'baseline_partial') {
            // ~300 extra files make the baseline (~30 KB) larger than the 16 KB file size limit of the child
            mkdir($root . '/app/bulk', 0755);
            for ($i = 0; $i < 300; $i++) {
                file_put_contents($root . '/app/bulk/f' . $i . '.php', 'bulk ' . $i);
            }
        }
        if ($s === 'existing_dir_path') {
            $pkg['app/conflict'] = 'a file where the installation has a folder';
        }
        $zip = new ZipArchive();
        $zip->open($base . '/package.zip', ZipArchive::CREATE);
        foreach ($pkg as $rel => $content) {
            $zip->addFromString($rel, $content);
        }
        $zip->close();
        $files = [];
        foreach ($pkg as $rel => $content) {
            $files[] = ['path' => $rel, 'sha256' => hash('sha256', $content)];
        }
        if ($s === 'stage_hash_fail') {
            $files[2]['sha256'] = str_repeat('0', 64);
        }
        // 2.0 (A-03): format 2 declares the SHA-256 that every existing replaced or deleted file has in this installation.
        $deletes = ['old.txt', 'locked/old2.txt'];
        $baseHashes = [];
        foreach (array_merge(array_column($files, 'path'), $deletes) as $rel) {
            if (is_file($root . '/' . $rel)) {
                $baseHashes[$rel] = hash_file('sha256', $root . '/' . $rel);
            }
        }
        $manifest = ['app' => 'fnControl', 'version' => '1.6.1', 'requires' => '1.6.0', 'format' => 2, 'files' => $files, 'delete' => $deletes, 'base' => $baseHashes];
        file_put_contents($base . '/manifest.json', json_encode($manifest));

        if ($dropToNobody) {
            exec('chown -R nobody ' . escapeshellarg($base), $o, $rc);
        }
        $chmod = [
            'mkdir_fail' => [$root . '/storage/updates/backup', 0555],
            'backup_copy_fail' => [$root . '/app/a.php', 0000],
            'swap_fail' => [$root . '/public', 0555],
            'delete_fail' => [$root . '/locked', 0555],
            'finalize_baseline_throws' => [$root . '/app/sealed', 0000],
            'baseline_hash_fail' => [$root . '/app/secret.php', 0000],
        ];
        if (isset($chmod[$s])) {
            chmod($chmod[$s][0], $chmod[$s][1]);
            clearstatcache();
            $blocked = $dropToNobody || (is_file($chmod[$s][0]) ? !is_readable($chmod[$s][0]) : !is_writable($chmod[$s][0]));
            if (!$blocked) {
                $skips++;
                echo "SKIP [{$s}] the file system does not enforce the permission change\n";
                continue;
            }
        }

        $holder = null;
        if ($s === 'lock_busy') {
            $holder = fopen($root . '/storage/updates/update.lock', 'c');
            flock($holder, LOCK_EX);
            if ($dropToNobody) {
                chown($root . '/storage/updates/update.lock', 'nobody');
            }
        }

        // ---- run the real update_apply() in a child process
        $php = escapeshellarg(PHP_BINARY) . (str_starts_with($s, 'opcache_') ? ' -n -d extension=zip' : '');
        $limit = $s === 'baseline_partial' ? 'sh -c ' . escapeshellarg('trap "" XFSZ; ulimit -f 16; exec "$@"') . ' sh ' : '';
        $cmd = ($dropToNobody ? escapeshellarg($runuser) . ' -u nobody -- ' : '') . $limit . $php . ' '
            . escapeshellarg($base . '/update_apply_scenario.php') . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($s);
        $out = [];
        exec('timeout 60 ' . $cmd . ' 2>&1', $out, $rc);
        if ($holder !== null) {
            flock($holder, LOCK_UN);
            fclose($holder);
        }
        if (isset($chmod[$s]) && file_exists($chmod[$s][0])) {
            chmod($chmod[$s][0], is_dir($chmod[$s][0]) ? 0755 : 0644);
        }
        clearstatcache();
        $r = json_decode((string)end($out), true);
        if ($rc !== 0 || !is_array($r)) {
            ua_check($s, 'child process ran', false, 'rc=' . $rc . ' ' . implode(' | ', $out));
            continue;
        }

        $exc = $r['exception'] ?? null;
        $hist = ua_history($root);
        $backups = glob($root . '/storage/updates/backup/1.6.1-*', GLOB_ONLYDIR) ?: [];
        $stages = glob($root . '/storage/updates/staging/1.6.1-*', GLOB_ONLYDIR) ?: [];
        $bk = $backups[0] ?? '';
        $flag = $root . '/storage/updates/maintenance.flag';
        $tmpLeft = ua_tmp_leftovers($root);
        $checksums = is_file($root . '/storage/updates/CHECKSUMS.sha256');
        $initialIntact = static function (array $skip = []) use ($root, $initial): bool {
            foreach ($initial as $rel => $content) {
                if (!in_array($rel, $skip, true) && ua_read($root . '/' . $rel) !== $content) {
                    return false;
                }
            }
            return !file_exists($root . '/app/new/b.php');
        };

        if ($s === 'unit_backup_copy_verified') {
            ua_check($s, 'a copy with the right hash is accepted', $r['correct_accepted'] === true);
            ua_check($s, 'a copy with a different hash is refused with err_backup_file', $r['wrong_message'] === ua_t('err_backup_file', ['path' => 'app/a.php']), (string)$r['wrong_message']);
            ua_check($s, 'the refused copy is removed from the backup folder', $r['bad_copy_left'] === false);
            ua_check($s, 'the original is untouched', $r['original'] === 'old a');
            echo "PASS [{$s}] SAFE: backup copy is only accepted with the original's hash\n";
            continue;
        }

        // ---- checks common to every scenario
        ua_check($s, 'no temporary files left (.fnupdate.tmp, .rollback.tmp, VERSION.tmp)', $tmpLeft === [], implode(', ', $tmpLeft));
        ua_check($s, 'lock is free after the call', $r['lock_free_after'] === true || $s === 'lock_busy');
        ua_check($s, 'app/keep.php untouched', ua_read($root . '/app/keep.php') === 'keep');

        // ---- expected outcome per scenario
        switch ($s) {
            case 'success':
                ua_check($s, 'no exception', $exc === null, json_encode($exc));
                foreach ($package as $rel => $content) {
                    ua_check($s, "deployed {$rel}", ua_read($root . '/' . $rel) === $content);
                }
                ua_check($s, 'deleted files removed', !file_exists($root . '/old.txt') && !file_exists($root . '/locked/old2.txt'));
                ua_check($s, 'web installer removed', !file_exists($root . '/public/install/install.lock') && !is_dir($root . '/public/install'));
                ua_check($s, 'maintenance.flag removed', !file_exists($flag));
                ua_check($s, 'history = applied', $hist === ['applied'], implode(',', $hist));
                ua_check($s, 'one backup folder', count($backups) === 1);
                ua_check($s, 'backup holds old copies of replaced/deleted files', ua_read($bk . '/app/a.php') === 'old a' && ua_read($bk . '/public/index.php') === 'old index' && ua_read($bk . '/old.txt') === 'to delete' && ua_read($bk . '/locked/old2.txt') === 'to delete 2' && ua_read($bk . '/VERSION') === "1.6.0\n");
                ua_check($s, 'backup has no copy of a new file', !file_exists($bk . '/app/new/b.php'));
                ua_check($s, 'backup notes (DATABASE_BACKUP.txt, manifest.json, VERSION.before)', str_ends_with((string)ua_read($bk . '/DATABASE_BACKUP.txt'), $dbBackupName) && json_decode((string)ua_read($bk . '/manifest.json'), true) == $manifest && ua_read($bk . '/VERSION.before') === "1.6.0\n");
                ua_check($s, 'staging holds the package files (staging is not cleaned up)', count($stages) === 1 && ua_read($stages[0] . '/app/new/b.php') === 'new b');
                $cs = (string)ua_read($root . '/storage/updates/CHECKSUMS.sha256');
                ua_check($s, 'CHECKSUMS.sha256 and CHECKSUMS-1.6.1.sha256 written with real hashes', $checksums && is_file($root . '/storage/updates/CHECKSUMS-1.6.1.sha256') && src_has($cs, hash('sha256', 'new a') . '  app/a.php') && src_has($cs, hash('sha256', 'new b') . '  app/new/b.php'));
                ua_check($s, 'LAST_UPDATE_BACKUP points at the backup folder', $r['last_backup'] === $bk);
                ua_check($s, 'dump and migrations called once', $r['calls'] === ['migration_backup' => 1, 'run_pending_migrations' => 1]);
                $inv = json_decode((string)ua_read($bk . '/inventory.json'), true);
                $updateId = substr(basename($bk), strlen('1.6.1-'));
                ua_check($s, '1C.2 inventory.json identifies the update (format, update_id, from/to, complete)', is_array($inv) && $inv['format'] === 1 && $inv['update_id'] === $updateId && $inv['from'] === '1.6.0' && $inv['to'] === '1.6.1' && $inv['backup_complete'] === true && $inv['version_before'] === "1.6.0\n");
                ua_check($s, '1C.2 inventory: existing (original hashes), created and deployed (package hashes)', is_array($inv)
                    && $inv['existing'] == ['VERSION' => hash('sha256', "1.6.0\n"), 'app/a.php' => hash('sha256', 'old a'), 'public/index.php' => hash('sha256', 'old index'), 'old.txt' => hash('sha256', 'to delete'), 'locked/old2.txt' => hash('sha256', 'to delete 2')]
                    && $inv['created'] == ['app/new/b.php' => hash('sha256', 'new b')]
                    && $inv['deployed'] == array_map(static fn (string $c): string => hash('sha256', $c), $package)
                    && $inv['deleted'] === ['old.txt', 'locked/old2.txt']);
                $rows = json_decode((string)ua_read($root . '/storage/updates/history/updates.json'), true);
                ua_check($s, '1C.2 the applied history entry carries the update_id', ($rows[0]['update_id'] ?? null) === $updateId);
                ua_check($s, 'no rollback report after a successful update', ua_reports($root) === []);
                break;

            case 'lock_busy':
                ua_check($s, 'exception err_update_running', $exc !== null && $exc['class'] === 'RuntimeException' && $exc['message'] === ua_t('err_update_running') && $exc['previous'] === null, json_encode($exc));
                ua_check($s, 'production files untouched', $initialIntact());
                ua_check($s, 'no backup, no staging, no history, no flag', $backups === [] && $stages === [] && $hist === [] && !file_exists($flag));
                ua_check($s, 'nothing else called', $r['calls'] === ['migration_backup' => 0, 'run_pending_migrations' => 0]);
                // LEGACY RISK: update_lock_acquire() throws without fclose(). PHP frees the handle when the local
                // variable goes out of scope, so no stream stays open in practice; the missing explicit fclose stays a
                // code defect. If streams_after ever grows, the handle really leaks.
                ua_legacy($s, 'lock handle not closed explicitly on failure (PHP frees it at scope exit: streams before=' . $r['streams_before'] . ', after=' . $r['streams_after'] . ')', $r['streams_after'] === $r['streams_before']);
                break;

            case 'opcache_false':
            case 'opcache_throws':
            case 'opcache_true':
            case 'baseline_absent_fail':
            case 'baseline_replace_fail':
            case 'baseline_replace_ok':
            case 'baseline_partial':
            case 'baseline_hash_fail':
                ua_check($s, 'no exception: the update is applied', $exc === null, json_encode($exc));
                ua_check($s, 'history = applied, maintenance off', $hist === ['applied'] && !file_exists($flag), implode(',', $hist));
                ua_check($s, 'SAFE: nothing restored (no report, new files stay)', ua_reports($root) === [] && ua_read($root . '/app/a.php') === 'new a' && ua_read($root . '/VERSION') === "1.6.1\n");
                $rows = json_decode((string)ua_read($root . '/storage/updates/history/updates.json'), true);
                $detail = (string)($rows[0]['detail'] ?? '');
                $vfile = $root . '/storage/updates/CHECKSUMS-1.6.1.sha256';
                $mfile = $root . '/storage/updates/CHECKSUMS.sha256';
                $leftTmp = glob($root . '/storage/updates/CHECKSUMS*.tmp') ?: [];
                if ($s === 'opcache_false') {
                    ua_check($s, 'child really ran without OPcache (replaced function used)', $r['opcache_loaded'] === false);
                    ua_check($s, 'WARNING for opcache_reset() returning false', src_has($detail, 'WARNING: OPcache reset returned false'), $detail);
                } elseif ($s === 'opcache_throws') {
                    ua_check($s, 'WARNING for opcache_reset() throwing', src_has($detail, 'WARNING: OPcache reset failed: simulated OPcache failure'), $detail);
                } elseif ($s === 'opcache_true') {
                    ua_check($s, 'control: no OPcache warning when the reset succeeds', !str_contains($detail, 'OPcache'), $detail);
                } elseif ($s === 'baseline_absent_fail') {
                    ua_check($s, 'warnings for both CHECKSUMS files', src_has($detail, 'CHECKSUMS-1.6.1.sha256 could not be written') && src_has($detail, 'CHECKSUMS.sha256 could not be written'), $detail);
                    ua_check($s, 'no CHECKSUMS file pretends to exist', !is_file($vfile) && !is_file($mfile));
                } elseif ($s === 'baseline_hash_fail') {
                    ua_check($s, 'WARNING names the file that could not be hashed', src_has($detail, 'integrity baseline (CHECKSUMS) failed: cannot hash app/secret.php'), $detail);
                    ua_check($s, 'neither CHECKSUMS file replaced: previous baseline kept byte for byte', ua_read($vfile) === $oldBaseline && ua_read($mfile) === $oldBaseline);
                    ua_check($s, 'no temporary file written', $leftTmp === []);
                } elseif ($s === 'baseline_replace_fail' || $s === 'baseline_partial') {
                    ua_check($s, 'warnings for both CHECKSUMS files', src_has($detail, 'CHECKSUMS-1.6.1.sha256 could not be written') && src_has($detail, 'CHECKSUMS.sha256 could not be written'), $detail);
                    ua_check($s, 'previous baseline files kept byte for byte (not mistaken for the new one)', ua_read($vfile) === $oldBaseline && ua_read($mfile) === $oldBaseline);
                    if ($s === 'baseline_partial') {
                        ua_check($s, 'no partial temporary file left behind', $leftTmp === [], implode(', ', $leftTmp));
                    }
                } else {
                    $expectedBaseline = ua_expected_baseline($root);
                    ua_check($s, 'both CHECKSUMS files replaced with exactly the expected new baseline', ua_read($vfile) === $expectedBaseline && ua_read($mfile) === $expectedBaseline);
                    ua_check($s, 'no baseline warning', !str_contains($detail, 'CHECKSUMS'), $detail);
                    ua_check($s, 'no temporary file left behind', $leftTmp === []);
                }
                echo "PASS [{$s}] SAFE (1C.3a review): finalisation problem recorded as a warning, nothing restored\n";
                break;

            case 'tamper_after_migration':
            case 'finalize_baseline_warn':
            case 'finalize_baseline_throws':
                // 1C.3a / M2: after the boundary nothing is restored; non-critical finalisation problems are warnings.
                ua_check($s, 'no exception: the update is applied', $exc === null, json_encode($exc));
                ua_check($s, 'history = applied', $hist === ['applied'], implode(',', $hist));
                ua_check($s, 'migrations ran once', $r['calls']['run_pending_migrations'] === 1);
                ua_check($s, 'SAFE: no rollback after the boundary (no report, new files stay)', ua_reports($root) === [] && ua_read($root . '/app/new/b.php') === 'new b' && ua_read($root . '/public/index.php') === 'new index' && ua_read($root . '/VERSION') === "1.6.1\n");
                ua_check($s, 'maintenance.flag removed (applied)', !file_exists($flag));
                $rows = json_decode((string)ua_read($root . '/storage/updates/history/updates.json'), true);
                $detail = (string)($rows[0]['detail'] ?? '');
                if ($s === 'tamper_after_migration') {
                    ua_check($s, 'SAFE: the file changed during the migrations is NOT replaced by the old one', ua_read($root . '/app/a.php') === 'tampered');
                } else {
                    $want = $s === 'finalize_baseline_throws' ? 'integrity baseline (CHECKSUMS) failed:' : 'integrity baseline (CHECKSUMS): CHECKSUMS-1.6.1.sha256 could not be written';
                    ua_check($s, 'applied entry carries the WARNING: ' . $want, src_has($detail, $want), $detail);
                }
                echo "PASS [{$s}] SAFE (1C.3a): no old files restored after the migrations started\n";
                break;

            case 'finalize_history_fail':
                ua_check($s, 'UpdateAppliedHistoryFailure with err_update_history_write', $exc !== null && $exc['class'] === 'UpdateAppliedHistoryFailure' && $exc['message'] === ua_t('err_update_history_write'), json_encode($exc));
                ua_check($s, 'migrations ran once', $r['calls']['run_pending_migrations'] === 1);
                ua_check($s, 'SAFE: nothing restored (no report, new files and VERSION stay)', ua_reports($root) === [] && ua_read($root . '/app/a.php') === 'new a' && ua_read($root . '/app/new/b.php') === 'new b' && ua_read($root . '/VERSION') === "1.6.1\n");
                ua_check($s, 'maintenance.flag kept on (history not recorded)', is_file($flag));
                ua_check($s, 'LAST_UPDATE_BACKUP not set', $r['last_backup'] === null);
                echo "PASS [{$s}] SAFE (1C.3a): unrecorded completion keeps maintenance and restores nothing\n";
                break;

            case 'migration_fail':
                ua_check($s, 'UpdateMigrationFailure with the exact message and no previous', $exc !== null && $exc['class'] === 'UpdateMigrationFailure' && $exc['previous'] === null
                    && $exc['message'] === 'Files were deployed, but a migration failed. SQL was not rolled back. Maintenance mode remains enabled. Database backup: ' . $root . '/storage/backups/' . $dbBackupName . '. Error: simulated migration failure', json_encode($exc));
                foreach ($package as $rel => $content) {
                    ua_check($s, "new {$rel} stays deployed (no file rollback)", ua_read($root . '/' . $rel) === $content);
                }
                ua_check($s, 'deleted files stay deleted, installer stays removed', !file_exists($root . '/old.txt') && !file_exists($root . '/public/install/install.lock'));
                $flagData = json_decode((string)ua_read($flag), true);
                ua_check($s, 'maintenance.flag stays on with from/to', is_array($flagData) && $flagData['from'] === '1.6.0' && $flagData['to'] === '1.6.1');
                ua_check($s, 'history = migration_failed', $hist === ['migration_failed'], implode(',', $hist));
                ua_check($s, 'no CHECKSUMS, no LAST_UPDATE_BACKUP', !$checksums && $r['last_backup'] === null);
                break;

            default:
                // File/deployment failures: the rollback path.
                $expected = [
                    'mkdir_fail' => ['RuntimeException', ua_t('err_backup_stage')],
                    'dbbackup_fail' => ['RuntimeException', 'simulated database dump failure'],
                    'backup_copy_fail' => ['RuntimeException', ua_t('err_backup_file', ['path' => 'app/a.php'])],
                    'zip_reopen_fail' => ['RuntimeException', ua_t('err_zip_reopen')],
                    'stage_hash_fail' => ['RuntimeException', ua_t('err_hash_changed', ['path' => 'app/new/b.php'])],
                    'swap_fail' => ['RuntimeException', ua_t('err_dest_stage', ['path' => 'public/index.php'])],
                    'delete_fail' => ['RuntimeException', ua_t('err_dest_delete', ['path' => 'locked/old2.txt'])],
                    'post_integrity_fail' => ['RuntimeException', ua_t('err_post_integrity', ['path' => 'VERSION'])],
                    'backup_mkdir_fail' => ['RuntimeException', ua_t('err_backup_file', ['path' => 'app/a.php'])],
                    'backup_notes_fail' => ['RuntimeException', ua_t('err_backup_file', ['path' => 'DATABASE_BACKUP.txt'])],
                    'stage_mkdir_fail' => ['RuntimeException', ua_t('err_backup_stage')],
                    'version_write_fail' => ['RuntimeException', ua_t('err_version_write')],
                    'existing_dir_path' => ['RuntimeException', ua_t('err_backup_file', ['path' => 'app/conflict'])],
                ][$s];
                if (in_array($s, ['backup_copy_fail', 'existing_dir_path'], true)) {
                    // 2.0 (A-03): the base check runs before the lock and before any file is touched. These two
                    // installation-state problems (an unreadable file, a folder where a file must go) are refused with
                    // no backup, no rollback report and no history change.
                    $early = $s === 'backup_copy_fail'
                        ? ua_t('err_base_mismatch', ['path' => 'app/a.php'])
                        : ua_t('err_base_missing', ['path' => 'app/conflict']);
                    ua_check($s, "refused before any change: {$early}", $exc !== null && $exc['class'] === 'RuntimeException' && $exc['message'] === $early, json_encode($exc));
                    ua_check($s, 'no rollback report (nothing was started)', ua_reports($root) === []);
                    ua_check($s, 'no backup folder created', $backups === []);
                    ua_check($s, 'database dump not called', $r['calls']['migration_backup'] === 0);
                    if ($s === 'existing_dir_path') {
                        ua_check($s, 'SAFE: the folder that blocked the update is untouched', ua_read($root . '/app/conflict/inner.php') === 'inner');
                    } else {
                        ua_check($s, 'SAFE: original app/a.php preserved with its content', ua_read($root . '/app/a.php') === 'old a');
                    }
                    echo "PASS [{$s}] SAFE (2.0): refused by the base check before any change\n";
                    break;
                }
                ua_check($s, "exception {$expected[1]}", $exc !== null && $exc['class'] === $expected[0] && $exc['message'] === $expected[1] && $exc['previous'] === null, json_encode($exc));
                $reports = ua_reports($root);
                $report = $reports[0] ?? [];
                ua_check($s, '1C.2 exactly one rollback report written', count($reports) === 1);
                ua_check($s, '1C.2 report names the original exception as trigger', ($report['trigger'] ?? null) === ['class' => $expected[0], 'message' => $expected[1]] && ($report['kind'] ?? '') === 'auto');
                ua_check($s, 'history = failed, rolled back', $hist === ['failed', 'rolled back'], implode(',', $hist));
                ua_check($s, '1C.2 report result verified', ($report['result'] ?? '') === 'verified' && ($report['problems'] ?? null) === []);
                ua_check($s, 'maintenance.flag removed', !file_exists($flag));
                ua_check($s, 'VERSION restored to 1.6.0', ua_read($root . '/VERSION') === "1.6.0\n");
                ua_check($s, 'no CHECKSUMS, no LAST_UPDATE_BACKUP', !$checksums && $r['last_backup'] === null);
                ua_check($s, 'new file app/new/b.php not left behind', !file_exists($root . '/app/new/b.php'));
                $callsBefore = in_array($s, ['mkdir_fail'], true) ? 0 : 1;
                ua_check($s, 'database dump called ' . $callsBefore . 'x', $r['calls']['migration_backup'] === $callsBefore);

                if ($s === 'backup_copy_fail') {
                    // SAFE (1C.1, was LEGACY RISK): the backup copy of app/a.php fails, so the file is not recorded as
                    // protected and the rollback must leave it exactly as it was (it used to unlink the live file).
                    ua_check($s, 'SAFE: original app/a.php preserved with its content after the failed backup copy', ua_read($root . '/app/a.php') === 'old a');
                    ua_check($s, 'SAFE: no partial backup copy of app/a.php recorded', count($backups) === 1 && !is_file($bk . '/app/a.php'));
                    ua_check($s, 'production files back to the initial state', $initialIntact());
                    echo "PASS [{$s}] SAFE (1C.1): a failed backup copy never deletes or changes the original\n";
                } elseif ($s === 'post_integrity_fail') {
                    // SAFE (1C.3a, was LEGACY RISK "files rolled back after the migration call"): the integrity check
                    // now runs BEFORE the migrations, so a mismatch is a plain file rollback and SQL never ran.
                    ua_check($s, 'SAFE: migrations NOT called when the integrity check fails', $r['calls']['run_pending_migrations'] === 0);
                    ua_check($s, 'all files restored', $initialIntact(['public/install/install.lock']));
                    ua_check($s, 'web installer removal is not undone', !file_exists($root . '/public/install/install.lock'));
                    echo "PASS [{$s}] SAFE (1C.3a): integrity verified before any migration\n";
                } else {
                    ua_check($s, 'migrations not called', $r['calls']['run_pending_migrations'] === 0);
                    ua_check($s, 'production files back to the initial state', $initialIntact($s === 'version_write_fail' ? ['public/install/install.lock'] : []));
                }

                if ($s === 'swap_fail' || $s === 'delete_fail') {
                    // SAFE (1C.2, was LEGACY RISK "suppressed rollback errors"): the file in the locked folder was never
                    // changed, so the plan marks it "intact" and nothing is written there; every operation is verified.
                    $blocked = $s === 'swap_fail' ? 'public/index.php' : 'locked/old2.txt';
                    $ops = array_column($report['operations'] ?? [], 'op', 'path');
                    ua_check($s, "1C.2 SAFE: unchanged {$blocked} is recognised as intact, not rewritten", ($ops[$blocked] ?? '') === 'intact');
                    ua_check($s, '1C.2 SAFE: no failed rollback copy', array_filter($r['warnings'], static fn (string $w): bool => src_has($w, '.rollback.tmp')) === []);
                    ua_check($s, '1C.2 SAFE: every operation and the final check verified', array_filter(array_merge($report['operations'] ?? [], $report['final'] ?? []), static fn (array $o): bool => $o['ok'] !== true) === []);
                    echo "PASS [{$s}] SAFE (1C.2): rollback verified operation by operation and reported\n";
                }
                if ($s === 'version_write_fail') {
                    // The web installer is removed just before VERSION is written and that removal is not undone (same
                    // as before 1C.1); every other file must be back to its original content.
                    ua_check($s, 'web installer removal is not undone', !file_exists($root . '/public/install/install.lock'));
                }
                if (in_array($s, ['backup_mkdir_fail', 'backup_notes_fail', 'stage_mkdir_fail', 'version_write_fail', 'existing_dir_path'], true)) {
                    ua_check($s, 'SAFE: production files unchanged after the failure', $initialIntact($s === 'version_write_fail' ? ['public/install/install.lock'] : []));
                    echo "PASS [{$s}] SAFE (1C.1): the failed operation is detected and stops the update before damage\n";
                }
                if ($s === 'existing_dir_path') {
                    ua_check($s, 'SAFE: the folder that blocked the update is untouched', ua_read($root . '/app/conflict/inner.php') === 'inner');
                }
                if ($s === 'version_write_fail') {
                    ua_check($s, 'files were swapped before the VERSION failure and are restored', $r['calls']['migration_backup'] === 1 && ua_read($root . '/app/a.php') === 'old a');
                }
                if ($s === 'mkdir_fail') {
                    ua_check($s, 'no backup and no staging folder created', $backups === [] && $stages === []);
                }
                if ($s === 'dbbackup_fail') {
                    ua_check($s, 'backup folder has no DATABASE_BACKUP.txt', count($backups) === 1 && !file_exists($bk . '/DATABASE_BACKUP.txt'));
                }
                break;
        }
        echo "PASS [{$s}] scenario checks done\n";
    } catch (Throwable $e) {
        ua_check($s, 'scenario ran without an internal error', false, $e->getMessage());
    } finally {
        ua_rmtree($base);
        $created = array_values(array_diff($created, [$base]));
    }
}

ua_check('cleanup', 'no fnctrl-ua-* folder left in the temporary directory', glob($tmp . '/fnctrl-ua-*') === []);
echo 'update_apply regression: ' . count($scenarios) . ' scenarios, ' . $skips . ' skipped, ' . $failures . " failed checks\n";
exit($failures === 0 ? 0 : 1);
