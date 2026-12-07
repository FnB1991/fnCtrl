<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$dashboard=file_get_contents($root.'/app/views/dashboard.php');
$css=file_get_contents($root.'/public/assets/app.css');
$new=file_get_contents($root.'/app/views/new.php');
$settings=file_get_contents($root.'/app/views/settings.php');
$pageSetup=file_get_contents($root.'/app/views/page-setup.php');
$docs=file_get_contents($root.'/app/core/documents.php');
$checks=[
 'compact KPI dashboard'=>str_contains($dashboard,'dashboard-compact-kpis'),
 'conditional overdue list'=>str_contains($dashboard,'if($overdue)'),
 '90 day rankings'=>str_contains($dashboard,'INTERVAL 90 DAY'),
 'loaded carrier selection'=>str_contains($dashboard,"NULLIF(TRIM(loaded_carrier),'') ELSE NULLIF(TRIM(planned_carrier),'')"),
 'recent five shipments'=>str_contains($dashboard,'LIMIT 5'),
 'responsive minmax grid'=>str_contains($css,'repeat(2,minmax(0,1fr))'),
 'action min-width scoped'=>str_contains($css,'.grid .col-actions{min-width:280px}'),
 'CMR preview reads configured position CSV'=>str_contains($new,"setting('cmr_position_file','app/data/cmr_field_positions_mm.csv')")&&str_contains($new,'parse_csv_rows($cmrPositionPath)')&&!str_contains($new,'FROM cmr_fields'),
 'CMR background upload moved to Page setup'=>str_contains($pageSetup,'cmr_background'),
 'Computer Parts default'=>str_contains($new,'shipment_default_goods()')&&str_contains((string)file_get_contents(dirname(__DIR__).'/app/core/settings_values.php'),"const FN_DEFAULT_GOODS = 'Computer Parts';"), // value checked by behaviour in tests/engineering_remediation_test.php
 'Quantity label'=>str_contains($new,'Quantity'),
 'blank carrier no PDF line'=>!str_contains($docs,'$pdf->Line(5,89,36,89)'),
];
foreach($checks as $name=>$ok)echo ($ok?'PASS':'FAIL')." $name\n";
exit(in_array(false,$checks,true)?1:0);
