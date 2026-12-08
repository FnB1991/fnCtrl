<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$dashboard = src_file($root.'/app/views/dashboard.php');
$css = src_file($root.'/public/assets/app.css');
$new = src_file($root.'/app/views/new.php');
$settings = src_file($root.'/app/views/settings.php');
$pageSetup = src_file($root.'/app/views/page-setup.php');
$docs = src_file($root.'/app/core/documents.php');
$checks = [
 'compact KPI dashboard' => src_has($dashboard, 'dashboard-compact-kpis'),
 'conditional overdue list' => src_has($dashboard, 'if($overdue)'),
 '90 day rankings' => src_has($dashboard, 'INTERVAL 90 DAY'),
 'loaded carrier selection' => src_has($dashboard, "NULLIF(TRIM(loaded_carrier),'') ELSE NULLIF(TRIM(planned_carrier),'')"),
 'recent five shipments' => src_has($dashboard, 'LIMIT 5'),
 'responsive minmax grid' => src_has($css, 'repeat(2,minmax(0,1fr))'),
 'action min-width scoped' => src_has($css, '.grid .col-actions{min-width:280px}'),
 'CMR preview reads configured position CSV' => src_has($new, "setting('cmr_position_file','app/data/cmr_field_positions_mm.csv')") && src_has($new, 'parse_csv_rows($cmrPositionPath)') && !str_contains($new, 'FROM cmr_fields'),
 'CMR background upload moved to Page setup' => src_has($pageSetup, 'cmr_background'),
 'Computer Parts default' => src_has($new, 'shipment_default_goods()') && src_has((string)src_file(dirname(__DIR__).'/app/core/settings_values.php'), "const FN_DEFAULT_GOODS = 'Computer Parts';"), // value checked by behaviour in tests/engineering_remediation_test.php
 'Quantity label' => src_has($new, 'Quantity'),
 'blank carrier no PDF line' => !str_contains($docs, '$pdf->Line(5,89,36,89)'),
];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
}
exit(in_array(false, $checks, true) ? 1 : 0);
