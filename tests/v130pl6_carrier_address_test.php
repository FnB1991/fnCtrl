<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl6: optional carrier address printed in CMR box 16.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE carriers(id INTEGER PRIMARY KEY,name TEXT UNIQUE,street TEXT DEFAULT '',postcode_city TEXT DEFAULT '',country TEXT DEFAULT '')");
$pdo->exec("INSERT INTO carriers(name,street,postcode_city,country) VALUES('DSV','Transportweg 1','5652 AB Eindhoven','Netherlands'),('KLG','','','')");
function db(): PDO
{
    return $GLOBALS['pdo'];
}
$GLOBALS['hasCols'] = true;
function db_column_exists(string $t, string $c): bool
{
    return $GLOBALS['hasCols'];
}
function setting(string $k, string $d = ''): string
{
    return $d;
}function t(string $k, array $v = []): string
{
    return $k;
}
require "$root/app/core/documents.php";
check('registered carrier with address: three lines for box 16', cmr_carrier_address_fields('DSV') === ['carrier_str' => 'Transportweg 1','carrier_city' => '5652 AB Eindhoven','carrier_cty' => 'Netherlands']);
check('carrier without address: empty lines (only the name prints)', cmr_carrier_address_fields('KLG') === ['carrier_str' => '','carrier_city' => '','carrier_cty' => '']);
check('unknown or not yet defined carrier: empty, no error', cmr_carrier_address_fields('Other') === ['carrier_str' => '','carrier_city' => '','carrier_cty' => ''] && cmr_carrier_address_fields('') === ['carrier_str' => '','carrier_city' => '','carrier_cty' => '']);
$GLOBALS['hasCols'] = false;
check('before the migration runs: empty, no SQL error', cmr_carrier_address_fields('DSV') === ['carrier_str' => '','carrier_city' => '','carrier_cty' => '']);
$read = fn (string $p) => (string)file_get_contents("$root/$p");
$mig = $read('sql/migrations/022_carrier_address.sql');
check('migration is idempotent and the columns are NOT required (default empty)', src_count($mig, 'ADD COLUMN IF NOT EXISTS') === 3 && src_count($mig, "NOT NULL DEFAULT ''") === 3);
check('fresh installs get the columns too', src_has($read('sql/schema.sql'), "street VARCHAR(150) NOT NULL DEFAULT '', postcode_city VARCHAR(150) NOT NULL DEFAULT '', country VARCHAR(80) NOT NULL DEFAULT ''"));
$pos = [];
foreach (array_slice(array_map('str_getcsv', file("$root/app/data/cmr_field_positions_mm.csv", FILE_IGNORE_NEW_LINES)), 1) as $r) {
    $pos[$r[0]] = $r;
}
check('box 16 positions: name then street, city, country below it, same column', isset($pos['carrier'],$pos['carrier_str'],$pos['carrier_city'],$pos['carrier_cty']) && $pos['carrier_str'][1] === $pos['carrier'][1] && (float)$pos['carrier'][2] < (float)$pos['carrier_str'][2] && (float)$pos['carrier_str'][2] < (float)$pos['carrier_city'][2] && (float)$pos['carrier_city'][2] < (float)$pos['carrier_cty'][2] && (float)$pos['carrier_cty'][2] + (float)$pos['carrier_cty'][4] < 62);
$car = $read('app/views/carriers.php');
check('carrier form: address fields are optional (no required) and marked optional', src_has($car, 'name="street" maxlength="150"') && !preg_match('/name="(street|postcode_city|country)"[^>]*required/', $car) && src_has($car, "t('optional')"));
check('only the name is mandatory, checked on the server', src_has($car, "if(\$name==='')throw new RuntimeException(t('err_carrier_name_required'));"));
check('CSV export/import carry the address when the columns exist', src_has($car, "['name','street','postcode_city','country','contact','phone','email','notes']"));
// review fix: the import itself runs against a real database in v130pl6_carrier_csv_import_test.php
check('CSV import goes through carrier_csv_import()', src_has($car, 'carrier_csv_import(db(),$head,$rows,') && !str_contains($car, 'street=VALUES(street),postcode_city=VALUES(postcode_city),country=VALUES(country)'));
check('CMR PDF and New CMR preview use the address', src_has($read('app/core/documents.php'), '...cmr_carrier_address_fields(') && src_has($read('public/assets/shipment-form.js'), 'carrier_str:()=>carrierOpt().street') && src_has($read('app/views/new.php'), 'data-street='));
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['carrier_street','carrier_postcode_city','carrier_country','optional','carrier_address_hint','err_carrier_name_required'], fn ($k) => empty($L[$k]));
    check("$l has the carrier address texts",!$miss);
}
exit($fail === 0 ? 0 : 1);
