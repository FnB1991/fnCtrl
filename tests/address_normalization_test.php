<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/core/helpers.php';
$failed=0;
$cases=[
    'Rd.,jhongshan'=>'Rd., jhongshan',
    'Rossgassmoos 10,RAMPE 5-8'=>'Rossgassmoos 10, RAMPE 5-8',
    '10,5'=>'10,5',
    'a, b'=>'a, b',
    'Kağıthane,Épinettes'=>'Kağıthane, Épinettes',
    '東京,大阪'=>'東京, 大阪',
];
foreach($cases as $input=>$expected){
    $actual=normalize_address_commas($input);
    $ok=$actual===$expected;
    echo ($ok?'PASS ':'FAIL ').json_encode($input,JSON_UNESCAPED_UNICODE).' => '.json_encode($actual,JSON_UNESCAPED_UNICODE)."\n";
    if(!$ok)$failed++;
    if(normalize_address_commas($actual)!==$actual){echo "FAIL idempotence\n";$failed++;}
}
$customers=file_get_contents(dirname(__DIR__).'/app/views/customers.php');
$ok=str_contains($customers,"normalize_address_commas(clean_spaces((string)(\$_POST['street']??'')))")
    &&str_contains($customers,"normalize_address_commas(clean_spaces((string)(\$x['street']??(\$before['street']??''))))")
    &&str_contains($customers,"normalize_address_commas(clean_spaces((string)(\$_POST['postcode_city']??'')))")
    &&str_contains($customers,"normalize_address_commas(clean_spaces((string)(\$x['postcode_city']??\$x['postcode - city']??(\$before['postcode_city']??''))))");
echo ($ok?'PASS ':'FAIL ')."customer save and CSV import use the shared normalizer\n";
if(!$ok)$failed++;
exit($failed===0?0:1);
