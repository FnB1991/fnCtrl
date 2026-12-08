<?php

declare(strict_types=1);
$keys = ['dashboard_shipments_created','dashboard_pallets_created','dashboard_today','dashboard_week','dashboard_month','dashboard_cancelled_month','dashboard_overdue_title','dashboard_no_overdue','dashboard_days','dashboard_top_customers','dashboard_top_carriers','dashboard_shipments','dashboard_activity_14_days','dashboard_created','dashboard_loaded','login_rate_delay','user_rules_text','role_admin','role_operator','role_viewer'];
$failed = 0;
foreach (['en','pt','nl'] as $lang) {
    $translations = require dirname(__DIR__).'/lang/'.$lang.'.php';
    foreach ($keys as $key) {
        if (!isset($translations[$key]) || $translations[$key] === '') {
            fwrite(STDERR, "FAIL $lang missing $key\n");
            $failed++;
        }
    }
    echo 'OK '.$lang.' '.count($keys).' dashboard/login/role keys'."\n";
}
exit($failed === 0 ? 0 : 1);
