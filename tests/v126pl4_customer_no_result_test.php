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
    $GLOBALS['verify_history'][] = [$type,$details];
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
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl4-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static fn (string $url, array $headers, int $timeout): array => ['ok' => true,'status' => 200,'body' => '[]'];
$r = customer_verify_online(['company' => 'No Match B.V.','street' => 'Industrial Road 12','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
$ok = !empty($r['available']) && empty($r['verified']) && $r['message'] === 'customer_verify_no_result' && $GLOBALS['verify_history'] === [];
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static fn (string $url, array $headers, int $timeout): array => ['ok' => true,'status' => 200,'body' => 'not-json'];
$r2 = customer_verify_online(['company' => 'No Match B.V.','street' => 'Industrial Road 12','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
$technical = count($GLOBALS['verify_history']) === 1 && $GLOBALS['verify_history'][0][0] === 'Customer verification failed';
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
if (!$ok || !$technical) {
    fwrite(STDERR, "FAIL OSM no-result/technical-error distinction\n");
    exit(1);
}echo "PASS OSM valid no-result is not logged; malformed JSON is logged as technical failure\n";
