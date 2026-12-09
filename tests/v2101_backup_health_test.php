<?php

declare(strict_types=1);
/*
 * 2.10.1 (R2): the backup lines of System health, computed by backup_health_checks() from a folder of fixture
 * backup sets (behaviour, no database): scheduled job older than 26 hours, failed / missing / incomplete files
 * archive, 2FA key not in the backups (no encryption key, files off, latest archive without it), healthy sets.
 */
require __DIR__ . '/_harness.php';
require_once dirname(__DIR__) . '/app/core/typed.php';
require_once dirname(__DIR__) . '/app/core/helpers.php';
require_once dirname(__DIR__) . '/app/core/backup_health.php';
$GLOBALS['T'] = require dirname(__DIR__) . '/lang/en.php';

$now = 1_800_000_000;
$ago = static fn (int $ts): string => 'AGO' . ($now - $ts);
$dirs = [];
register_shutdown_function(static function () use (&$dirs): void {
    foreach ($dirs as $d) {
        exec('rm -rf ' . escapeshellarg($d));
    }
});
/**
 * a backup folder with one set per entry: [name base, age in seconds, files manifest part or null = no manifest,
 * archive bytes written (-1 = no archive)]
 * @param list<array{0:string,1:int,2:mixed,3:int}> $sets
 */
$folder = static function (array $sets) use (&$dirs, $now): string {
    $d = sys_get_temp_dir() . '/fnbh-' . bin2hex(random_bytes(4));
    mkdir($d);
    $dirs[] = $d;
    foreach ($sets as [$base, $age, $files, $archBytes]) {
        file_put_contents($d . '/' . $base . '.sql.gz', 'x');
        touch($d . '/' . $base . '.sql.gz', $now - $age);
        if ($files !== null) {
            file_put_contents($d . '/' . $base . '.manifest.json', (string)json_encode(['format' => 2, 'files' => $files]));
        }
        if ($archBytes >= 0) {
            file_put_contents($d . '/' . $base . '.files.tar.gz', str_repeat('a', $archBytes));
        }
    }
    return $d;
};
$row = static function (array $checks, string $labelKey): ?array {
    foreach ($checks as $c) {
        if ($c['label'] === t($labelKey)) {
            return $c;
        }
    }
    return null;
};
$okFiles = static fn (int $bytes, string $key = 'included'): array => ['file' => 'cmr-scheduled-a.files.tar.gz', 'bytes' => $bytes, 'missing' => [], 'totp_key' => $key];

// healthy: scheduled 2 hours ago, complete archive with the key
$d = $folder([['cmr-scheduled-a', 7200, $okFiles(10), 10]]);
$c = backup_health_checks($d, $now, $now - 7200, true, true, 2, $ago);
check('healthy: daily backup job ok', ($row($c, 'health_backup_scheduled')['state'] ?? '') === 'ok');
check('healthy: files archive ok', ($row($c, 'health_backup_files')['state'] ?? '') === 'ok');
check('healthy: 2FA key in backups ok', ($row($c, 'health_totp_key_backup')['state'] ?? '') === 'ok');
check('healthy: manifest complete ok', ($row($c, 'health_backup_complete')['state'] ?? '') === 'ok');

// scheduled job: 26 hours boundary
$c = backup_health_checks($d, $now, $now - 26 * 3600 + 60, true, true, 0, $ago);
check('26 h: one minute before the limit is ok', ($row($c, 'health_backup_scheduled')['state'] ?? '') === 'ok');
$c = backup_health_checks($d, $now, $now - 26 * 3600, true, true, 0, $ago);
check('26 h: at the limit it warns, with the cron hint', ($row($c, 'health_backup_scheduled')['state'] ?? '') === 'warn' && str_contains((string)($row($c, 'health_backup_scheduled')['hint'] ?? ''), 'fncontrol-backup.php'));
$c = backup_health_checks($d, $now, 0, true, true, 0, $ago);
check('never scheduled (optional job not set up): no daily-job line', $row($c, 'health_backup_scheduled') === null);

