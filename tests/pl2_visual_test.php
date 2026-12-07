<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$css = file_get_contents($root.'/public/assets/app.css');
$ship = file_get_contents($root.'/app/views/shipments.php');
$detail = file_get_contents($root.'/app/views/detail.php');
$dashboard = file_get_contents($root.'/app/views/dashboard.php');
$checks = [];
$check = static function (string $name, bool $ok) use (&$checks): void {
    $checks[$name] = $ok;
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
};
$check('desktop chart mobile SVG hidden with matching specificity', src_has($css, '.dashboard-chart svg.dashboard-chart-mobile{display:none}'));
$check('mobile breakpoint hides wide and shows mobile SVG with matching specificity', src_has($css, '.dashboard-chart svg.dashboard-chart-wide{display:none}') && src_has($css, '.dashboard-chart svg.dashboard-chart-mobile{display:block}'));
$check('shipment SH column uses 12 percent and no-wrap', src_has($css, '.shipments-table th:nth-child(1),.shipments-table td:nth-child(1){width:12%}') && src_has($css, '.shipments-table td:nth-child(1) .sh-link{white-space:nowrap}'));
$check('shipment date column uses 12 percent and keeps date cells together', src_has($css, '.shipments-table th:nth-child(6),.shipments-table td:nth-child(6){width:12%}') && src_has($css, '.shipments-table td:nth-child(6) .date-cell{white-space:nowrap}'));
$check('shipment customer uses 22 percent and references wrap between values', src_has($css, '.shipments-table th:nth-child(2),.shipments-table td:nth-child(2){width:22%}') && src_has($css, '.shipment-ref-list>span{display:block;overflow-wrap:break-word;word-break:normal}'));
$desktopStart = src_pos($css, '@media(min-width:900px){');
$desktopEnd = $desktopStart === false ? false : src_pos($css, "\n}", $desktopStart);
$desktopRules = $desktopStart !== false && $desktopEnd !== false ? substr($css, $desktopStart, $desktopEnd - $desktopStart + 2) : '';
$cssWithoutDesktop = $desktopStart !== false && $desktopEnd !== false ? substr_replace($css, '', $desktopStart, $desktopEnd - $desktopStart + 2) : $css;
$check('fixed layouts and percentage widths are desktop-only', src_has($desktopRules, '#loading-table{width:100%;min-width:0!important;table-layout:fixed}') && src_has($desktopRules, '.shipments-table{width:100%;min-width:0!important;table-layout:fixed}') && src_has($desktopRules, '.users-table{width:100%;table-layout:fixed}') && !preg_match('/(?:#loading-table|\.shipments-table|\.users-table)\{[^}]*table-layout:fixed/', $cssWithoutDesktop));
$check('mobile loading and shipment cells reset to full width', src_has($css, '.shipments-table td,#loading-table td{width:100%!important;min-width:0!important}') && src_has($css, '#loading-table{table-layout:auto}'));
$check('cancelled shipment shows only cancelled pill in shipments', src_has($ship, 'if($r[\'cmr_status\']===\'Cancelled\')') && src_has($ship, "t('status_cancelled')"));
$check('cancelled detail omits loading-status card', src_has($detail, 'if($s[\'cmr_status\']===\'Cancelled\')') && src_has($detail, "t('status_cancelled')") && src_has($detail, "t('loading_status')"));
$check('dashboard recent list gives cancelled shipment one cancelled pill', src_has($dashboard, '$status=$r[\'cmr_status\']===\'Cancelled\'?\'cancelled\':strtolower($r[\'loading_status\'])'));
$check('top-five numeric headings and cells right aligned with spacing', src_has($css, '.dashboard-ranking-table th:not(:first-child),.dashboard-ranking-table td:not(:first-child){width:96px;padding-left:12px;text-align:right;white-space:nowrap'));
$check('normal buttons use 44px token and small buttons use 36px token', src_has($css, 'button:not(.icon-btn),.btn{height:var(--control-h);min-height:var(--control-h)') && src_has($css, '.btn-sm,button.small,button.btn-sm'));
$check('dashboard seven-day array_slice retains strict-types-safe null length', src_has($dashboard, 'array_slice($chart,-7,null,true)'));
$failed = array_keys($checks,false);
echo "\n".count($checks)." PL2 visual checks, ".count($failed)." failures.\n";
exit($failed ? 1 : 0);
