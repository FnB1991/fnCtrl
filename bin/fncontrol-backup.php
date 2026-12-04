<?php
declare(strict_types=1);
/*
 * 2.3.0 (M4): optional scheduled database backup. Writes storage/backups/cmr-scheduled-<date>.sql.gz, encrypted to
 * the backup public key when one is set in General Settings (.fncb), and removes backups past their retention
 * (the newest three are always kept). The hosting panel's own backups stay the main copy; this one is for a quick
 * restore of fnCtrl alone. Suggested cron (as the site user), once a day:
 *   40 2 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-backup.php >/dev/null 2>&1
 * Prints the file name, or "error: <reason>" with exit code 1.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }
require dirname(__DIR__).'/app/core/bootstrap.php';
require_once dirname(__DIR__).'/app/core/migrations.php';
try {
    echo migration_backup('scheduled', 'cli'), "\n";
    save_setting('backup_scheduled_at', (string)time());
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
    exit(1);
}
