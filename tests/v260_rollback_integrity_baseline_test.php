<?php

declare(strict_types=1);

// 2.6.0: after a verified rollback the Integrity page compares the files with the RESTORED version's baseline.
// Runs the real update_restore_integrity_baseline() from a copy of system_updates.php in a disposable installation.
require __DIR__ . '/_harness.php';
$repo = dirname(__DIR__);
$root = sys_get_temp_dir() . '/fn-baseline-' . bin2hex(random_bytes(4));
mkdir($root . '/app/core', 0777, true);
mkdir($root . '/storage/updates', 0777, true);
copy($repo . '/app/core/system_updates.php', $root . '/app/core/system_updates.php');
copy($repo . '/app/core/typed.php', $root . '/app/core/typed.php');
if (!function_exists('t')) {
    function t(string $k, array $v = []): string
    {
        return $k;
    }
}
require $root . '/app/core/system_updates.php';
$u = $root . '/storage/updates/';

// 1. the restored version has its own baseline: it becomes current again
file_put_contents($u . 'CHECKSUMS-2.5.0.sha256', "aaa  app/a.php\n");
file_put_contents($u . 'CHECKSUMS-2.6.0.sha256', "bbb  app/a.php\n");
copy($u . 'CHECKSUMS-2.6.0.sha256', $u . 'CHECKSUMS.sha256');
update_restore_integrity_baseline('2.5.0', '2.6.0');
check('restored version baseline is current again', (string)file_get_contents($u . 'CHECKSUMS.sha256') === "aaa  app/a.php\n");
check('no temporary file left', !is_file($u . 'CHECKSUMS.sha256.tmp'));

// 2. no baseline for the restored version (installed by the installer): the rolled-back version's baseline is removed
unlink($u . 'CHECKSUMS-2.5.0.sha256');
copy($u . 'CHECKSUMS-2.6.0.sha256', $u . 'CHECKSUMS.sha256');
update_restore_integrity_baseline('2.5.0', '2.6.0');
check('baseline of the rolled-back version removed when the restored version has none', !is_file($u . 'CHECKSUMS.sha256'));

// 3. a current baseline that does not belong to the rolled-back version is left alone
file_put_contents($u . 'CHECKSUMS.sha256', "ccc  app/a.php\n");
update_restore_integrity_baseline('2.5.0', '2.6.0');
check('an unrelated current baseline is never deleted', is_file($u . 'CHECKSUMS.sha256'));

// 4. a version text with path characters is never used in a file name
file_put_contents($u . 'CHECKSUMS.sha256', "bbb  app/a.php\n");
update_restore_integrity_baseline('../../x', '2.6.0');
check('unsafe version text ignored (falls back to removal rule only)', !is_file($root . '/x.sha256'));

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($root);
fn_harness_finish('v260_rollback_integrity_baseline_test');
