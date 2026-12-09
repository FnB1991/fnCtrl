<?php

declare(strict_types=1);
/*
 * optional scheduled database backup. Writes storage/backups/cmr-scheduled-<date>.sql.gz, encrypted to
 * the backup public key when one is set in General Settings (.fncb), and removes backups past their retention
 * (the newest three are always kept). The hosting panel's own backups stay the main copy; this one is for a quick
 * restore of fnCtrl alone. Suggested cron (as the site user), once a day:
 *   40 2 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-backup.php >/dev/null 2>&1
 * 2.10.0: the set also holds a manifest and, when "Include shipment files in scheduled backups" is on (default), a
 * files archive (photos, POD signatures and documents, logos; the 2FA key only when the set is encrypted).
 * Prints the file name; exit 0 OK, 1 error, 2 database saved but the files archive failed, 3 config.php missing.
 * 2.10.1: also runs during maintenance (an update); retention is then left for the next run (note on stderr).
 *   php bin/fncontrol-backup.php --verify <backup.sql.gz>   checks a plain backup without a database
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
// 2.10.1: backups keep running during maintenance (retention is not applied then)
const FNCONTROL_CLI_MAINTENANCE_OK = true;
require dirname(__DIR__).'/app/core/bootstrap.php';
require_once dirname(__DIR__).'/app/core/migrations.php';
// 2.10.0: --verify <file.sql.gz> checks a plain backup (end marker, manifest hashes and row counts); the database is not read
if (($argv[1] ?? '') === '--verify') {
    require_once dirname(__DIR__).'/app/core/restore.php';
    $r = restore_verify((string)($argv[2] ?? ''));
    foreach ([...$r['warnings'], ...$r['errors']] as $line) {
        echo $line, "\n";
    }
    echo $r['ok'] ? "VERIFY OK\n" : "VERIFY FAILED\n";
    exit($r['ok'] ? 0 : 1);
}
try {
    echo migration_backup('scheduled', 'cli'), "\n";
    save_setting('backup_scheduled_at', (string)time());
    if (backup_last_prune_skipped()) {
        fwrite(STDERR, "note: maintenance mode is on; the backup was written, old backups were not removed (retention runs with the next backup after maintenance)\n");
    }
    // 2.10.0: the database dump is complete, but the files archive failed: exit 2 so cron monitoring can tell
    if (function_exists('backup_last_files_error') && backup_last_files_error() !== '') {
        fwrite(STDERR, 'warning: files not backed up: ' . backup_last_files_error() . "\n");
        exit(2);
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
    exit(1);
}
