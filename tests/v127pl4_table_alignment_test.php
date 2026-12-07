<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$css = file_get_contents(__DIR__.'/../public/assets/app.css');
$b = substr($css, strrpos($css, '/* v1.2.7-pl4'));
$c = [
 ['titles and cells left-aligned everywhere',src_has($b, 'main table.grid thead th[class],') && src_has($b, 'main table.grid tbody td[class]{text-align:left}')],
 ['pl3 centered actions removed',!str_contains($css, '.customers-table th.actions-heading{text-align:center}')],
 ['no centered verified column',!str_contains($css, 'td:nth-child(6){width:8%;text-align:center}')],
 ['actions start at the left',src_has($b, 'td:last-child .row-actions,main table.grid tbody td .user-row-actions-inner{justify-content:flex-start}')],
 ['shipment ⋯ keeps a fixed slot',src_has($b, '.shipment-actionbar > details{grid-column:2}')],
 ['carriers toolbar like customers',src_has($b, 'main:has(> .carrier-filters) > details.add-panel:not([open]){display:inline-flex')],
 ['block is last in app.css',strrpos($css, '/* v1.2.7-pl4') > strrpos($css, '/* v1.2.7-pl3')],
];
$ok = 0;
foreach ($c as [$l,$r]) {
    echo ($r ? 'PASS ' : 'FAIL ').$l."\n";
    if ($r) {
        $ok++;
    }
}echo "$ok/".count($c)." alignment checks passed\n";
exit($ok === count($c) ? 0 : 1);
