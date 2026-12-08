<?php

declare(strict_types=1);

/*
 * 2.0 (A-03): the release builder produces a format 2 package whose base hashes are accepted by the server only for
 * the tree it was built from. Runs bin/fncontrol-build-update.php on two disposable trees.
 */

if (!function_exists('t')) {
    function t(string $key, array $params = []): string
    {
        return $key . ($params ? ' ' . json_encode($params) : '');
    }
}
require_once dirname(__DIR__) . '/app/core/system_updates.php';

$work = sys_get_temp_dir() . '/fn_build_' . bin2hex(random_bytes(4));
$base = $work . '/base';
$new = $work . '/new';
foreach ([$base, $new] as $d) {
    mkdir($d . '/app', 0777, true);
    mkdir($d . '/sql/migrations', 0777, true);
    mkdir($d . '/storage', 0777, true);
}
file_put_contents($base . '/VERSION', "1.7.0\n");
file_put_contents($new . '/VERSION', "1.7.1\n");
file_put_contents($base . '/app/keep.php', "<?php // same\n");
file_put_contents($new . '/app/keep.php', "<?php // same\n");
file_put_contents($base . '/app/change.php', "<?php // old\n");
file_put_contents($new . '/app/change.php', "<?php // new\n");
file_put_contents($base . '/app/removed.php', "<?php // removed\n");
file_put_contents($base . '/app/keep.php', "<?php // same\n");
file_put_contents($new . '/sql/migrations/030_example.sql', "SELECT 1;\n");
file_put_contents($base . '/storage/runtime.txt', "not part of a package\n");
file_put_contents($base . '/config.php', "<?php // server only\n");

$out = $work . '/package.zip';
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/fncontrol-build-update.php') . ' '
    . escapeshellarg($base) . ' ' . escapeshellarg($new) . ' ' . escapeshellarg($out) . ' 2>&1';
exec($cmd, $lines, $rc);
if ($rc !== 0) {
    throw new RuntimeException("FAIL builder exited $rc: " . implode("\n", $lines));
}

$z = new ZipArchive();
if ($z->open($out) !== true) {
    throw new RuntimeException('FAIL cannot open package');
}
$manifest = json_decode((string)$z->getFromName('manifest.json'), true, 32, JSON_THROW_ON_ERROR);
$z->close();

$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException("FAIL $label");
    }
    echo "ok $label\n";
};
$check(($manifest['format'] ?? 0) === 2, 'builder_format_2');
$check(($manifest['requires'] ?? '') === '1.7.0' && ($manifest['version'] ?? '') === '1.7.1', 'builder_requires_base_version');
$paths = array_column($manifest['files'], 'path');
sort($paths);
$check($paths === ['VERSION', 'app/change.php', 'sql/migrations/030_example.sql'], 'builder_ships_only_changed_and_new_files');
$check($manifest['delete'] === ['app/removed.php'], 'builder_deletes_removed_file');
$check($manifest['migrations'] === ['030_example.sql'], 'builder_lists_new_migration');
$check(array_keys($manifest['base']) === ['VERSION', 'app/change.php', 'app/keep.php', 'app/removed.php'], 'builder_base_covers_the_whole_release_tree');
$check(!isset($manifest['base']['config.php']) && !str_contains(implode(' ', array_keys($manifest['base'])), 'storage'), 'builder_base_excludes_storage_and_config');

// The server accepts it on the base tree and refuses it on any other installation.
update_check_base($manifest, $base);
$check(true, 'server_accepts_on_exact_base');
file_put_contents($base . '/app/change.php', "<?php // hotfix on the server\n");
try {
    update_check_base($manifest, $base);
    throw new RuntimeException('FAIL server accepted a changed base');
} catch (RuntimeException $e) {
    $check(str_starts_with($e->getMessage(), 'err_base_mismatch'), 'server_refuses_changed_base');
}
file_put_contents($base . '/app/change.php', "<?php // old\n");
file_put_contents($base . '/app/keep.php', "<?php // hotfix in a file the package does not touch\n");
try {
    update_check_base($manifest, $base);
    throw new RuntimeException('FAIL server accepted a change in an untouched file');
} catch (RuntimeException $e) {
    $check(str_starts_with($e->getMessage(), 'err_base_mismatch'), 'server_refuses_changed_untouched_file');
}

