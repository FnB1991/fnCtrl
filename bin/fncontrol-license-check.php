<?php

declare(strict_types=1);
/*
 * fnControl online licence check (v1.5.0). Confirms the licence with the supplier's fnAdmin even when nobody is using
 * the system, and installs a renewed/upgraded licence by itself. Required cron (as the site user), every minute:
 *   * * * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-license-check.php >/dev/null 2>&1
 * Prints one line: ok:active | updated:<licence> | error:<reason> | skipped | register:<pending|blocked|activated:<licence>|error:<reason>>
 * 2.10.1: also runs during maintenance; exit 1 on error, 3 when config.php is missing.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
// 2.10.1: the licence check keeps running during maintenance
const FNCONTROL_CLI_MAINTENANCE_OK = true;
require dirname(__DIR__).'/app/core/bootstrap.php';
// tells page requests that cron does the online check, so they stop calling the licence server
try {
    save_setting('license_online_cron_at', (string)time());
} catch (Throwable $e) {
}
$r = license_online_check(true);
// 2.13.0: without a licence the installation registers itself with fnAdmin (which can deliver its licence or block it)
if ($r === 'no-licence') {
    $r = 'register:' . license_register_check(true);
}
echo $r, "\n";
exit(str_starts_with($r, 'error') || str_starts_with($r, 'register:error') ? 1 : 0);
