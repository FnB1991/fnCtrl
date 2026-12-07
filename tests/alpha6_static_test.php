<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$fail = 0;
$pass = 0;
function check6(string $name, bool $ok): void
{
    global $fail, $pass;
    if ($ok) {
        echo "PASS {$name}\n";
        $pass++;
    } else {
        echo "FAIL {$name}\n";
        $fail++;
    }
}
foreach ([
    'en' => ['pallets' => 'Pallets','gross_kg' => 'Gross weight (kg)','net_kg' => 'Net weight (kg)','err_invalid_action' => 'Invalid action.','file' => 'File','th_active' => 'Status'],
    'pt' => ['pallets' => 'Paletes','gross_kg' => 'Peso bruto (kg)','net_kg' => 'Peso líquido (kg)','err_invalid_action' => 'Ação inválida.','file' => 'Arquivo','th_active' => 'Status'],
    'nl' => ['pallets' => 'Pallets','gross_kg' => 'Brutogewicht (kg)','net_kg' => 'Nettogewicht (kg)','err_invalid_action' => 'Ongeldige actie.','file' => 'Bestand','th_active' => 'Status'],
] as $language => $expected) {
    $catalogue = require $root . '/lang/' . $language . '.php';
    foreach ($expected as $key => $value) {
        check6("{$language}: {$key} restored", ($catalogue[$key] ?? null) === $value);
    }
}
$customers = file_get_contents($root . '/app/views/customers.php');
$new = file_get_contents($root . '/app/views/new.php');
$formJs = file_get_contents($root . '/public/assets/shipment-form.js');
check6('Customers table heading uses Status translation', src_has($customers, "t('th_active')"));
// v1.2.7-pl24: the fallback is now translated (t('preview_customer_placeholder') + data-customer-placeholder); English stays only as the JS last resort.
check6('Label preview fallback is translated in initial markup and live update', src_has($new, "t('preview_customer_placeholder')") && src_has($formJs, "cfg.customerPlaceholder||window.fnI18n('js_customer_name')") && !str_contains($formJs, "company.value||'<?=addslashes(t('customer_name'))?>"));
check6('language key regression test is included', is_file($root . '/tests/lang_keys_test.php'));
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
