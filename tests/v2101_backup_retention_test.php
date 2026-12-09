<?php

declare(strict_types=1);
/*
 * 2.10.1 (R3/O4): retention of shipment files archives (14 days, the newest one always kept) on a folder of fixture
 * backup sets (behaviour, no database): boundaries, database dumps keep their own retention, unrelated files stay,
 * nothing is removed during maintenance; and the free-space estimate of the files archive.
 */
require __DIR__ . '/_harness.php';
require_once dirname(__DIR__) . '/app/core/typed.php';
require_once dirname(__DIR__) . '/app/core/helpers.php';
require_once dirname(__DIR__) . '/app/core/backup_crypto.php';
// maintenance_active() lives in auth.php (needs the database); a stand-in switched by the test
$GLOBALS['TEST_MAINTENANCE'] = false;
function maintenance_active(): bool
{
    return $GLOBALS['TEST_MAINTENANCE'] === true;
}

$now = 1_800_000_000;
$day = 86400;
$dirs = [];
register_shutdown_function(static function () use (&$dirs): void {
    foreach ($dirs as $d) {
        exec('rm -rf ' . escapeshellarg($d));
    }
});
/** @param array<string,int> $files name => age in seconds */
$folder = static function (array $files) use (&$dirs, $now): string {
    $d = sys_get_temp_dir() . '/fnbr-' . bin2hex(random_bytes(4));
    mkdir($d);
    $dirs[] = $d;
    foreach ($files as $name => $age) {
        file_put_contents($d . '/' . $name, 'x');
        touch($d . '/' . $name, $now - $age);
    }
    return $d;
};
$set = static function (string $id, int $age, bool $archive = true, bool $enc = false): array {
    $base = 'cmr-scheduled-' . $id;
    $f = [$base . '.sql.gz' . ($enc ? '.fncb' : '') => $age, $base . '.manifest.json' => $age];
    if ($archive) {
        $f[$base . '.files.tar.gz' . ($enc ? '.fncb' : '')] = $age;
    }
    return $f;
};
$present = static fn (string $d, string $name): bool => is_file($d . '/' . $name);

// boundaries: newest (1 day), 14 days minus a second (kept), exactly 14 days (removed), 20 days (removed)
$d = $folder($set('a', $day) + $set('b', 14 * $day - 1) + $set('c', 14 * $day) + $set('d', 20 * $day, true, true) + ['unrelated.tar.gz' => 400 * $day, 'cmr-scheduled-x.files.tar.gz.partial' => 3600]);
$removed = backup_prune($d, 30, $now);
check('14 days: no database dump removed (all within the 30-day database retention)', $removed === 0 && $present($d, 'cmr-scheduled-c.sql.gz') && $present($d, 'cmr-scheduled-d.sql.gz.fncb'));
check('14 days: archive 1 day old kept', $present($d, 'cmr-scheduled-a.files.tar.gz'));
check('14 days: archive one second younger than 14 days kept', $present($d, 'cmr-scheduled-b.files.tar.gz'));
check('14 days: archive exactly 14 days old removed', !$present($d, 'cmr-scheduled-c.files.tar.gz'));
check('14 days: encrypted archive 20 days old removed', !$present($d, 'cmr-scheduled-d.files.tar.gz.fncb'));
check('14 days: the manifests of those sets stay (the database part is still restorable)', $present($d, 'cmr-scheduled-c.manifest.json') && $present($d, 'cmr-scheduled-d.manifest.json'));
check('unrelated files and a young .partial are never removed', $present($d, 'unrelated.tar.gz') && $present($d, 'cmr-scheduled-x.files.tar.gz.partial'));

// the newest archive is the only copy of the files: always kept, however old
$d = $folder($set('old', 100 * $day) + $set('older', 120 * $day) + $set('newdb', $day, false));
backup_prune($d, 365, $now);
check('only copy: the newest archive (100 days) is kept although older than 14 days', $present($d, 'cmr-scheduled-old.files.tar.gz'));
check('only copy: an older archive (120 days) is removed', !$present($d, 'cmr-scheduled-older.files.tar.gz'));
check('only copy: a newer database-only set does not count as a files copy', $present($d, 'cmr-scheduled-newdb.sql.gz'));

// database retention unchanged: 31-day-old dumps go (newest three kept) and take their archive with them
$d = $folder($set('n1', $day) + $set('n2', 2 * $day) + $set('n3', 3 * $day) + $set('o1', 31 * $day));
$removed = backup_prune($d, 30, $now);
check('database retention: the 31-day dump past the newest three is removed with its companions', $removed === 1 && !$present($d, 'cmr-scheduled-o1.sql.gz') && !$present($d, 'cmr-scheduled-o1.manifest.json') && !$present($d, 'cmr-scheduled-o1.files.tar.gz'));
check('database retention: the newest three stay', $present($d, 'cmr-scheduled-n3.sql.gz') && $present($d, 'cmr-scheduled-n3.files.tar.gz'));

// maintenance: nothing removed at all
$d = $folder($set('a', $day) + $set('c', 15 * $day) + $set('n2', 2 * $day) + $set('n3', 3 * $day) + $set('o1', 40 * $day));
$GLOBALS['TEST_MAINTENANCE'] = true;
$r1 = backup_prune($d, 30, $now);
$r2 = backup_prune_files_archives($d, $now);
$GLOBALS['TEST_MAINTENANCE'] = false;
check('maintenance: no dump and no archive removed', $r1 === 0 && $r2 === 0 && $present($d, 'cmr-scheduled-o1.sql.gz') && $present($d, 'cmr-scheduled-c.files.tar.gz'));
check('after maintenance: retention applies again', backup_prune($d, 30, $now) === 1 && !$present($d, 'cmr-scheduled-c.files.tar.gz'));

// a symbolic link named like an archive is never followed or removed
$d = $folder($set('a', $day));
$target = $folder(['keep.bin' => 0]) . '/keep.bin';
symlink($target, $d . '/cmr-scheduled-z.files.tar.gz');
touch($d . '/cmr-scheduled-a.files.tar.gz', $now - $day);
backup_prune_files_archives($d, $now + 30 * $day);
check('symlink: neither the link nor its target removed', is_link($d . '/cmr-scheduled-z.files.tar.gz') && is_file($target));

fn_harness_finish('v2101_backup_retention');
