<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$GLOBALS['verify_setting'] = '1';
$GLOBALS['verify_history'] = [];
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $value, ?string $encoding = null): string
    {
        return strtolower($value);
    }
}
function setting(string $key, string $default = ''): string
{
    return $key === 'verify_customers_online' ? $GLOBALS['verify_setting'] : $default;
}
function t(string $key, array $vars = []): string
{
    $map = ['customer_verify_disabled' => 'disabled','customer_verify_unavailable' => 'unavailable','customer_verify_no_result' => 'no result','customer_vat_gb_unavailable' => 'GB unavailable','customer_vat_invalid' => 'VAT invalid','customer_vat_valid' => 'VAT valid'];
    return $map[$key] ?? $key;
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $eventId = null): string
{
    $GLOBALS['verify_history'][] = [$type,$details];
    return 'evt';
}
function country_iso(string $country): string
{
    return strtoupper($country) === 'NETHERLANDS' ? 'NL' : strtoupper($country);
}
function country_name_from_iso(string $iso): string
{
    return strtoupper($iso) === 'NL' ? 'Netherlands' : (strtoupper($iso) === 'GB' ? 'United Kingdom' : '');
}
// A-09: license_feature() is now guarded with function_exists() in license.php specifically so a
// DB-less test harness like this one can pre-declare it and skip the real (DB-backed) license check
// entirely -- this test is about customer-verification logic, not licensing.
if (!function_exists('license_feature')) {
    function license_feature(string $feature): bool
    {
        return true;
    }
}
require dirname(__DIR__).'/app/core/customer_verification.php';
$root = sys_get_temp_dir().'/fncontrol_v126_verify_'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = $root.'/nominatim.rate';
$checks = [];
$calls = [];
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => ['road' => 'Correct Road','house_number' => '12','postcode' => '5652 AC','city' => 'Eindhoven','country' => 'Netherlands','country_code' => 'nl']]])];
};
$r = customer_verify_online(['company' => 'Example BV','street' => 'Wrong Road 1','postcode_city' => '5652 AC Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
$checks['OSM structured query and address difference detected'] = !empty($r['available']) && ($r['differences']['street']['found'] ?? '') === 'Correct Road 1' && src_has($calls[0][0], 'countrycodes=nl') && src_has($calls[0][0], 'postalcode=5652') && !str_contains($calls[0][0], 'Example');
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => ['road' => 'Boezemweg','house_number' => '21a','postcode' => '2641 KG','city' => 'Pijnacker','country' => 'Nederland','country_code' => 'nl']]])];
};
$calls = [];
$r = customer_verify_online(['company' => '7Digits B.V.','street' => 'Boezemweg 21A','postcode_city' => '2641 KG - Pijnacker','country' => 'Netherlands','country_iso' => 'NL']);
$checks['7Digits production case: Nederland, 21a and postcode without hyphen produces no differences'] = !empty($r['available']) && $r['differences'] === [] && $r['suggestion']['street'] === 'Boezemweg 21A' && $r['suggestion']['postcode_city'] === '2641 KG - Pijnacker' && $r['suggestion']['country'] === 'Netherlands';
$checks['Nominatim request asks for local names first (pl11)'] = src_has($calls[0][0], 'accept-language=nl%2Cen');
$checks['comparison normalizes accents, commas, repeated spaces and the postcode separator'] = customer_verification_same('Rue de église,  12A', 'Rue de Eglise 12a') && customer_verification_same('2641 KG - Pijnacker', '2641 KG Pijnacker');
$checks['comparison does not erase meaningful internal hyphens'] = !customer_verification_same('AB-12', 'AB12');
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => ['road' => 'Boezemweg','house_number' => '21A','postcode' => '2642 KG','city' => 'Pijnacker','country' => 'Nederland','country_code' => 'nl']]])];
};
$calls = [];
$r = customer_verify_online(['company' => '7Digits B.V.','street' => 'Boezemweg 21A','postcode_city' => '2641 KG - Pijnacker','country' => 'Netherlands','country_iso' => 'NL']);
$checks['valid postcode is kept and the OSM postcode is only flagged (pl11)'] = $r['differences'] === [] && $r['suggestion']['postcode_city'] === '2641 KG - Pijnacker' && ($r['notes']['postcode_found'] ?? '') === '2642 KG';
// 2.10.1 (R13): fnCtrl/<VERSION> (<host of app.base_url>), no longer a fixed old version and the supplier's host
$checks['User-Agent is identifiable and timeout is five seconds'] = in_array('User-Agent: ' . customer_http_user_agent(), $calls[0][1], true) && str_starts_with(customer_http_user_agent(), 'fnCtrl/' . trim((string)file_get_contents(dirname(__DIR__) . '/VERSION'))) && $calls[0][2] === 5;
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => false,'status' => 0,'body' => '','error' => 'timeout'];
};
$calls = [];
$r = customer_verify_online(['company' => 'Example BV','street' => 'Road 1','postcode_city' => '5652 AC Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
$checks['timeout returns unavailable without blocking save data'] = empty($r['available']) && $r['verified_at'] === null && src_has($r['message'], 'unavailable');
$checks['technical failure history contains no response payload'] = count($GLOBALS['verify_history']) > 0 && $GLOBALS['verify_history'][0][0] === 'Customer verification failed' && src_has($GLOBALS['verify_history'][0][1], 'timeout');
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => '{"isValid":false}'];
};
$calls = [];
$r = customer_verify_online(['company' => 'Example BV','vat_number' => 'FR40303265045','country_iso' => 'FR']);
$checks['invalid VAT is surfaced'] = src_has($r['message'], 'VAT invalid') && !empty($r['available']);
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => '{}'];
};
$calls = [];
$r = customer_verify_online(['company' => 'Example Ltd','vat_number' => 'GB123456789','country' => 'United Kingdom','country_iso' => 'GB']);
$checks['GB VAT skips VIES and shows unavailable notice'] = count($calls) === 0 && src_has($r['message'], 'GB unavailable');
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => '{"isValid":true,"name":"NI Company","address":"Main Street\nBelfast BT1 1AA"}'];
};
$calls = [];
$r = customer_verify_online(['company' => 'NI Company','vat_number' => 'XI123456789','country' => 'United Kingdom','country_iso' => 'GB']);
$checks['XI VAT remains eligible for VIES'] = !empty($r['available']) && src_has($calls[0][0], '/XI/vat/123456789');
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => '{"isValid":true,"name":"---","address":"---"}'];
};
$calls = [];
$r = customer_verify_online(['company' => 'Example BV','vat_number' => 'FR40303265045','country_iso' => 'FR']);
$checks['valid VAT without returned identity is reported'] = src_has($r['message'], 'VAT valid') && !empty($r['available']);
$start = microtime(true);
customer_nominatim_throttle();
customer_nominatim_throttle();
$elapsed = microtime(true) - $start;
$checks['Nominatim throttle enforces one request per second'] = $elapsed >= 0.85;
$GLOBALS['verify_setting'] = '0';
$calls = [];
$r = customer_verify_online(['company' => 'Example BV','street' => 'Road','postcode_city' => '5652 AC Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
$checks['verification can be disabled without calling services'] = empty($r['available']) && count($calls) === 0;
$view = (string)src_file(dirname(__DIR__).'/app/views/customers.php');
$ship = (string)src_file(dirname(__DIR__).'/app/core/shipments.php');
$checks['customer save remains non-blocking when service is unavailable'] = src_has($view, 'if(customer_online_verification_enabled()&&empty(to_arr($verification)[\'available\']))') /* v1.4.0-pl6: setting + licence module */ && src_has($ship, "db_column_exists('customers','verified_at')");
$checks['recorded customer columns are guarded independently'] = src_has($view, "db_column_exists('customers','verified_at')") && src_has($view, "db_column_exists('customers','verified_source')");
foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS' : 'FAIL').' '.$label.PHP_EOL;
}
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@rmdir(dirname($GLOBALS['FN_CUSTOMER_RATE_PATH']));
@rmdir($root);
exit(in_array(false, $checks, true) ? 1 : 0);