// files archive failed (manifest records the error) -> error, even though the dump is newer than the limit
$d = $folder([['cmr-scheduled-b', 3600, ['error' => 'No space left on device'], -1], ['cmr-scheduled-a', 90000, $okFiles(10), 10]]);
$c = backup_health_checks($d, $now, $now - 3600, true, true, 1, $ago);
$f = $row($c, 'health_backup_files');
check('failed archive: error state with the reason', ($f['state'] ?? '') === 'error' && str_contains((string)$f['hint'], 'No space left on device'));
check('failed archive: the 2FA key line warns (latest archive has no key)', ($row($c, 'health_totp_key_backup')['state'] ?? '') === 'warn' && ($row($c, 'health_totp_key_backup')['hint'] ?? '') === t('health_totp_key_backup_latest_hint'));

// archive named in the manifest is missing / has another size
$d = $folder([['cmr-scheduled-a', 3600, $okFiles(10), -1]]);
check('archive missing: error', ($row(backup_health_checks($d, $now, $now - 3600, true, true, 0, $ago), 'health_backup_files')['state'] ?? '') === 'error');
$d = $folder([['cmr-scheduled-a', 3600, $okFiles(10), 7]]);
check('archive truncated (other size): error', ($row(backup_health_checks($d, $now, $now - 3600, true, true, 0, $ago), 'health_backup_files')['value'] ?? '') === t('health_backup_files_damaged'));

// referenced files missing on disk when the backup ran
$d = $folder([['cmr-scheduled-a', 3600, ['missing' => ['2026/01/x.jpg', '2026/01/y.jpg']] + $okFiles(10), 10]]);
$f = $row(backup_health_checks($d, $now, $now - 3600, true, true, 0, $ago), 'health_backup_files');
check('missing referenced files: warn with the count', ($f['state'] ?? '') === 'warn' && str_contains((string)$f['value'], '2'));

// no files archive yet (files on): warn; files off: no line
$d = $folder([['cmr-before-migrations-a', 3600, 'not included (database-only backup)', -1]]);
check('files on, no archive yet: warn', ($row(backup_health_checks($d, $now, 0, true, true, 0, $ago), 'health_backup_files')['state'] ?? '') === 'warn');
check('files off: no files-archive line', $row(backup_health_checks($d, $now, 0, false, true, 0, $ago), 'health_backup_files') === null);

// a newer database-only set does not hide the failed archive of the older scheduled set
$d = $folder([['cmr-before-migrations-z', 60, 'not included (database-only backup)', -1], ['cmr-scheduled-b', 3600, ['error' => 'disk'], -1]]);
check('newer database-only set: the failed scheduled archive still shows', ($row(backup_health_checks($d, $now, $now - 3600, true, true, 0, $ago), 'health_backup_files')['state'] ?? '') === 'error');

// 2FA key: no encryption key / files off / no 2FA users
$d = $folder([['cmr-scheduled-a', 3600, $okFiles(10, 'not_included_unencrypted'), 10]]);
$c = backup_health_checks($d, $now, $now - 3600, true, false, 3, $ago);
check('2FA users, no encryption key: warn with the key hint', ($row($c, 'health_totp_key_backup')['hint'] ?? '') === t('health_totp_key_backup_hint'));
$d = $folder([['cmr-scheduled-a', 3600, $okFiles(10), 10]]);
$c = backup_health_checks($d, $now, $now - 3600, false, true, 3, $ago);
check('2FA users, key set, files off: warn with the files-off hint', ($row($c, 'health_totp_key_backup')['state'] ?? '') === 'warn' && ($row($c, 'health_totp_key_backup')['hint'] ?? '') === t('health_totp_key_backup_files_off_hint'));
check('no 2FA users: no 2FA key line', $row(backup_health_checks($d, $now, $now - 3600, false, false, 0, $ago), 'health_totp_key_backup') === null);

// no manifest on the newest set (2.9.3 or interrupted)
$d = $folder([['cmr-scheduled-a', 3600, null, -1]]);
check('no manifest: complete line warns', ($row(backup_health_checks($d, $now, 0, false, false, 0, $ago), 'health_backup_complete')['state'] ?? '') === 'warn');
// empty folder
$d = $folder([]);
$c = backup_health_checks($d, $now, 0, true, false, 0, $ago);
check('empty folder: latest backup warns "never"', ($row($c, 'health_backup_latest')['value'] ?? '') === t('health_never') && ($row($c, 'health_backup_latest')['state'] ?? '') === 'warn');

fn_harness_finish('v2101_backup_health');
