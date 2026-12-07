<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl15: similarity separates a typo from a case to review; it never hides a city difference.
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
    return ['NL' => 'Netherlands','DE' => 'Germany'][strtoupper($iso)] ?? '';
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
require "$root/app/core/customer_verification.php";
require "$root/app/core/customer_quality.php";
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl15-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl15-pause-'.bin2hex(random_bytes(4));
function run(array $addr, string $street, string $pc, string $iso = 'NL'): array
{
    $GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static fn () => ['ok' => true,'status' => 200,'body' => json_encode([['address' => $addr + ['country_code' => strtolower($iso)]]])];
    return customer_verify_online(['company' => 'X','street' => $street,'postcode_city' => $pc,'country' => $iso === 'NL' ? 'Netherlands' : 'Germany','country_iso' => $iso]);
}
function pct(string $a, string $b): float
{
    similar_text(customer_verification_normalize($a), customer_verification_normalize($b), $p);
    return $p;
}

// 1. Hüllhorst / Schnathorst
$r = run(['road' => 'Bredenhop','house_number' => '20','postcode' => '32609','village' => 'Schnathorst'], 'Bredenhop 20', '32609 - Hüllhorst', 'DE');
check('Hüllhorst/Schnathorst: typed kept, OSM city flagged, not stored as verified', !isset($r['differences']['postcode_city']) && ($r['notes']['city_found'] ?? '') === 'Schnathorst' && empty($r['verified_at']) && !empty($r['available']));
// 2. Eindhovn typo
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Eindhoven'], 'Hoofdstraat 1', '5611 AA - Eindhovn');
check('Eindhovn/Eindhoven (typo): normal applicable suggestion', ($r['differences']['postcode_city']['found'] ?? '') === '5611 AA - Eindhoven' && !isset($r['notes']['city_found']));
// 3. Veldhoven / Eindhoven (the case found by the review): must be visible
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Eindhoven'], 'Hoofdstraat 1', '5611 AA - Veldhoven');
check('Veldhoven/Eindhoven: never silently verified, Eindhoven flagged', ($r['notes']['city_found'] ?? '') === 'Eindhoven' && empty($r['verified_at']));
// 4. exactly 80% and just below
check('fixture: abcde/abcdx is exactly 80%', abs(pct('abcde', 'abcdx') - 80.0) < 0.001);
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Abcdx'], 'Hoofdstraat 1', '5611 AA - Abcde');
check('exactly 80%: treated as typo (suggestion)', isset($r['differences']['postcode_city']) && !isset($r['notes']['city_found']));
check('fixture: abcde/abxyz is below 80%', pct('abcde', 'abxyz') < 80.0);
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Abxyz'], 'Hoofdstraat 1', '5611 AA - Abcde');
check('below 80%: kept and flagged (review)', !isset($r['differences']['postcode_city']) && ($r['notes']['city_found'] ?? '') === 'Abxyz');
// 5. a typo below 80% is still visible (flagged), never hidden
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Eindhoven'], 'Hoofdstraat 1', '5611 AA - Ehvn');
check('fixture: Ehvn/Eindhoven below 80%', pct('Ehvn', 'Eindhoven') < 80.0);
check('heavy typo below 80%: flagged, not hidden', ($r['notes']['city_found'] ?? '') === 'Eindhoven' && empty($r['verified_at']));
// 6. typed city in OSM levels: kept, nothing flagged
foreach (['county','municipality','locality','state_district','borough'] as $level) {
    $r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','village' => 'Klein',$level => 'Grootstad'], 'Hoofdstraat 1', '5611 AA - Grootstad');
    check("typed city found as OSM $level: kept, not flagged, verified", !isset($r['differences']['postcode_city']) && !isset($r['notes']['city_found']) && !empty($r['verified_at']));
}
// 7. different (valid) postcode: postcode flag, city rule not applied
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5612 BB','city' => 'Eindhoven'], 'Hoofdstraat 1', '5611 AA - Veldhoven');
check('different valid postcode: postcode kept and flagged', ($r['notes']['postcode_found'] ?? '') === '5612 BB' && empty($r['verified_at']));
// 8. invalid typed postcode: OSM correction still suggested
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Eindhoven'], 'Hoofdstraat 1', '561 - Eindhoven');
check('invalid typed postcode: OSM postcode suggested', ($r['differences']['postcode_city']['found'] ?? '') === '5611 AA - Eindhoven');
// 9. same city: verified with timestamp
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Eindhoven'], 'Hoofdstraat 1', '5611 AA - Eindhoven');
check('clean match: verified and timestamped', !empty($r['verified']) && !empty($r['verified_at']) && !$r['differences']);
// 10. backend + UI + translations
check('city_mismatch is not applicable', !customer_review_type_applicable('city_mismatch'));
$q = file_get_contents("$root/app/core/customer_quality.php");
check('bulk verification enqueues city_mismatch and carries city_found into suggestions', src_has($q, "'city_mismatch'") && src_has($q, "\$suggested['city_found']="));
$view = file_get_contents("$root/app/views/customers-review.php");
check('review screen lists and shows city_mismatch', src_has($view, "'city_mismatch'") && src_has($view, "customer_review_city_found"));
foreach (['en','pt','nl'] as $l) {
    $T = require "$root/lang/$l.php";
    $found = (string)($T['customer_review_city_found'] ?? '');
    $mismatch = (string)($T['customer_verify_city_mismatch'] ?? '');
    check("$l translations for city_mismatch use {city}", isset($T['customer_review_type_city_mismatch']) && str_contains($found,'{city}') && str_contains($found,'{source}') && str_contains($mismatch,'{city}'));
}
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
exit($fail ? 1 : 0);
