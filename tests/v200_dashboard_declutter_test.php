<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * v2.0.0 (UI redesign): the Fase 3 (v1.9.0) Analytics comparison panel is removed from the Dashboard --
 * the comparison UI now lives only on the dedicated Analytics page (app/views/reports.php), reached from
 * the top-level nav. This test proves (a) the panel and its gating variables are gone from dashboard.php,
 * (b) the pre-existing KPIs, chart, rankings and recent-shipments list -- none of which were introduced
 * by Fase 3 -- are still present and untouched, and (c) reports.php itself is unaffected.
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

$dash = (string)file_get_contents("$root/app/views/dashboard.php");

// --- The Fase 3 panel and its gating are gone -------------------------------------------------------
check('dashboard.php: $showAnalytics gate is gone', !str_contains($dash, '$showAnalytics'));
check('dashboard.php: $dashF/$dashCompare are gone', !str_contains($dash, '$dashF') && !str_contains($dash, '$dashCompare'));
check('dashboard.php: the "dashboard-analytics" card section is gone', !str_contains($dash, 'class="card dashboard-analytics"'));
check('dashboard.php: the inline period-comparison date-range form is gone', !str_contains($dash, 'report_date_field'));

// --- Everything that predates Fase 3 and was never part of it stays, byte-for-byte -------------------
check('dashboard.php: Pending KPI still links to Loading/Outbound, unchanged', src_has($dash, "<a class=\"stat dashboard-pending\" href=\"<?=h(app_url('loading'))?>\">"));
check('dashboard.php: "Loaded today" KPI still links to Shipments with period=loaded_today', src_has($dash, "app_url('shipments',['period'=>'loaded_today'])"));
check('dashboard.php: "Created today" KPI still links to Shipments with period=created_today', src_has($dash, "app_url('shipments',['period'=>'created_today'])"));
check('dashboard.php: "This month" KPI still links to Shipments with period=created_month', src_has($dash, "app_url('shipments',['period'=>'created_month'])"));
check('dashboard.php: the 14-day activity chart is untouched', src_has($dash, 'dashboard-chart-wide'));
check('dashboard.php: Top customers/carriers rankings (pre-existing, not a Fase 3 addition) are still shown', src_has($dash, 'dashboard-rankings') && src_has($dash, "'dashboard_top_customers'") && src_has($dash, "'dashboard_top_carriers'"));
check('dashboard.php: Recent shipments (pre-existing, not a Fase 3 addition) is still shown', src_has($dash, 'class="card dashboard-recent"'));

// --- The Analytics page itself is untouched by this change -------------------------------------------
$reportsView = (string)file_get_contents("$root/app/views/reports.php");
check('app/views/reports.php: still exists and still renders the full Analytics page', src_has($reportsView, 'report_filters_normalize') && src_has($reportsView, 'report_compare'));

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
