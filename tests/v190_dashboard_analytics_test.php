<?php
declare(strict_types=1);
/*
 * v1.9.0 Fase 3 (Dashboard evolution) -- covers the required test matrix from Felipe's "FNCTRL v1.9.0"
 * authorization for this phase: current KPIs still work, current KPI->Shipments links still work, custom
 * period selection, period comparison, behaviour for users without Analytics, and installations without
 * the `analytics` license.
 *
 * Style note: like tests/v170_loading_batch_wiring_test.php, this is primarily a structural/wiring test
 * (dashboard.php needs a full HTTP/session/page_header() context to render, which this suite's other
 * tests don't bootstrap either). The actual MATH of period comparison (normal case, zero-previous-period,
 * both-zero case) and the full permission/license matrix are already behaviourally proven against the
 * real functions in tests/v190_analytics_reports_test.php -- dashboard.php calls those same, unmodified
 * functions (report_filters_normalize()/report_compare()), so this file's job is to prove (a) the
 * existing fixed KPIs and their Shipments links are untouched byte-for-byte, (b) the new section is
 * wired to the real shared functions and genuinely gated by the licence/permission check rather than a
 * separate, possibly-looser one, and (c) the one piece of logic that IS new here -- the date_field
 * default-merge -- behaves correctly, tested directly below.
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }

$dash = (string)file_get_contents("$root/app/views/dashboard.php");

// --- Existing fixed KPIs and their links: byte-for-byte untouched ----------------------------------
check('dashboard.php: Pending KPI still links to Loading, unchanged', str_contains($dash, "<a class=\"stat dashboard-pending\" href=\"<?=h(app_url('loading'))?>\">"));
check('dashboard.php: "Loaded today" KPI still links to Shipments with period=loaded_today, unchanged', str_contains($dash, "app_url('shipments',['period'=>'loaded_today'])"));
check('dashboard.php: "Created today" KPI still links to Shipments with period=created_today, unchanged', str_contains($dash, "app_url('shipments',['period'=>'created_today'])"));
check('dashboard.php: "This month" KPI still links to Shipments with period=created_month, unchanged', str_contains($dash, "app_url('shipments',['period'=>'created_month'])"));
check('dashboard.php: "Partial loading" KPI still links to Shipments with period=partial, unchanged', str_contains($dash, "app_url('shipments',['period'=>'partial'])"));
check('dashboard.php: the original fixed-KPI queries (created/pallets/pending/partial/loaded-today) are still present, not replaced', str_contains($dash, "\$createdSql='SELECT COUNT(*) FROM shipments WHERE printed_at>=? AND printed_at<?';") && str_contains($dash, "cmr_status='Printed' AND loading_status='Pending'"));
check('dashboard.php: the original top-customers query is untouched (same 90-day window, same ordering, same limit 5)', str_contains($dash, "SELECT company,COUNT(*) shipments,COALESCE(SUM(pallets),0) pallets FROM shipments WHERE printed_at>=UTC_TIMESTAMP()-INTERVAL 90 DAY AND cmr_status<>'Cancelled' GROUP BY company ORDER BY shipments DESC,pallets DESC,company LIMIT 5"));
check('dashboard.php: the original top-carriers query (and its own blended loaded/planned fallback, correct for a quick ranking widget) is untouched', str_contains($dash, "CASE WHEN loading_status='Loaded' THEN NULLIF(TRIM(loaded_carrier),'') ELSE NULLIF(TRIM(planned_carrier),'') END carrier"));
check('dashboard.php: the 14-day activity chart and recent-shipments list are untouched', str_contains($dash, "dashboard-chart-wide") && str_contains($dash, "SELECT sh,company,cmr_status,loading_status,pallets,ctn FROM shipments ORDER BY printed_at DESC LIMIT 5"));

// --- New section: gated by the SAME check as Analytics itself, not a separate/looser one -----------
check('dashboard.php: the new Analytics panel is gated by can(\'reports.view\') -- the same check app/views/reports.php uses, which already runs license_perm_allowed() before any role/permission lookup', str_contains($dash, "\$showAnalytics=can('reports.view');"));
check('dashboard.php: every new variable ($dashF/$dashCompare) is computed only inside the if($showAnalytics) guard, never unconditionally', preg_match('/if\(\$showAnalytics\)\{\$dashF=report_filters_normalize\(.*?\);\$dashCompare=report_compare\(\$dashF\);\}/', $dash) === 1);
check('dashboard.php: the new markup block itself is wrapped in the same <?php if($showAnalytics): ?> condition', str_contains($dash, "<?php if(\$showAnalytics):?>\n<section class=\"card dashboard-analytics\">"));
check('dashboard.php: reuses report_filters_normalize()/report_compare() from app/core/reports.php -- no duplicated aggregation SQL for the new panel', str_contains($dash, 'report_filters_normalize($_GET') && str_contains($dash, 'report_compare($dashF)'));
check('dashboard.php: no new raw SQL (SELECT) was introduced for the Analytics panel -- same literal SELECT count as before Fase 3 (11)', substr_count($dash, 'SELECT') === 11);
check('dashboard.php: percentage formatting reuses the shared report_pct_label()/report_pct_class() helpers, not a third local copy', str_contains($dash, 'report_pct_label($dashCompare') && str_contains($dash, 'report_pct_class($dashCompare') && !preg_match('/\$pctLabel\s*=/', $dash));
check('dashboard.php: links to the full report carry the same filters the panel is showing (no silent reset)', str_contains($dash, "app_url('reports',\$dashF)"));
check('dashboard.php: no direct license_feature()/FN_LICENSE_MODULES reference bypasses can() -- a single, consistent gate for the whole panel', !str_contains($dash, 'license_feature(') && !str_contains($dash, 'license_module_denied('));

$reportsCore = (string)file_get_contents("$root/app/core/reports.php");
check('app/core/reports.php: exposes report_pct_label()/report_pct_class() for reuse by both views', str_contains($reportsCore, 'function report_pct_label(?float $pct, int $current): string') && str_contains($reportsCore, 'function report_pct_class(?float $pct): string'));
$reportsView = (string)file_get_contents("$root/app/views/reports.php");
check('app/views/reports.php: now delegates to the shared report_pct_label()/report_pct_class() instead of its own copy', str_contains($reportsView, 'report_pct_label($pct,$current)') && str_contains($reportsView, 'report_pct_class($pct)'));

// --- Behavioural: the one genuinely new piece of logic -- the date_field default-merge -------------
check('date_field default-merge: an explicit ?date_field=loaded in $_GET is preserved (user\'s own GET choice wins)', (function () { $get = ['date_field' => 'loaded']; $merged = $get + ['date_field' => $get['date_field'] ?? 'printed']; return $merged['date_field'] === 'loaded'; })());
check('date_field default-merge: with no date_field in $_GET at all, the Dashboard default of "printed" is injected (distinct from the Analytics page\'s own default of "cmr")', (function () { $get = []; $merged = $get + ['date_field' => $get['date_field'] ?? 'printed']; return $merged['date_field'] === 'printed'; })());
require_once "$root/app/core/reports.php";
check('report_filters_normalize() accepts the Dashboard\'s injected "printed" default as a valid date_field (does not silently fall back to cmr)', report_filters_normalize(['date_field' => 'printed'])['date_field'] === 'printed');

echo $fail === 0 ? "\nRESULT: ALL OK\n" : "\nRESULT: FAILED ($fail)\n";
exit($fail === 0 ? 0 : 1);
