<?php
declare(strict_types=1);
/*
 * 2.5.0: New CMR customer check. Typed customer details are standardized (letter case, legal forms, postcode, VAT),
 * compared field by field with the saved customers (exact match fills in the saved details, a similar one is shown
 * to choose from), and checked online in the background with a 30-day cache, so saving never waits for the internet.
 * Saved customers can be standardized in bulk from the Customers page (preview first).
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name" . ($ok || $detail === '' ? '' : " — $detail") . "\n"; if (!$ok) $fail++; }
require_once $root . '/app/core/helpers.php';
require_once $root . '/app/core/customer_quality.php';
require_once $root . '/app/core/customer_verification.php';

$cases = [
    ['company', 'acme gmbh', 'Acme GmbH'], ['company', 'IKEA', 'IKEA'], ['company', 'Acme gmbh & co. kg', 'Acme GmbH & Co. KG'],
    ['company', 'van der berg b.v.', 'Van der Berg B.V.'], ['company', 'polska sp. z o.o.', 'Polska Sp. z o.o.'], ['company', "McDonald's", "McDonald's"],
    ['company', 'transportes silva lda', 'Transportes Silva Lda'], ['company', 'Sas Logistics', 'Sas Logistics'],
    ['street', 'keizersgracht 12a', 'Keizersgracht 12a'], ['street', 'RUE DE LA PAIX 5', 'Rue de la Paix 5'], ['street', 'Main Street 1', 'Main Street 1'],
    ['city', "'s-hertogenbosch", "'s-Hertogenbosch"], ['city', 'bergen op zoom', 'Bergen op Zoom'], ['city', 'FRANKFURT AM MAIN', 'Frankfurt am Main'],
    ['city', 'saint-denis', 'Saint-Denis'], ['city', 'NY', 'NY'], ['country', 'united kingdom', 'United Kingdom'],
    ['postcode', '1015ab', '1015AB'], ['postcode', 'Wan Chai', 'Wan Chai'], ['postcode', 'P.O. Box 17706', 'P.O. Box 17706'], ['vat_number', 'nl853211111b01', 'NL853211111B01'],
];
foreach ($cases as [$field, $in, $out]) { $got = customer_smart_case($field, $in); check("$field \"$in\" -> \"$out\"", $got === $out, $got); }

$n = customer_normalize(['company' => 'acme gmbh', 'street' => 'keizersgracht 12', 'postcode_city' => '1015ab amsterdam', 'country' => 'netherlands', 'country_iso' => 'NL', 'vat_number' => 'nl 8532.11.111b01'])['data'];
check('a customer typed in lower case is standardized as a whole', $n['company'] === 'Acme GmbH' && $n['street'] === 'Keizersgracht 12' && $n['postcode_city'] === '1015 AB - Amsterdam' && $n['country'] === 'Netherlands' && $n['vat_number'] === 'NL853211111B01', json_encode($n) ?: '');
check('the identity key ignores letter case (typed and saved spellings are the same customer)', customer_identity_key(['company' => 'acme gmbh', 'street' => 'keizersgracht 12', 'postcode_city' => '1015 AB - amsterdam', 'country_iso' => 'NL']) === customer_identity_key($n));

// online check cache: same address in any spelling = same entry; "could not check" is never kept
$tmp = sys_get_temp_dir() . '/fn-v250-' . bin2hex(random_bytes(4)); $GLOBALS['FN_CUSTOMER_VERIFY_CACHE_DIR'] = $tmp;
$a = ['company' => 'Acme GmbH', 'street' => 'Keizersgracht 12', 'postcode_city' => '1015 AB - Amsterdam', 'country' => 'Netherlands', 'country_iso' => 'NL', 'vat_number' => ''];
$b = ['company' => 'acme gmbh', 'street' => 'keizersgracht  12', 'postcode_city' => '1015 ab amsterdam', 'country' => 'netherlands', 'country_iso' => 'NL', 'vat_number' => ''];
check('the cache key does not depend on letter case or spaces', customer_verify_cache_key($a) === customer_verify_cache_key(['postcode_city' => '1015 AB Amsterdam'] + $b));
customer_verify_cache_put($a, ['available' => false, 'differences' => []]);
check('an unavailable check is not cached', customer_verify_cache_get($a) === null);
customer_verify_cache_put($a, ['available' => true, 'verified_at' => '2026-12-07 10:00:00', 'differences' => ['street' => ['typed' => 'Keizersgracht 12', 'found' => 'Keizersgracht 12-14']], 'suggestion' => ['company' => 'Acme GmbH', 'street' => 'Keizersgracht 12-14', 'postcode_city' => '1015 AB - Amsterdam', 'country' => 'Netherlands', 'country_iso' => 'NL']]);
check('a check result is cached for the typed address', (customer_verify_cache_get($a)['differences']['street']['found'] ?? '') === 'Keizersgracht 12-14');
$sg = customer_verify_cache_get(['street' => 'Keizersgracht 12-14'] + $a);
check('the suggestion is cached as checked, so taking it marks the customer verified on save', is_array($sg) && $sg['differences'] === [] && !empty($sg['verified_at']));
array_map('unlink', glob($tmp . '/*') ?: []); @rmdir($tmp);

// wiring
$index = (string)file_get_contents($root . '/public/index.php'); $new = (string)file_get_contents($root . '/app/views/new.php');
$ship = (string)file_get_contents($root . '/app/core/shipments.php'); $js = (string)file_get_contents($root . '/public/assets/app.js');
$cust = (string)file_get_contents($root . '/app/views/customers.php');
check('match and verify endpoints are routed, POST + CSRF only', str_contains($index, "'api-customer-match','api-customer-verify'") && str_contains($index, "require_post();csrf_check();"));
check('the verify endpoint releases the session before calling the online services', str_contains($index, 'session_write_close();') && strpos($index, 'session_write_close();') < strpos($index, 'customer_verify_with_cache($in)'));
check('saving a New CMR never calls the online services', !str_contains($new, 'customer_verify_online(') && str_contains($new, 'customer_verify_cache_get('));
check('the New CMR has the customer check panel', str_contains($new, 'id="customer-match"') && str_contains($new, "data-match-url=\"<?=h(app_url('api-customer-match'))?>\""));
check('a reused customer prints the saved, standardized details', str_contains($ship, 'if($editSh===null&&$customerId!==null)$snapshot=shipment_use_saved_customer($pdo,$customerId,$snapshot,$sh);'));
check('app.js runs the check when a customer field is left', str_contains($js, "getElementById('customer-match')") && str_contains($js, "addEventListener('change',()=>{clearTimeout(timer);timer=setTimeout(run,250);})"));
check('typing errors are matched automatically only with the same postcode and house number', str_contains((string)file_get_contents($root . '/app/core/customer_quality.php'), 'if($postal((string)$r[\'postcode_city\'])!==$typedPostal||$digits((string)$r[\'street\'])!==$typedNumbers)continue;'));
check('the save reuses a typing-error match unless the operator kept the typed customer', str_contains($ship, 'if($editSh===null&&$customerId===null&&empty($d[\'customer_keep_typed\'])&&setting(\'customer_auto_reuse\',\'1\')===\'1\'){$customerId=customer_typo_match($snapshot);'));
check('Undo and Keep as typed tell the server to keep the typed customer', substr_count($js, "if(keep)keep.value='1';") === 2 && str_contains($new, 'name="customer_keep_typed"'));
check('Customers page: standardize preview and apply', str_contains($cust, "action==='standardize_preview'") && str_contains($cust, "action==='standardize_apply'") && str_contains($cust, 'customer_standardize_apply('));
foreach (['en', 'pt', 'nl'] as $l) { $lang = require $root . "/lang/$l.php"; $missing = array_filter(['cm_vat', 'cm_standardized', 'cm_filled', 'cm_saved_found', 'cm_undo', 'cm_similar', 'cm_typed', 'cm_saved', 'cm_found', 'cm_use_saved', 'cm_keep_typed', 'cm_checking', 'cm_verified', 'cm_suggest', 'cm_use_suggestion', 'cm_bulk_title', 'cm_bulk_intro', 'cm_bulk_preview', 'cm_bulk_apply', 'cm_bulk_none', 'cm_bulk_done', 'cm_bulk_expired', 'cm_before', 'cm_after', 'cm_field', 'cm_typo'], static fn($k) => !isset($lang[$k])); check("$l has the customer check texts", $missing === [], implode(',', $missing)); }

echo $fail === 0 ? "OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
