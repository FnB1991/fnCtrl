<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$read = static fn (string $p): string => (string)src_file($root.'/'.$p);
$customers = $read('app/views/customers.php');
$helpers = $read('app/core/shipments.php');
$css = $read('public/assets/app.css');
$shipments = $read('app/views/shipments.php');
$needles = [
    ['normalize_address_commas(clean_spaces(to_str($_POST[\'company\']??\'\')))','customer form normalizes company names','customers'],
    ['normalize_address_commas(clean_spaces(to_str($x[\'company\']??$x[\'company_name\']??$x[\'company name\']??($before[\'company\']??\'\'))))','customer CSV import normalizes company names','customers'],
    ['\'company\'=>normalize_address_commas(clean_spaces(to_str($d[\'company\'])))','shipment snapshots use normalized company for new records','helpers'],
    ['.customers-table.has-actions th:nth-child(8),.customers-table.has-actions td:nth-child(8){width:16%}','customer desktop widths include the 16% actions column (8 columns since 1.2.7; 2.6.0: Edit and more fit without spilling)','css'],
    ['.carriers-table th:nth-child(7),.carriers-table td:nth-child(7){width:16%}','carrier desktop widths include the specified 16% actions column','css'],
    ['@media(min-width:900px){','fixed table layouts are constrained to desktop media query','css'],
    ["t('pallets_qty_short')",'shipment list uses compact Pal. · Qty heading','shipments'],
];
foreach ($needles as [$needle,$label,$sourceKey]) {
    $source = match($sourceKey) {
        'customers' => $customers,'helpers' => $helpers,'css' => $css,'shipments' => $shipments
    };
    $ok = src_has($source, $needle);
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) {
        exit(1);
    }
}

$customerWidths = [];
$carrierWidths = [];
if (preg_match_all('/\.customers-table\.has-actions th:nth-child\((\d+)\),\.customers-table\.has-actions td:nth-child\(\1\)\{width:(\d+)%[;}]/', $css, $m, PREG_SET_ORDER)) {
    foreach ($m as $x) {
        $customerWidths[(int)$x[1]] = (int)$x[2];
    }
}
if (preg_match_all('/\.carriers-table th:nth-child\((\d+)\),\.carriers-table td:nth-child\(\1\)\{width:(\d+)%/', $css, $m, PREG_SET_ORDER)) {
    foreach ($m as $x) {
        $carrierWidths[(int)$x[1]] = (int)$x[2];
    }
}
foreach ([['customer',$customerWidths],['carrier',$carrierWidths]] as [$name,$widths]) {
    $ok = count($widths) === ($name === 'customer' ? 8 : 7) && array_sum($widths) === 100;
    echo ($ok ? 'PASS ' : 'FAIL ').$name.' fixed table widths sum to 100%'."\n";
    if (!$ok) {
        exit(1);
    }
}
$hoverRules = preg_match_all('/\.shipment-actionbar[^{}]*:hover[^{}]*\{([^}]*)\}|\.shipment-more>summary[^{}]*:hover[^{}]*\{([^}]*)\}/', $css, $hoverMatches);
$hoverBody = implode(' ', array_filter(array_merge($hoverMatches[1] ?? [], $hoverMatches[2] ?? [])));
$ok = !preg_match('/\b(?:width|height|min-width|min-height|padding|transform|z-index)\s*:/i', $hoverBody);
echo ($ok ? 'PASS ' : 'FAIL ').'shipment action hover does not change geometry or stacking'."\n";
if (!$ok) {
    exit(1);
}
