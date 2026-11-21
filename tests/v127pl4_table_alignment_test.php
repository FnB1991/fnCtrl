<?php
declare(strict_types=1);
$css=file_get_contents(__DIR__.'/../public/assets/app.css');$b=substr($css,strrpos($css,'/* v1.2.7-pl4'));
$c=[
 ['titles and cells left-aligned everywhere',str_contains($b,'main table.grid thead th[class],')&&str_contains($b,'main table.grid tbody td[class]{text-align:left}')],
 ['pl3 centered actions removed',!str_contains($css,'.customers-table th.actions-heading{text-align:center}')],
 ['no centered verified column',!str_contains($css,'td:nth-child(6){width:8%;text-align:center}')],
 ['actions start at the left',str_contains($b,'td:last-child .row-actions,main table.grid tbody td .user-row-actions-inner{justify-content:flex-start}')],
 ['shipment ⋯ keeps a fixed slot',str_contains($b,'.shipment-actionbar > details{grid-column:2}')],
 ['carriers toolbar like customers',str_contains($b,'main:has(> .carrier-filters) > details.add-panel:not([open]){display:inline-flex')],
 ['block is last in app.css',strrpos($css,'/* v1.2.7-pl4')>strrpos($css,'/* v1.2.7-pl3')],
];
$ok=0;foreach($c as [$l,$r]){echo ($r?'PASS ':'FAIL ').$l."\n";if($r)$ok++;}echo "$ok/".count($c)." alignment checks passed\n";exit($ok===count($c)?0:1);
