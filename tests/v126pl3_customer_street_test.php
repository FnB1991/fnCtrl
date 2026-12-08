<?php

declare(strict_types=1);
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
    return $key;
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $eventId = null): string
{
    return 'evt';
}
function country_iso(string $country): string
{
    return strtoupper($country) === 'NETHERLANDS' ? 'NL' : strtoupper($country);
}
function country_name_from_iso(string $iso): string
{
    return strtoupper($iso) === 'NL' ? 'Netherlands' : '';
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
$checks = [];
$calls = [];
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl3-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => ['road' => 'Boezemweg','postcode' => '2641 KG','city' => 'Pijnacker','country_code' => 'nl']]])];
};
$r = customer_verify_online(['company' => '7Digits B.V.','street' => 'Boezemweg 21A','postcode_city' => '2641 KG - Pijnacker','country' => 'Netherlands','country_iso' => 'NL']);
$checks['OSM without house number preserves typed 21A and verifies street level'] = !empty($r['verified']) && $r['differences'] === [] && $r['suggestion']['street'] === 'Boezemweg 21A' && $r['source'] === 'osm-street';
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => ['road' => 'Rue Montgallet','house_number' => '24','postcode' => '75012','city' => 'Paris','country_code' => 'fr']]])];
};
$r = customer_verify_online(['company' => 'Example','street' => '24 Rue Montgallet','postcode_city' => '75012 - Paris','country' => 'France','country_iso' => 'FR']);
$checks['prefix house number keeps user order and compares equal'] = $r['differences'] === [] && $r['suggestion']['street'] === '24 Rue Montgallet';
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = function (string $url, array $headers, int $timeout) use (&$calls): array {
    $calls[] = [$url,$headers,$timeout];
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => ['road' => 'Autre Rue','postcode' => '2641 KG','city' => 'Pijnacker','country_code' => 'nl']]])];
};
$r = customer_verify_online(['company' => 'Example','street' => 'Boezemweg 21A','postcode_city' => '2641 KG - Pijnacker','country' => 'Netherlands','country_iso' => 'NL']);
$checks['different street retains the typed house number'] = $r['suggestion']['street'] === 'Autre Rue 21A' && array_keys($r['differences']) === ['street'];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL').' '.$name.PHP_EOL;
}
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
exit(in_array(false, $checks, true) ? 1 : 0);
