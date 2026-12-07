<?php

declare(strict_types=1);

/*
 * 2.0 (A-03): update_check_base() refuses a package unless the installation is exactly the release the package was
 * built from: every base file present with its hash (including files the package does not touch). Each case builds a
 * disposable installation in the system temporary directory.
 */

if (!function_exists('t')) {
    function t(string $key, array $params = []): string
    {
        return $key . ($params ? ' ' . json_encode($params) : '');
    }
}
require_once dirname(__DIR__) . '/app/core/system_updates.php';

$tmp = sys_get_temp_dir() . '/fn_base_' . bin2hex(random_bytes(4));
mkdir($tmp . '/app', 0777, true);
file_put_contents($tmp . '/app/a.php', "<?php // A\n");
file_put_contents($tmp . '/app/gone.php', "<?php // gone\n");
file_put_contents($tmp . '/app/keep.php', "<?php // untouched by the package\n");
$shaKeep = hash_file('sha256', $tmp . '/app/keep.php');
$shaA = hash_file('sha256', $tmp . '/app/a.php');
$shaGone = hash_file('sha256', $tmp . '/app/gone.php');

$manifest = static function (array $base, array $files = [], array $delete = []) use ($shaA): array {
    return ['app' => 'fnControl', 'version' => '2.0.0', 'requires' => '1.7.0', 'format' => 2,
        'files' => $files, 'delete' => $delete, 'migrations' => [], 'base' => $base];
};
$expectRejected = static function (string $label, callable $fn, string $prefix): void {
    try {
        $fn();
    } catch (RuntimeException $e) {
        if (str_starts_with($e->getMessage(), $prefix)) {
            echo "ok $label\n";
            return;
        }
        throw new RuntimeException("FAIL $label: wrong error " . $e->getMessage());
    }
    throw new RuntimeException("FAIL $label: package was accepted");
};

// 1. exact base (replaced, deleted and untouched files): accepted
$good = $manifest(
    ['app/a.php' => $shaA, 'app/gone.php' => $shaGone, 'app/keep.php' => $shaKeep],
    [['path' => 'app/a.php', 'sha256' => str_repeat('0', 64)]],
    ['app/gone.php']
);
update_check_base($good, $tmp);
echo "ok base_exact_accepted\n";

// 2. a replaced file was changed locally: refused before anything is touched
file_put_contents($tmp . '/app/a.php', "<?php // edited on the server\n");
$expectRejected('base_mismatch_refused', static fn () => update_check_base($good, $tmp), 'err_base_mismatch');
file_put_contents($tmp . '/app/a.php', "<?php // A\n");

// 3. a file the package creates already exists locally and is not declared as base
file_put_contents($tmp . '/app/new.php', "<?php // stray\n");
$stray = $manifest([], [['path' => 'app/new.php', 'sha256' => str_repeat('1', 64)]]);
$expectRejected('stray_new_file_refused', static fn () => update_check_base($stray, $tmp), 'err_base_missing');
unlink($tmp . '/app/new.php');

// 4. a deleted file has no declared base hash
$noBaseDelete = $manifest([], [], ['app/gone.php']);
$expectRejected('delete_without_base_refused', static fn () => update_check_base($noBaseDelete, $tmp), 'err_base_missing');

// 5. a file the package does NOT touch was changed on the server: refused (a hotfix is not hidden)
file_put_contents($tmp . '/app/keep.php', "<?php // hotfix on the server\n");
$expectRejected('untouched_file_changed_refused', static fn () => update_check_base($good, $tmp), 'err_base_mismatch');
file_put_contents($tmp . '/app/keep.php', "<?php // untouched by the package\n");
update_check_base($good, $tmp);
echo "ok untouched_file_restored_accepted\n";

// 6. a base file that is missing on the server is refused
unlink($tmp . '/app/gone.php');
$expectRejected('missing_base_file_refused', static fn () => update_check_base($good, $tmp), 'err_base_mismatch');

array_map('unlink', glob($tmp . '/app/*') ?: []);
rmdir($tmp . '/app');
rmdir($tmp);
echo "ok v170_update_base\n";
