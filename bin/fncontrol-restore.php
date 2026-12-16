<?php

declare(strict_types=1);
/*
 * 2.10.0: checks or restores a database backup. Command line only; there is no restore in the web interface.
 *
 *   php bin/fncontrol-restore.php <backup.sql.gz> --verify-only
 *   php bin/fncontrol-restore.php <backup.sql.gz> [--target-db <database>] [--files <archive.files.tar.gz>]
 *        [--files-dir <storage folder>] [--restore-secrets] [--cleanup] [--yes]
 *
 * <backup.sql.gz> is a plain (decrypted) dump. An encrypted .fncb file is refused: decrypt it on the computer that
 * holds the private key (bin/fncontrol-backup-decrypt.php) and copy the .sql.gz here. The manifest
 * (<name>.manifest.json), when it is next to the dump, is checked too.
 *
 * --target-db  the database to restore into. Default: the database in config.php. Host, port, user and password
 *              always come from config.php; that user needs rights on the target database. The target must be EMPTY
 *              (no tables): the tool never drops or overwrites anything. Use a separate empty database for a
 *              rehearsal; the live database is not touched then.
 * --files      the files archive of the same set (decrypted): shipment photos, POD signatures and documents, logos.
 * --files-dir  where to put them: a storage/ folder. Default: this installation's storage/. Nothing is overwritten
 *              (an identical file is skipped). For a rehearsal use an empty scratch folder.
 * --restore-secrets  also restore the 2FA key (storage/secrets/totp.key) when the archive holds it (encrypted sets
 *              only); an existing different key is never replaced.
 * --cleanup    2.10.1: when the restore fails, drop the tables this run created (and only those), so the target is
 *              empty again and the restore can be retried. Without it a failed restore leaves the partly loaded
 *              tables for inspection.
 * When the target is the database in config.php, maintenance mode must be on (storage/updates/maintenance.flag).
 * Format-1 backups (fnCtrl 2.9.3 and older) are restored too: foreign key checks off, non-strict sql_mode, utf8mb4,
 * and the history triggers re-created from sql/schema.sql.
 *
 * Exit codes: 0 OK, 1 failed (see the report), 2 usage, 3 refused (precondition). A JSON report is written to
 * storage/logs/restore-<stamp>.json.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
$root = dirname(__DIR__);
require $root . '/app/core/typed.php';
require $root . '/app/core/db.php';
require $root . '/app/core/restore.php';
if (!function_exists('t')) {
    /** @param array<string,string> $vars */
    function t(string $key, array $vars = []): string
    {
        return $key;
    }
}

$args = $argv ?? [];
array_shift($args);
$file = '';
$verifyOnly = false;
$yes = false;
$target = null;
$filesArchive = '';
$filesDir = $root . '/storage';
$restoreSecrets = false;
$cleanup = false;
for ($i = 0; $i < count($args); $i++) {
    $a = (string)$args[$i];
    if ($a === '--verify-only') {
        $verifyOnly = true;
    } elseif ($a === '--yes') {
        $yes = true;
    } elseif ($a === '--target-db') {
        $target = (string)($args[++$i] ?? '');
    } elseif ($a === '--files') {
        $filesArchive = (string)($args[++$i] ?? '');
    } elseif ($a === '--files-dir') {
        $filesDir = rtrim((string)($args[++$i] ?? ''), '/');
    } elseif ($a === '--restore-secrets') {
        $restoreSecrets = true;
    } elseif ($a === '--cleanup') {
        $cleanup = true;
    } elseif (str_starts_with($a, '--target-db=')) {
        $target = substr($a, 12);
    } elseif ($file === '' && !str_starts_with($a, '--')) {
        $file = $a;
    } else {
        fwrite(STDERR, "Unknown option: {$a}\n");
        exit(2);
    }
}
if ($file === '' || ($target !== null && preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $target) !== 1)) {
    fwrite(STDERR, "Usage: php bin/fncontrol-restore.php <backup.sql.gz> --verify-only\n       php bin/fncontrol-restore.php <backup.sql.gz> [--target-db <empty database>] [--files <archive>] [--files-dir <dir>] [--restore-secrets] [--cleanup] [--yes]\n");
    exit(2);
}

