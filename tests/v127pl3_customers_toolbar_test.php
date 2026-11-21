<?php
declare(strict_types=1);
$css=file_get_contents(__DIR__.'/../public/assets/app.css');$b=substr($css,strrpos($css,'/* v1.2.7-pl3'));
$checks=[
 ['toolbar panels inline when closed',str_contains($b,'details.add-panel:not([open]){display:inline-flex')],
 ['open panel keeps full width',str_contains($b,'details.add-panel[open]{margin:12px 0}')],
 ['export button inline',str_contains($b,'p:has(> a[href*="export"]){display:inline-flex')],
 ['search grows, status fixed',str_contains($b,'label:first-of-type{flex:1 1 320px') && str_contains($b,'label:nth-of-type(2){flex:0 0 200px')],
 ['scoped to customers page',substr_count($b,'main:has(> .customer-filters)')>=5],
 ['block is last in app.css',strrpos($css,'/* v1.2.7-pl3')>strrpos($css,'/* v1.2.7-pl2')],
];
$ok=0;foreach($checks as [$l,$r]){echo ($r?'PASS ':'FAIL ').$l."\n";if($r)$ok++;}echo "$ok/".count($checks)." toolbar checks passed\n";exit($ok===count($checks)?0:1);
