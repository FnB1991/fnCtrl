<?php

declare(strict_types=1);
/*
 * fnControl privacy housekeeping (v1.2.7-pl22). Applies the retention rules even on days nobody uses the system:
 * login attempts after 30 days, expired "remember this computer" devices, history IP addresses after 90 days.
 * Suggested cron (as the site user), once a day:
 *   17 3 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-housekeeping.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
require dirname(__DIR__).'/app/core/bootstrap.php';
privacy_housekeeping();
save_setting('privacy_housekeeping_at', (string)time());
echo "Privacy housekeeping done\n";
