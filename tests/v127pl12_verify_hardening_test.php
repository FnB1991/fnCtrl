<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl12: fixes from the ChatGPT review of pl11.
function setting(string $key, string $default = ''): string
{
    return $key === 'verify_customers_online' ? '1' : $default;
}
function t(string $key, array $vars = []): string
{
    return $key;
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $eventId = null): string
{
    return 'x';
}
function country_iso(string $country): string
{
    return strtoupper($country);
}
function country_name_from_iso(string $iso): string
{
    return ['NL' => 'Netherlands','DE' => 'Germany','GB' => 'United Kingdom'][strtoupper($iso)] ?? '';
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
require dirname(__DIR__).'/app/core/customer_quality.php';
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl12-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl12-pause-'.bin2hex(random_bytes(4));
$fail = 0;
function osm(array $addr): array
{
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => $addr]])];
}
function empty200(): array
{
    return ['ok' => true,'status' => 200,'body' => '[]'];
}
function mock(array $responses): void
{
    $GLOBALS['mockResponses'] = $responses;
    $GLOBALS['urls'] = [];
    $GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static function (string $url) {
        $GLOBALS['urls'][] = $url;
        if (src_has($url, 'ec.europa.eu')) {
            return $GLOBALS['viesResponse'] ?? ['ok' => false,'status' => 0,'body' => '','error' => 'transport'];
        }return array_shift($GLOBALS['mockResponses']) ?? empty200();
    };
}
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
function q(int $i): array
{
    parse_str((string)parse_url($GLOBALS['urls'][$i] ?? '', PHP_URL_QUERY), $q);
    return $q;
}
$nl = ['company' => 'Ziva Events','street' => 'Het Rondeel, Ringveste 5','postcode_city' => '3992 DD - Houten','country' => 'Netherlands','country_iso' => 'NL'];

// P0-1 retry failures are "unavailable", never "not found"
mock([empty200(),['ok' => false,'status' => 429,'body' => '']]);
$r = customer_verify_online($nl);
check('retry 429: service unavailable (no address_not_found)', empty($r['available']) && empty($r['verified']));
check('retry 429: pause registered and paused message', customer_nominatim_pause_remaining() > 0 && src_has($r['message'], 'customer_verify_paused'));
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
mock([empty200(),['ok' => false,'status' => 403,'body' => '']]);
$r = customer_verify_online($nl);
check('retry 403: service unavailable', empty($r['available']) && customer_nominatim_pause_remaining() > 0);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
mock([empty200(),['ok' => false,'status' => 0,'body' => '','error' => 'Operation timed out']]);
$r = customer_verify_online($nl);
check('retry transport failure: service unavailable, no pause', empty($r['available']) && customer_nominatim_pause_remaining() === 0 && src_has($r['message'], 'customer_verify_unavailable'));
mock([empty200(),['ok' => true,'status' => 200,'body' => 'not-json']]);
$r = customer_verify_online($nl);
check('retry invalid JSON: service unavailable', empty($r['available']));
mock([empty200(),empty200()]);
$r = customer_verify_online($nl);
check('retry valid empty result: genuinely not found', !empty($r['available']) && empty($r['verified']) && count($GLOBALS['urls']) === 2);
mock([osm(['road' => 'Ringveste','house_number' => '5','postcode' => '3992 DD','town' => 'Houten','country_code' => 'nl'])]);
customer_verify_online(['company' => 'X','street' => 'Ringveste 5','postcode_city' => '3992 DD - Houten','country' => 'Netherlands','country_iso' => 'NL']);
check('no retry when the first query finds the address', count($GLOBALS['urls']) === 1);

