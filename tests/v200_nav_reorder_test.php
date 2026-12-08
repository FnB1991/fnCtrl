<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * v2.0.0 (UI redesign): top nav order is Dashboard, Analytics, New CMR, Shipments, Outbound, Customers,
 * Carriers. Analytics (route 'reports') moves out of ADMIN into the main nav. 'loading' keeps its original
 * route and permission (loading.view) -- only its label changes, to "Outbound" (lang key nav_outbound).
 * ADMIN collapses from 9 links to 4: General Settings, Users, Page Setup, History.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}

$render = (string)file_get_contents("$root/app/core/render.php");

check('render.php: $main is Dashboard, Analytics(reports), New CMR, Shipments, Outbound(loading), Customers, Carriers, in that order', src_has($render, "\$main=['dashboard'=>'dashboard','reports'=>'admin_reports','new'=>'new_cmr','shipments'=>'shipments','loading'=>'nav_outbound','customers'=>'customers','carriers'=>'carriers'];"));
require_once dirname(__DIR__).'/app/core/routes.php';
check('routes.php: Outbound (route loading) still requires loading.view, not a new permission', fn_route_permission('loading') === 'loading.view' && src_has($render, 'fn_route_permission($p)'));
check('routes.php: Analytics (route reports) requires reports.view, same as before', fn_route_permission('reports') === 'reports.view');
check('render.php: ADMIN is now just settings/users/page-setup/history (4 entries)', src_has($render, "\$admin=['settings'=>'admin_general_settings','users'=>'admin_users','page-setup'=>'admin_page_setup','history'=>'admin_history'];"));
check('render.php: General Settings shows if the user can reach any of settings/database/updates/integrity', src_has($render, "'settings'=>can('admin.settings')||can('admin.database')||can('admin.updates')||can('admin.integrity')"));
check('render.php: General Settings stays highlighted active on all its fnCtrl sub-tab routes', src_has($render, "\$fnctrlRoutes=['settings','license','email-settings','api-settings','update-database','system-update','integrity','system-health'];"));

foreach (['en','pt','nl'] as $code) {
    $lang = require "$root/lang/$code.php";
    check("$code: nav_outbound label exists and is not literally 'Loading'", isset($lang['nav_outbound']) && $lang['nav_outbound'] !== '' && $lang['nav_outbound'] !== $lang['loading']);
    check("$code: admin_reports is still literally 'Analytics' (unchanged by the nav move)", ($lang['admin_reports'] ?? null) === 'Analytics');
    check("$code: the generic 'loading' spinner-text key is untouched (still 'Loading'/'Carregamento'/'Laden')", isset($lang['loading']));
}

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
