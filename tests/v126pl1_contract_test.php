<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$helper = (string)file_get_contents($root.'/app/core/helpers.php');
$verify = (string)file_get_contents($root.'/app/core/customer_verification.php');
$customers = (string)file_get_contents($root.'/app/views/customers.php');
$changelog = (string)file_get_contents($root.'/app/views/changelog.php');
$data = require $root.'/app/data/changelog.php';
$page = (string)file_get_contents($root.'/app/views/page-setup.php');
$checks = [
 'ISO-to-English country name is derived from the existing country ISO map' => src_has($helper, 'function country_name_from_iso') && src_has($helper, 'foreach(country_iso_map() as $name=>$code)') && !str_contains($verify, "'NL'=>'Netherlands'"),
 'Nominatim requests local-language responses with English fallback (pl11)' => src_has($verify, "'accept-language'=>customer_osm_language(\$iso)") && src_has($verify, "return isset(\$map[\$iso])?\$map[\$iso].',en':'en';"),
 'OSM postcode-city output uses postcode - city' => src_has($verify, "return \$postcode.' - '.\$city"),
 'Verification comparisons normalize accents, whitespace, hyphens and commas' => src_has($verify, "iconv('UTF-8','ASCII//TRANSLIT//IGNORE'") && src_has($verify, "/\\s+-\\s+/u") && src_has($verify, "/\\s*,\\s*/u"),
 'Customer review state clears on navigation and has explicit cancel' => src_has($customers, "if(\$_SERVER['REQUEST_METHOD']!=='POST')unset(\$_SESSION['customer_verification_review'])") && src_has($customers, "action==='review_cancel'"),
 'Only changed review fields receive the highlight class' => src_has($customers, 'verification-different') && src_has($customers, 'verification-same'),
 'Changelog dates are read from updater history and not hardcoded' => src_has($changelog, 'update_history_file()') && src_has($changelog, "status") && count(array_filter($data, static fn ($v) => !empty($v['date']))) === 0,
 '1.2.0 production release wording and PL changes are present' => count(array_filter($data, static fn ($v) => $v['version'] === '1.2.0' && count($v['items']) >= 3)) === 1,
 '1.2.4 alignment note and 1.2.6 footer note are present' => src_has((string)file_get_contents($root.'/app/data/changelog.php'), 'Fix: checkboxes, buttons and dashboard cards aligned.') && src_has((string)file_get_contents($root.'/app/data/changelog.php'), 'Improvement: footer with the current version'),
 'Label logo removal button is compact and adjacent to its preview' => src_has($page, 'label-logo-current') && src_has($page, 'btn btn-secondary btn-sm'),
 'No CMR PDF generator or shipment snapshot implementation touched by patch logic' => !str_contains($verify, 'documents.php') && !str_contains($verify, 'shipment_snapshot'),
];
foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS' : 'FAIL').' '.$label.PHP_EOL;
}
exit(in_array(false,$checks,true) ? 1 : 0);