/** @param array<mixed> $r */
$print = static function (array $r): void {
    foreach (to_str_list($r['warnings'] ?? []) as $w) {
        echo 'warning: ', $w, "\n";
    }
    foreach (to_str_list($r['errors'] ?? []) as $e) {
        echo 'error: ', $e, "\n";
    }
};
$writeReport = static function (array $r) use ($root): string {
    $dir = $root . '/storage/logs';
    $path = $dir . '/restore-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.json';
    if (is_dir($dir) && @file_put_contents($path, (string)json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false) {
        @chmod($path, 0640);
        return $path;
    }
    return '';
};

$check = restore_verify($file);
echo 'Backup: ', basename($file), ' (format ', $check['format'], ', ', count($check['tables']), ' tables, ', array_sum($check['tables']), ' rows, ', count($check['triggers']), ' triggers', $check['manifest'] ? ', manifest checked' : '', ")\n";
if ($filesArchive !== '' && !is_file($filesArchive)) {
    $check['errors'][] = 'files archive not found: ' . $filesArchive;
    $check['ok'] = false;
}
if ($verifyOnly || !$check['ok']) {
    $print($check);
    echo $check['ok'] ? "VERIFY OK\n" : "VERIFY FAILED\n";
    exit($check['ok'] ? 0 : 1);
}

if (!is_file($root . '/config.php')) {
    fwrite(STDERR, "config.php not found: the database connection settings come from it\n");
    exit(3);
}
$GLOBALS['CONFIG'] = to_arr(require $root . '/config.php');
$live = to_str(to_arr(to_arr($GLOBALS['CONFIG'])['db'] ?? [])['name'] ?? '');
$targetDb = $target ?? $live;
if ($targetDb === $live && !is_file($root . '/storage/updates/maintenance.flag')) {
    fwrite(STDERR, "Refused: the target is the live database ({$live}) and maintenance mode is off. Create storage/updates/maintenance.flag first, or restore into a separate empty database with --target-db.\n");
    exit(3);
}
try {
    $pdo = db_connect_new($targetDb);
} catch (Throwable $e) {
    fwrite(STDERR, "Cannot connect to database {$targetDb}: " . $e->getMessage() . "\n");
    exit(3);
}
$tables = to_int(pdo_query($pdo, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn());
if ($tables > 0) {
    fwrite(STDERR, "Refused: database {$targetDb} is not empty ({$tables} tables). Restore only into an empty database.\n");
    exit(3);
}
if (!$yes) {
    echo "Restore into database {$targetDb}" . ($targetDb === $live ? ' (the live database of this installation)' : '') . "? Type yes: ";
    $answer = trim((string)fgets(STDIN));
    if ($answer !== 'yes') {
        echo "Cancelled\n";
        exit(3);
    }
}
$report = restore_database($pdo, $file);
if ($report['ok'] && $filesArchive !== '') {
    $f = restore_files($filesArchive, $filesDir, $restoreSecrets, restore_manifest_for($file));
    $report['files'] = ['archive' => basename($filesArchive), 'dir' => $filesDir, 'restored' => $f['restored'], 'skipped_identical' => $f['skipped_identical']];
    $report['errors'] = array_merge($report['errors'], $f['errors']);
    $report['warnings'] = array_merge($report['warnings'], $f['warnings']);
    $report['ok'] = $f['ok'];
    echo 'Files restored: ', $f['restored'], ' (already present with the same content, skipped: ', $f['skipped_identical'], ")\n";
} elseif ($report['ok']) {
    $m = restore_manifest_for($file);
    if (is_array($m) && is_array($m['files'] ?? null) && isset($m['files']['file'])) {
        $report['warnings'][] = 'this set has a files archive (' . to_str($m['files']['file']) . '); restore it with --files';
    }
}
if (!$report['ok'] && $cleanup && $report['created_tables'] !== []) {
    $c = restore_cleanup($pdo, $report['created_tables']);
    $report['cleanup'] = $c;
    $report['errors'] = array_merge($report['errors'], $c['errors']);
    echo 'Cleanup: ', count($c['dropped']), ' tables created by this run dropped', $c['errors'] === [] ? '' : ' (with errors)', "\n";
}
$report['target_db'] = $targetDb;
$report['backup'] = basename($file);
$report['finished_at'] = gmdate('Y-m-d\TH:i:s\Z');
$print($report);
$json = $writeReport($report);
$cleaned = isset($report['cleanup']) && $report['cleanup']['errors'] === [];
echo $report['ok'] ? "RESTORE OK ({$report['statements']} statements" . ($report['triggers_recreated'] > 0 ? ", {$report['triggers_recreated']} triggers re-created" : '') . ")\n" : ($cleaned ? "RESTORE FAILED - the tables this run created were dropped; the target is empty again\n" : "RESTORE INCOMPLETE - do not use this database; drop it (or run again with --cleanup) and try again\n");
if ($json !== '') {
    echo 'Report: ', $json, "\n";
}
exit($report['ok'] ? 0 : 1);
