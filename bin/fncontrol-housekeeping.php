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
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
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
if (in_array('--webhooks', $argv ?? [], true)) {
    echo 'Webhook deliveries sent: ' . webhook_deliver_due(200) . "\n";
    exit(0);
}
privacy_housekeeping();
api_housekeeping();
// 2.9.0: proof-of-delivery records and delivery files are kept 2 years
echo 'Proof-of-delivery records removed: ' . pod_purge_old() . "\n";
// 2.10.0: files without a row go to quarantine (storage/shipment-files/.orphaned/<date>/) for 30 days
$sweep = shipment_files_orphan_sweep();
echo 'Orphan files moved to quarantine: ' . count($sweep['moved']) . ', quarantine folders deleted: ' . $sweep['quarantine_deleted'] . "\n";
save_setting('privacy_housekeeping_at', (string)time());
echo "Privacy housekeeping done\n";
