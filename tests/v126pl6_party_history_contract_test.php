<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$read = static fn (string $p): string => (string)file_get_contents($root.'/'.$p);
$checks = [
 'customer create/edit/toggle/import use reversible audit helper' => src_has($read('app/views/customers.php'), 'audit_party_change(\'customer\'') && src_has($read('app/views/customers.php'), 'Customer active changed'),
 'carrier create/edit/toggle/import use reversible audit helper' => src_has($read('app/views/carriers.php'), 'audit_party_change(\'carrier\'') && src_has($read('app/views/carriers.php'), 'Carrier active changed'),
 'CMR auto-create and auto-update record customer audit' => src_has($read('app/core/shipments.php'), 'audit_party_change(\'customer\'') && src_has($read('app/core/shipments.php'), '$beforeCustomer'),
 'audit helper includes all seven customer fields' => src_has($read('app/core/helpers.php'), "'company','street','postcode_city','country','country_iso','vat_number','active'"),
 'history timeline renders all customer and carrier fields' => src_has($read('app/core/history_text.php'), "'vat_number'=>'vat_number'") && src_has($read('app/core/history_text.php'), "'phone'=>'phone'") && src_has($read('app/core/history_text.php'), "'active'=>'active'"),
];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS ' : 'FAIL ').$name.PHP_EOL;
}
exit(in_array(false, $checks, true) ? 1 : 0);
