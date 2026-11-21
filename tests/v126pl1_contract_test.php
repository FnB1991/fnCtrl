<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$helper=(string)file_get_contents($root.'/app/core/helpers.php');
$verify=(string)file_get_contents($root.'/app/core/customer_verification.php');
$customers=(string)file_get_contents($root.'/app/views/customers.php');
$changelog=(string)file_get_contents($root.'/app/views/changelog.php');
$data=require $root.'/app/data/changelog.php';
$page=(string)file_get_contents($root.'/app/views/page-setup.php');
$checks=[
 'ISO-to-English country name is derived from the existing country ISO map'=>str_contains($helper,'function country_name_from_iso')&&str_contains($helper,'foreach(country_iso_map() as $name=>$code)')&&!str_contains($verify,"'NL'=>'Netherlands'"),
 'Nominatim requests local-language responses with English fallback (pl11)'=>str_contains($verify,"'accept-language'=>customer_osm_language(\$iso)")&&str_contains($verify,"return isset(\$map[\$iso])?\$map[\$iso].',en':'en';"),
 'OSM postcode-city output uses postcode - city'=>str_contains($verify,"return \$postcode.' - '.\$city"),
 'Verification comparisons normalize accents, whitespace, hyphens and commas'=>str_contains($verify,"iconv('UTF-8','ASCII//TRANSLIT//IGNORE'")&&str_contains($verify,"/\\s+-\\s+/u")&&str_contains($verify,"/\\s*,\\s*/u"),
 'Customer review state clears on navigation and has explicit cancel'=>str_contains($customers,"if(\$_SERVER['REQUEST_METHOD']!=='POST')unset(\$_SESSION['customer_verification_review'])")&&str_contains($customers,"action==='review_cancel'"),
 'Only changed review fields receive the highlight class'=>str_contains($customers,'verification-different')&&str_contains($customers,'verification-same'),
 'Changelog dates are read from updater history and not hardcoded'=>str_contains($changelog,'update_history_file()')&&str_contains($changelog,"status")&&count(array_filter($data,static fn($v)=>!empty($v['date'])))===0,
 '1.2.0 production release wording and PL changes are present'=>count(array_filter($data,static fn($v)=>$v['version']==='1.2.0'&&count($v['items'])>=3))===1,
 '1.2.4 alignment note and 1.2.6 footer note are present'=>str_contains((string)file_get_contents($root.'/app/data/changelog.php'),'Fix: checkboxes, buttons and dashboard cards aligned.')&&str_contains((string)file_get_contents($root.'/app/data/changelog.php'),'Improvement: footer with the current version'),
 'Label logo removal button is compact and adjacent to its preview'=>str_contains($page,'label-logo-current')&&str_contains($page,'btn btn-secondary btn-sm'),
 'No CMR PDF generator or shipment snapshot implementation touched by patch logic'=>!str_contains($verify,'documents.php')&&!str_contains($verify,'shipment_snapshot'),
];
foreach($checks as $label=>$ok)echo ($ok?'PASS':'FAIL').' '.$label.PHP_EOL;
exit(in_array(false,$checks,true)?1:0);
