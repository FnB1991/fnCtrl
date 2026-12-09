<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl11: OSM suggestions must use local names and never lose data already in the record.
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
    return ['NL' => 'Netherlands','DE' => 'Germany','AM' => 'Armenia'][strtoupper($iso)] ?? '';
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
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl11-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl11-pause-'.bin2hex(random_bytes(4));
$fail = 0;
$urls = [];
function osm(array $addr): string
{
    return json_encode([['address' => $addr]]);
}
function mock(array $bodies): void
{
    $GLOBALS['mockBodies'] = $bodies;
    $GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static function (string $url) {
        $GLOBALS['urls'][] = $url;
        $b = array_shift($GLOBALS['mockBodies']);
        return ['ok' => true,'status' => 200,'body' => $b ?? '[]'];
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
function lang_of(string $url): string
{
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    return (string)($q['accept-language'] ?? '');
}

// 1. Den Haag stays Den Haag (local language requested)
$GLOBALS['urls'] = [];
mock([osm(['road' => 'Tauber','house_number' => '3','postcode' => '2491 DB','city' => 'Den Haag','country_code' => 'nl'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Tauber 3','postcode_city' => '2491 DB - Den Haag','country' => 'Netherlands','country_iso' => 'NL']);
check('NL query asks Dutch names first', str_starts_with(lang_of($GLOBALS['urls'][0]), 'nl'));
check('Den Haag verified without differences', !empty($r['verified']) && !$r['differences']);

// 2. Saryan 4/55: OSM has no house number -> street with number is kept
$GLOBALS['urls'] = [];
mock([osm(['road' => 'Saryan Street','postcode' => '0002','city' => 'Yerevan','country_code' => 'am'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Saryan 4/55','postcode_city' => '0002 - Yerevan','country' => 'Armenia','country_iso' => 'AM']);
check('non-Latin country keeps English', lang_of($GLOBALS['urls'][0]) === 'en');
check('house number never dropped (slash number kept, pl13)', ($r['suggestion']['street'] ?? '') === 'Saryan Street 4/55');

// 3. Hüllhorst (municipality) vs Schnathorst (village)
mock([osm(['road' => 'Bredenhop','house_number' => '20','postcode' => '32609','village' => 'Schnathorst','municipality' => 'Hüllhorst','country_code' => 'de'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Bredenhop 20','postcode_city' => '32609 - Hüllhorst','country' => 'Germany','country_iso' => 'DE']);
check('municipality kept when OSM returns a district', !isset($r['differences']['postcode_city']));

// 4. Valid postcode differs -> kept, flagged
mock([osm(['road' => 'Verlengde Spiegelmakerstraat','house_number' => '16','postcode' => '2645 LT','city' => 'Delfgauw','country_code' => 'nl'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Verlengde Spiegelmakerstraat 16','postcode_city' => '2645 BR - Delfgauw','country' => 'Netherlands','country_iso' => 'NL']);
check('valid postcode not replaced', !isset($r['differences']['postcode_city']));
check('postcode mismatch flagged in notes', ($r['notes']['postcode_found'] ?? '') === '2645 LT' && ($r['notes']['postcode_source'] ?? '') === 'osm');

// 5. Invalid postcode can still be corrected
mock([osm(['road' => 'Tauber','house_number' => '3','postcode' => '2491 DB','city' => 'Den Haag','country_code' => 'nl'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Tauber 3','postcode_city' => '249 - Den Haag','country' => 'Netherlands','country_iso' => 'NL']);
check('invalid postcode gets suggestion', ($r['differences']['postcode_city']['found'] ?? '') === '2491 DB - Den Haag');

// 6. Retry with the numbered part; building name kept
$GLOBALS['urls'] = [];
mock(['[]',osm(['road' => 'Ringveste','house_number' => '5','postcode' => '3992 DD','town' => 'Houten','country_code' => 'nl'])]);
$r = customer_verify_online(['company' => 'Ziva Events','street' => 'Het Rondeel, Ringveste 5','postcode_city' => '3992 DD - Houten','country' => 'Netherlands','country_iso' => 'NL']);
parse_str((string)parse_url($GLOBALS['urls'][1] ?? '', PHP_URL_QUERY), $q2);
check('retry queries only the numbered part', ($q2['street'] ?? '') === 'Ringveste 5');
check('retry match verifies and keeps full street', !empty($r['verified']) && !$r['differences']);

// 7. Real improvements still suggested
mock([osm(['road' => 'Von-Ketteler-Straße','house_number' => '2','postcode' => '47906','town' => 'Kempen','country_code' => 'de'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Von Ketteler Str. 2','postcode_city' => '47906 - Kempen','country' => 'Germany','country_iso' => 'DE']);
check('genuine street correction still suggested', ($r['differences']['street']['found'] ?? '') === 'Von-Ketteler-Straße 2');

// 8. Review types
check('not_found and postcode_mismatch are not applicable', !customer_review_type_applicable('address_not_found') && !customer_review_type_applicable('postcode_mismatch') && customer_review_type_applicable('address_suggestion'));
check('postcode formats shared with normalization', customer_postcode_format_ok('2645 BR', 'NL') && !customer_postcode_format_ok('249', 'NL'));
$view = src_file(dirname(__DIR__).'/app/views/customers-review.php');
check('review view hides Apply for non-applicable types and translates type labels', src_has($view, 'customer_review_type_applicable(to_str($item[\'item_type\']))') && src_has($view, "t('customer_review_type_'.to_str(\$item['item_type']))") && !str_contains($view, '<option value="">All</option>'));
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
exit($fail ? 1 : 0);
