<?php
declare(strict_types=1);
$root=dirname(__DIR__);$read=static fn(string $p):string=>(string)file_get_contents($root.'/'.$p);
$checks=[
 'customer create/edit/toggle/import use reversible audit helper'=>str_contains($read('app/views/customers.php'),'audit_party_change(\'customer\'')&&str_contains($read('app/views/customers.php'),'Customer active changed'),
 'carrier create/edit/toggle/import use reversible audit helper'=>str_contains($read('app/views/carriers.php'),'audit_party_change(\'carrier\'')&&str_contains($read('app/views/carriers.php'),'Carrier active changed'),
 'CMR auto-create and auto-update record customer audit'=>str_contains($read('app/core/shipments.php'),'audit_party_change(\'customer\'')&&str_contains($read('app/core/shipments.php'),'$beforeCustomer'),
 'audit helper includes all seven customer fields'=>str_contains($read('app/core/helpers.php'),"'company','street','postcode_city','country','country_iso','vat_number','active'"),
 'history timeline renders all customer and carrier fields'=>str_contains($read('app/core/history_text.php'),"'vat_number'=>'vat_number'")&&str_contains($read('app/core/history_text.php'),"'phone'=>'phone'")&&str_contains($read('app/core/history_text.php'),"'active'=>'active'"),
];
foreach($checks as $name=>$ok)echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL;
exit(in_array(false,$checks,true)?1:0);
