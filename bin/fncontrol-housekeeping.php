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
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
require dirname(__DIR__).'/app/core/bootstrap.php';
if (in_array('--webhooks', $argv ?? [], true)) {
    echo 'Webhook deliveries sent: ' . webhook_deliver_due(200) . "\n";
    exit(0);
}
privacy_housekeeping();
api_housekeeping();
// 2.9.0: proof-of-delivery records and delivery files are kept 2 years
echo 'Proof-of-delivery records removed: ' . pod_purge_old() . "\n";
save_setting('privacy_housekeeping_at', (string)time());
echo "Privacy housekeeping done\n";