// 2026-11-24 remediation follow-up: a package built from a real git tree records which exact commit it came from,
// so two commits that happen to share one VERSION (a version bumped before the release commit was finalised, the
// root cause of the 2026-11-24 production base mismatch) can be told apart without re-deriving them from file
// hashes by hand. A package built from a plain, non-git tree (as above) simply omits this — already covered by
// builder_format_2 not failing on the non-git $base/$new trees.
$gitWork = sys_get_temp_dir() . '/fn_build_git_' . bin2hex(random_bytes(4));
$gitBase = $gitWork . '/base';
$gitNew = $gitWork . '/new';
$mkRepo = static function (string $dir, string $version): string {
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/VERSION', "$version\n");
    $run = static function (string $cmd) use ($dir): void {
        exec('cd ' . escapeshellarg($dir) . ' && ' . $cmd . ' 2>&1', $o, $rc);
        if ($rc !== 0) {
            throw new RuntimeException('FAIL git setup: ' . $cmd . ' -> ' . implode("\n", $o));
        }
    };
    $run('git init -q');
    $run('git config user.email t@example.com');
    $run('git config user.name Test');
    $run('git add -A');
    $run('git commit -q -m init');
    $hash = trim((string)shell_exec('cd ' . escapeshellarg($dir) . ' && git rev-parse HEAD'));
    return $hash;
};
$gitBaseCommit = $mkRepo($gitBase, '1.7.0');
$gitNewCommit = $mkRepo($gitNew, '1.7.1');
$gitOut = $gitWork . '/package.zip';
$gitCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/fncontrol-build-update.php') . ' '
    . escapeshellarg($gitBase) . ' ' . escapeshellarg($gitNew) . ' ' . escapeshellarg($gitOut) . ' 2>&1';
exec($gitCmd, $gitLines, $gitRc);
if ($gitRc !== 0) {
    throw new RuntimeException("FAIL git builder exited $gitRc: " . implode("\n", $gitLines));
}
$zg = new ZipArchive();
if ($zg->open($gitOut) !== true) {
    throw new RuntimeException('FAIL cannot open git package');
}
$gitManifest = json_decode((string)$zg->getFromName('manifest.json'), true, 32, JSON_THROW_ON_ERROR);
$zg->close();
$check(($gitManifest['source']['base_commit'] ?? null) === $gitBaseCommit, 'builder_records_base_commit');
$check(($gitManifest['source']['release_commit'] ?? null) === $gitNewCommit, 'builder_records_release_commit');
exec('rm -rf ' . escapeshellarg($gitWork));

// A package with the same or a lower version is not built.
file_put_contents($new . '/VERSION', "1.7.0\n");
exec($cmd, $lines2, $rc2);
$check($rc2 !== 0, 'builder_refuses_non_increasing_version');

foreach (glob($work . '/{,*/,*/*/,*/*/*/}*', GLOB_BRACE) ?: [] as $p) {
    if (is_file($p)) {
        unlink($p);
    }
}
foreach (array_reverse(glob($work . '/*/*/*', GLOB_ONLYDIR) ?: []) as $d) {
    @rmdir($d);
}
foreach (array_reverse(glob($work . '/*/*', GLOB_ONLYDIR) ?: []) as $d) {
    @rmdir($d);
}
foreach (array_reverse(glob($work . '/*', GLOB_ONLYDIR) ?: []) as $d) {
    @rmdir($d);
}
@rmdir($work);
echo "ok v170_update_builder\n";