// P0-2 VIES can never replace a valid typed postcode
$dg = ['company' => 'Delf BV','street' => 'Verlengde Spiegelmakerstraat 16','postcode_city' => '2645 BR - Delfgauw','country' => 'Netherlands','country_iso' => 'NL','vat_number' => 'NL123456789B01'];
$GLOBALS['viesResponse'] = ['ok' => true,'status' => 200,'body' => json_encode(['isValid' => true,'name' => 'DELF BV','address' => "KANAALWEG 1\n2628EB DELFT"])];
mock([osm(['road' => 'Verlengde Spiegelmakerstraat','house_number' => '16','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'])]);
$r = customer_verify_online($dg);
check('VIES other address: delivery street and postcode kept', !isset($r['differences']['street']) && !isset($r['differences']['postcode_city']));
check('VIES other address: postcode difference flagged with source vies', ($r['notes']['postcode_found'] ?? '') === '2628EB' && ($r['notes']['postcode_source'] ?? '') === 'vies');
mock([]);
$GLOBALS['urls'] = [];
$r = customer_verify_online($dg + ['_' => 1]); // OSM returns nothing, VIES only
check('VIES only (OSM no result): valid postcode still kept', !isset($r['differences']['postcode_city']) && !isset($r['differences']['street']));
$GLOBALS['viesResponse'] = ['ok' => true,'status' => 200,'body' => json_encode(['isValid' => true,'name' => 'DELF BV','address' => "VERLENGDE SPIEGELMAKERSTRAAT 16\n2645BR DELFGAUW"])];
mock([osm(['road' => 'Verlengde Spiegelmakerstraat','house_number' => '16','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl'])]);
$r = customer_verify_online($dg);
check('VIES same address in other formatting: no differences, no flag', !isset($r['differences']['street']) && !isset($r['differences']['postcode_city']) && !isset($r['notes']['postcode_found']));
unset($GLOBALS['viesResponse']);

// P0-3 street + postcode difference together: both visible
mock([osm(['road' => 'Von-Ketteler-Straße','house_number' => '2','postcode' => '47929','town' => 'Kempen','country_code' => 'de'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Von Ketteler Str. 2','postcode_city' => '47906 - Kempen','country' => 'Germany','country_iso' => 'DE']);
check('street difference suggested and postcode kept+flagged in the same result', isset($r['differences']['street']) && !isset($r['differences']['postcode_city']) && ($r['notes']['postcode_found'] ?? '') === '47929');
$quality = file_get_contents(dirname(__DIR__).'/app/core/customer_quality.php');
check('bulk verification copies postcode_found into address_suggestion items', src_has($quality, '$suggested[\'postcode_found\']=to_str(to_arr($v[\'notes\'])[\'postcode_found\'])'));

// P1 city in other OSM levels, composite numbers, unit parts
mock([osm(['road' => 'Dorpsstraat','house_number' => '7','postcode' => '1234 AB','hamlet' => 'Klein Dorp','locality' => 'Grootstad','country_code' => 'nl'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Dorpsstraat 7','postcode_city' => '1234 AB - Grootstad','country' => 'Netherlands','country_iso' => 'NL']);
check('typed city found as OSM locality is kept', !isset($r['differences']['postcode_city']));
mock([osm(['road' => 'Hoofdstraat','house_number' => '12','postcode' => '1234 AB','city' => 'Eindhoven','country_code' => 'nl'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Hoofdstr. 12-14','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
check('range 12-14 kept while street name is corrected', ($r['suggestion']['street'] ?? '') === 'Hoofdstraat 12-14');
mock([osm(['road' => 'High Street','postcode' => 'AB1 2CD','city' => 'London','country_code' => 'gb'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Unit 4, 10 High Street','postcode_city' => 'London AB1 2CD','country' => 'United Kingdom','country_iso' => 'GB']);
check('unit and house numbers never dropped', src_has((string)$r['suggestion']['street'], '4') && src_has((string)$r['suggestion']['street'], '10'));
check('retry skips unit/apartment parts', customer_street_retry_candidate('Unit 3, Main Street 10') === 'Main Street 10' && customer_street_retry_candidate('Apt 3, Main Street 10') === 'Main Street 10' && customer_street_retry_candidate('C. Cami del Progres 28, Nave 9 Pol Ind') === 'C. Cami del Progres 28');

// P2 select-all indeterminate
$js = file_get_contents(dirname(__DIR__).'/public/assets/customer-review.js');
check('select-all has indeterminate state', src_has($js, 'selectAll.indeterminate=checked>0&&checked<all.length'));
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
exit($fail ? 1 : 0);
