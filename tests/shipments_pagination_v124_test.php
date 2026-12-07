<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$view = (string)file_get_contents($root.'/app/views/shipments.php');
$core = (string)file_get_contents($root.'/app/core/shipments.php');
$css = (string)file_get_contents($root.'/public/assets/app.css');
$js = (string)file_get_contents($root.'/public/assets/shipments.js');
$checks = [
 'page size 50' => src_has($view, '$perPage=50'),
 'query parameter preserved' => src_has($view, "'q'=>\$q"),
 'status parameter preserved' => src_has($view, "'status'=>\$status"),
 'dashboard period preserved' => src_has($view, "'period'=>\$period"),
 'date field preserved' => src_has($view, "'date_field'=>\$dateField"),
 'date range preserved' => src_has($view, "'from'=>\$dateFrom,'to'=>\$dateTo"),
 'CSV export unpaginated' => src_has($view, "if(!\$exporting)\$sql.=' LIMIT '") && src_has($view, "\$exporting=isset(\$_GET['export'])"),
 'reprint moved into action menu' => preg_match('/<details class="shipment-more"[\s\S]*?data-shipment-dialog="reprint"/', $view) === 1,
 'correct remains primary action' => src_has($view, 'data-shipment-dialog="correct"'),
 'menu positioned in viewport' => src_has($js, "panel.style.position='fixed'"),
 'menu has top-layer-like stacking' => src_has($css, '.shipment-more-menu{position:fixed;right:auto;top:0;left:0;z-index:1000'),
 'minute precision for print time' => src_has($core, '$printedAtMinute=$printedAt->setTime('),
];
$widths = [];
if (preg_match_all('/\.shipments-table th:nth-child\((\d)\),\.shipments-table td:nth-child\(\1\)\{width:(\d+)%\}/', $css, $m, PREG_SET_ORDER)) {
    foreach ($m as $row) {
        $widths[(int)$row[1]] = (int)$row[2];
    }
}
$checks['shipment table widths total 100'] = count($widths) === 7 && array_sum($widths) === 100;
$checks['dashboard ranking table widths total 100'] = src_has($css, '.dashboard-ranking-table th:first-child,.dashboard-ranking-table td:first-child{width:60%}') && src_has($css, '.dashboard-ranking-table th:nth-child(2),.dashboard-ranking-table td:nth-child(2){width:20%}') && src_has($css, '.dashboard-ranking-table th:nth-child(3),.dashboard-ranking-table td:nth-child(3){width:20%}');
$checks['user permission table widths total 100'] = src_has($css, '.user-permission-table thead th:first-child{width:68%}') && src_has($css, '.user-permission-table thead th:nth-child(2),.user-permission-table thead th:nth-child(3){width:16%}') && src_has($css, '.user-permission-table td,.user-permission-table td.readonly-permission,.user-permission-table td.editable-permission{width:16%}');

$anchorMisses = [];
foreach (glob($root.'/app/views/*.php') ?: [] as $file) {
    $source = (string)file_get_contents($file);
    if (preg_match_all('/<a\b[^>]*\bclass="([^"]*)"/', $source, $links, PREG_SET_ORDER)) {
        foreach ($links as $link) {
            $classes = $link[1];
            if (preg_match('/\bbtn-[^\s"]+/', $classes) && !preg_match('/\bbtn\b/', $classes)) {
                $anchorMisses[] = basename($file).':'.$classes;
            }
        }
    }
}
$checks['all button-style anchors include .btn'] = count($anchorMisses) === 0;
$cellFlex = false;
if (preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER)) {
    foreach ($rules as $rule) {
        if (!preg_match('/display\s*:\s*flex/', $rule[2])) {
            continue;
        }foreach (explode(',', $rule[1]) as $selector) {
            $selector = trim($selector);
            if (preg_match('/(?:^|[ >])td(?::[a-z-]+(?:\([^)]*\))?)?$/i', $selector)) {
                $cellFlex = true;
            }
        }
    }
}$checks['no table cells use display:flex'] = !$cellFlex;

$bad = [];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
    if (!$ok) {
        $bad[] = $name;
    }
}
exit($bad ? 1 : 0);
