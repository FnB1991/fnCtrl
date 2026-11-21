<?php
declare(strict_types=1);
$css=file_get_contents(__DIR__.'/../public/assets/app.css');$b=substr($css,strrpos($css,'/* v1.2.7-pl5'));
$c=[
 ['Actions titles centered (customers, carriers, shipments, users)',str_contains($b,'th.actions-heading')&&str_contains($b,'carriers-table thead th:last-child')&&str_contains($b,'th.col-actions')&&str_contains($b,'users-table thead th:last-child{text-align:center}')],
 ['customer/carrier buttons right',str_contains($b,'.row-actions{justify-content:flex-end}')],
 ['shipment ⋯ fixed slot at the right',str_contains($b,'justify-content:end')&&str_contains($b,'.shipment-actionbar > :only-child{grid-column:2}')],
 ['user Edit fixed slot',str_contains($b,'minmax(64px,max-content);justify-content:end')],
 ['desktop only',str_contains($b,'@media(min-width:900px){')],
 ['other titles still left (pl4 kept)',str_contains($css,'main table.grid tbody td[class]{text-align:left}')],
 ['block is last',strrpos($css,'/* v1.2.7-pl5')>strrpos($css,'/* v1.2.7-pl4')],
];
$ok=0;foreach($c as [$l,$r]){echo ($r?'PASS ':'FAIL ').$l."\n";if($r)$ok++;}echo "$ok/".count($c)." actions checks passed\n";exit($ok===count($c)?0:1);
