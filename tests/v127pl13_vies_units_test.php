<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl13: second ChatGPT review of pl12 — OSM failure isolation, incomplete VIES address, unit/apartment numbers.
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
    return ['NL' => 'Netherlands','GB' => 'United Kingdom','AM' => 'Armenia'][strtoupper($iso)] ?? '';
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
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl13-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl13-pause-'.bin2hex(random_bytes(4));
$fail = 0;
function osm(array $addr): array
{
    return ['ok' => true,'status' => 200,'body' => json_encode([['address' => $addr]])];
}
function empty200(): array
{
    return ['ok' => true,'status' => 200,'body' => '[]'];
}
function vies(bool $valid, string $address = '', string $name = 'X BV'): array
{
    return ['ok' => true,'status' => 200,'body' => json_encode(['isValid' => $valid,'name' => $name,'address' => $address])];
}
function mock(array $osm, ?array $vies = null): void
{
    $GLOBALS['osmQ'] = $osm;
    $GLOBALS['viesR'] = $vies;
    $GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static function (string $url) {
        if (src_has($url, 'ec.europa.eu')) {
            return $GLOBALS['viesR'] ?? ['ok' => false,'status' => 0,'body' => '','error' => 'transport'];
        }return array_shift($GLOBALS['osmQ']) ?? empty200();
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
function unpause(): void
{
    @unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
}
$rondeel = ['company' => 'Ziva Events','street' => 'Het Rondeel, Ringveste 5','postcode_city' => '3992 DD - Houten','country' => 'Netherlands','country_iso' => 'NL','vat_number' => 'NL123456789B01'];
$delf = ['company' => 'Delf BV','street' => 'Verlengde Spiegelmakerstraat 16','postcode_city' => '2645 BR - Delfgauw','country' => 'Netherlands','country_iso' => 'NL','vat_number' => 'NL123456789B01'];
$osmDelf = osm(['road' => 'Verlengde Spiegelmakerstraat','house_number' => '16','postcode' => '2645 BR','city' => 'Delfgauw','country_code' => 'nl']);

// P0.1 OSM failure + VIES answer
foreach ([429,403] as $code) {
    mock([empty200(),['ok' => false,'status' => $code,'body' => '']], vies(false));
    $r = customer_verify_online($rondeel);
    unpause();
    check("retry $code + VIES isValid=false: unavailable (never address_not_found)", empty($r['available']) && empty($r['verified']));
    mock([empty200(),['ok' => false,'status' => $code,'body' => '']], vies(true, "RINGVESTE 5\n3992DD HOUTEN"));
    $r = customer_verify_online($rondeel);
    unpause();
    check("retry $code + VIES valid: still not verified (delivery address not checked)", empty($r['available']) && empty($r['verified']) && empty($r['verified_at']));
}
mock([['ok' => false,'status' => 429,'body' => '']], vies(false));
$r = customer_verify_online($delf);
unpause();
check('first query 429 + VIES invalid: unavailable', empty($r['available']));
mock([['ok' => false,'status' => 0,'body' => '','error' => 'timeout']], vies(false));
$r = customer_verify_online($delf);
check('first query transport failure + VIES invalid: unavailable', empty($r['available']));
mock([$osmDelf], vies(false));
$r = customer_verify_online($delf);
check('OSM answered + VIES invalid: OSM verification still counts', !empty($r['available']) && !empty($r['verified']));
mock([], vies(true));
$r = customer_verify_online(['company' => 'X','street' => '','postcode_city' => '','country' => 'Netherlands','country_iso' => 'NL','vat_number' => 'NL123456789B01']);
check('VIES-only (no address to check) keeps previous behaviour', !empty($r['available']) && !empty($r['verified']));

// P0.2 incomplete VIES address
mock([$osmDelf], vies(true, 'KANAALWEG 1'));
$r = customer_verify_online($delf);
check('VIES street without postcode: delivery street kept', ($r['suggestion']['street'] ?? '') === 'Verlengde Spiegelmakerstraat 16' && !isset($r['differences']['street']));
mock([$osmDelf], vies(true, "KANAALWEG 1\nDELFT"));
$r = customer_verify_online($delf);
check('VIES street + city without postcode: delivery address kept', !isset($r['differences']['street']) && !isset($r['differences']['postcode_city']));
mock([$osmDelf], vies(true, "KANAALWEG 1\n2628EB DELFT"));
$r = customer_verify_online($delf);
check('OSM + VIES with different postcodes: delivery kept, VIES postcode flagged', !isset($r['differences']['street']) && !isset($r['differences']['postcode_city']) && ($r['notes']['postcode_source'] ?? '') === 'vies' && ($r['notes']['postcode_found'] ?? '') === '2628EB');
mock([$osmDelf], vies(true, "VERLENGDE SPIEGELMAKERSTRAAT 16\n2645BR DELFGAUW"));
$r = customer_verify_online($delf);
check('VIES same place (same postcode): accepted, no noise', !isset($r['differences']['street']) && !isset($r['differences']['postcode_city']) && !isset($r['notes']['postcode_found']));
mock([osm(['road' => 'Ringveste','house_number' => '5','postcode' => '3992 DD','town' => 'Houten','country_code' => 'nl'])], vies(true, "VERLENGDE SPIEGELMAKERSTRAAT 16\n2645BR DELFGAUW"));
$r = customer_verify_online(array_merge($rondeel, ['street' => 'Ringveste 5']));
check('VIES (other place) never mixed with typed postcode', ($r['suggestion']['street'] ?? '') === 'Ringveste 5' && !isset($r['differences']['street']));
mock([osm(['road' => 'Ringveste','house_number' => '5','postcode' => '3992 DD','town' => 'Houten','country_code' => 'nl'])]);
$r = customer_verify_online(array_merge($rondeel, ['vat_number' => '']));
check('building name kept when OSM matches on the first query', ($r['suggestion']['street'] ?? '') === 'Het Rondeel, Ringveste 5' && !isset($r['differences']['street']));
mock([osm(['road' => 'Hoofdstraat','house_number' => '10','postcode' => '1234 AB','city' => 'Eindhoven','country_code' => 'nl'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Gebouw B, Hoofdstr. 10','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
check('street segment corrected, building part kept', ($r['suggestion']['street'] ?? '') === 'Gebouw B, Hoofdstraat 10');

// P1 units, apartments, slash numbers
mock([osm(['road' => 'Main Street','house_number' => '10','postcode' => 'AB1 2CD','city' => 'London','country_code' => 'gb'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Apt 3, Main Street 10','postcode_city' => 'London AB1 2CD','country' => 'United Kingdom','country_iso' => 'GB']);
check('Apt 3, Main Street 10: apartment kept', src_has((string)$r['suggestion']['street'], 'Apt 3') && src_has((string)$r['suggestion']['street'], '10'));
mock([osm(['road' => 'High Street','house_number' => '10','postcode' => 'AB1 2CD','city' => 'London','country_code' => 'gb'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Unit 4, 10 High Street','postcode_city' => 'London AB1 2CD','country' => 'United Kingdom','country_iso' => 'GB']);
check('Unit 4, 10 High Street: unit kept', src_has((string)$r['suggestion']['street'], 'Unit 4'));
foreach (['Suite 200, Main Street 10' => 'Suite 200','Main Street 10, Bus 2' => 'Bus 2','Apartment 7, Main Street 10' => 'Apartment 7'] as $typed => $part) {
    mock([osm(['road' => 'Main Street','house_number' => '10','postcode' => 'AB1 2CD','city' => 'London','country_code' => 'gb'])]);
    $r = customer_verify_online(['company' => 'X','street' => $typed,'postcode_city' => 'London AB1 2CD','country' => 'United Kingdom','country_iso' => 'GB']);
    check("$typed: '$part' kept", src_has((string)$r['suggestion']['street'], $part));
}
mock([osm(['road' => 'Saryan Street','postcode' => '0002','city' => 'Yerevan','country_code' => 'am'])]);
$r = customer_verify_online(['company' => 'X','street' => 'Saryan 4/55','postcode_city' => '0002 - Yerevan','country' => 'Armenia','country_iso' => 'AM']);
check('Saryan 4/55: slash number kept', src_has((string)$r['suggestion']['street'], '4/55'));
$p = customer_split_street_number('Saryan 4/55');
check('split recognises slash numbers', $p['name'] === 'Saryan' && $p['number'] === '4/55');
$p = customer_split_street_number('Hoofdstraat 12-14');
check('split still recognises ranges', $p['name'] === 'Hoofdstraat' && $p['number'] === '12-14');
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
unpause();
exit($fail ? 1 : 0);
