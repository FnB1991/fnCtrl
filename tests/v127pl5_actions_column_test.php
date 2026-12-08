<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$css = file_get_contents(__DIR__.'/../public/assets/app.css');
$b = substr($css, strrpos($css, '/* v1.2.7-pl5'));
$c = [
 ['Actions titles centered (customers, carriers, shipments, users)',src_has($b, 'th.actions-heading') && src_has($b, 'carriers-table thead th:last-child') && src_has($b, 'th.col-actions') && src_has($b, 'users-table thead th:last-child{text-align:center}')],
 ['customer/carrier buttons right',src_has($b, '.row-actions{justify-content:flex-end}')],
 ['shipment ⋯ fixed slot at the right',src_has($b, 'justify-content:end') && src_has($b, '.shipment-actionbar > :only-child{grid-column:2}')],
 ['user Edit fixed slot',src_has($b, 'minmax(64px,max-content);justify-content:end')],
 ['desktop only',src_has($b, '@media(min-width:900px){')],
 ['other titles still left (pl4 kept)',src_has($css, 'main table.grid tbody td[class]{text-align:left}')],
 ['block is last',strrpos($css, '/* v1.2.7-pl5') > strrpos($css, '/* v1.2.7-pl4')],
];
$ok = 0;
foreach ($c as [$l,$r]) {
    echo ($r ? 'PASS ' : 'FAIL ').$l."\n";
    if ($r) {
        $ok++;
    }
}echo "$ok/".count($c)." actions checks passed\n";
exit($ok === count($c) ? 0 : 1);
