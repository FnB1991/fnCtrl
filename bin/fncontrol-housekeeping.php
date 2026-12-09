<?php

declare(strict_types=1);
/*
 * fnControl privacy housekeeping (v1.2.7-pl22). Applies the retention rules even on days nobody uses the system:
 * login attempts after 30 days, expired "remember this computer" devices, history IP addresses after 90 days.
 * Suggested cron (as the site user), once a day:
 *   17 3 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-housekeeping.php
 * 2.8.0: also removes old API rate-limit rows, old webhook deliveries and expired password links, and sends webhook
 * deliveries that are waiting for a retry. With --webhooks it only sends those (suggested every 5 minutes when the
 * webhook is used):
 *   0-59/5 * * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-housekeeping.php --webhooks
 * 2.10.0: --check-files lists missing and orphan shipment files without changing anything.
 * 2.10.1: during maintenance only --check-files runs; everything else exits 4 (skipped, reason on stderr). Without
 * config.php: exit 3.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
// 2.10.1: housekeeping runs during maintenance but skips everything that deletes or sends (see below)
const FNCONTROL_CLI_MAINTENANCE_OK = true;
require dirname(__DIR__).'/app/core/bootstrap.php';
// 2.10.0: --check-files lists rows whose file is missing and files no row refers to (changes nothing)
if (in_array('--check-files', $argv ?? [], true)) {
    $missing = shipment_files_missing();
    $orphans = shipment_files_orphan_sweep(true);
    echo 'Rows whose file is missing: ' . count($missing) . "\n";
    foreach ($missing as $m) {
        echo '  missing  ' . $m . "\n";
    }
    echo 'Files no row refers to (older than a day): ' . count($orphans['moved']) . "\n";
    foreach ($orphans['moved'] as $o) {
        echo '  orphan   ' . $o . "\n";
    }
    exit($missing === [] ? 0 : 1);
}
// 2.10.1: during maintenance (an update is running) nothing is deleted, moved or sent: no orphan sweep, no POD or
// privacy purge, no webhook delivery. Exit 4 and the reason on stderr, so cron monitoring does not read it as done.
if (maintenance_active()) {
    fwrite(STDERR, "skipped: maintenance mode is on; housekeeping (purges, orphan sweep, webhook delivery) does not run during maintenance. It runs again at its next scheduled time (exit 4)\n");
    exit(4);
}
if (in_array('--webhooks', $argv ?? [], true)) {
    echo 'Webhook deliveries sent: ' . webhook_deliver_due(200) . "\n";
    exit(0);
}
privacy_housekeeping();
api_housekeeping();
// 2.9.0: proof-of-delivery records and delivery files are kept 2 years
echo 'Proof-of-delivery records removed: ' . pod_purge_old() . "\n";
// 2.11.0 (O3): loading photos are kept 365 days (row first, then the file)
$photos = loading_photos_purge_old();
echo 'Loading photos removed (older than ' . LOADING_PHOTOS_RETENTION_DAYS . ' days): ' . $photos['removed'] . ($photos['file_errors'] > 0 ? ', files that could not be deleted: ' . $photos['file_errors'] . ' (see the server log)' : '') . "\n";
// 2.10.0: files without a row go to quarantine (storage/shipment-files/.orphaned/<date>/) for 30 days
$sweep = shipment_files_orphan_sweep();
echo 'Orphan files moved to quarantine: ' . count($sweep['moved']) . ', quarantine folders deleted: ' . $sweep['quarantine_deleted'] . "\n";
save_setting('privacy_housekeeping_at', (string)time());
echo "Privacy housekeeping done\n";
