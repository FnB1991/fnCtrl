<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl20: findings from the production queue after pl19 (real cases).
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
function country_iso(string $c): string
{
    return strtoupper($c);
}
function country_name_from_iso(string $iso): string
{
    return ['GB' => 'United Kingdom','SE' => 'Sweden','FR' => 'France','RS' => 'Serbia','DE' => 'Germany','NL' => 'Netherlands','GE' => 'Georgia'][strtoupper($iso)] ?? '';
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
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl20-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl20-pause-'.bin2hex(random_bytes(4));
$urls = [];
function run(array $addr, string $street, string $pc, string $iso): array
{
    $GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static function (string $url) use ($addr, $iso) {
        $GLOBALS['urls'][] = $url;
        return ['ok' => true,'status' => 200,'body' => json_encode([['address' => $addr + ['country_code' => strtolower($iso)]]])];
    };
    return customer_verify_online(['company' => 'X','street' => $street,'postcode_city' => $pc,'country' => country_name_from_iso($iso),'country_iso' => $iso]);
}

// 1. kept postcode never combined with the city of another place
$r = run(['road' => 'Percy Road','house_number' => '2','postcode' => 'CR4 4JU','city' => 'Greater London'], '2 Percy Road, North Finchley', 'N12 8BU - London', 'GB');
check('N12 8BU London: postcode AND city kept when OSM found another postcode', ($r['suggestion']['postcode_city'] ?? '') === 'N12 8BU - London' && !isset($r['differences']['postcode_city']));
check('N12 8BU London: both differences flagged', ($r['notes']['postcode_found'] ?? '') === 'CR4 4JU' && ($r['notes']['city_found'] ?? '') === 'Greater London' && empty($r['verified_at']));
$r = run(['road' => 'Fredsforsstigen','house_number' => '22-24','postcode' => '168 65','city' => 'Stockholm'], 'Fredsforsstigen 22-24', '168 66 - Bromma', 'SE');
check('Bromma kept (OSM 168 65 Stockholm)', !isset($r['differences']['postcode_city']) && ($r['notes']['city_found'] ?? '') === 'Stockholm');
$r = run(['road' => 'Schlitzer Straße','house_number' => '8','postcode' => '60386','city' => 'Frankfurt am Main'], 'Schlitzerstrasse 8', '30386 - Frankfurt', 'DE');
check('street still corrected while postcode/city flagged (Schlitzer Straße 8)', ($r['differences']['street']['found'] ?? '') === 'Schlitzer Straße 8' && !isset($r['differences']['postcode_city']) && ($r['notes']['postcode_found'] ?? '') === '60386');
$r = run(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Eindhoven'], 'Hoofdstraat 1', '5611 AA - Eindhovn', 'NL');
check('same postcode typo still suggested (no regression)', ($r['differences']['postcode_city']['found'] ?? '') === '5611 AA - Eindhoven');
// 2. script
$GLOBALS['urls'] = [];
$r = run(['road' => 'Цара Душана','house_number' => '212','postcode' => '11080','city' => 'Земун'], 'Cara Dusana 212, ZEMUN', '11080 - Beograd', 'RS');
check('Serbia asks Latin Serbian names', src_has(rawurldecode($GLOBALS['urls'][0] ?? ''), 'accept-language=sr-Latn,en'));
check('Latin record never gets a Cyrillic street/city', ($r['suggestion']['street'] ?? '') === 'Cara Dusana 212, ZEMUN' && ($r['suggestion']['postcode_city'] ?? '') === '11080 - Beograd' && !$r['differences']);
$r = run(['road' => 'Mike Alasa','house_number' => '9','postcode' => '11000','city' => 'Beograd'], 'Mike Alasa 9', '11000 - Beograd', 'RS');
check('Latin OSM answer still verifies normally', !empty($r['verified']) && !$r['differences']);
// 3. house-number letters
$r = run(['road' => "Rue de l'Abbaye",'house_number' => '28','postcode' => '75006','city' => 'Paris'], "28 B Rue de l'Abbaye", '75006 - Paris', 'FR');
check('28 B: letter not dropped', ($r['suggestion']['street'] ?? '') === "28 B Rue de l'Abbaye" && !isset($r['differences']['street']));
$r = run(['road' => 'Lilla Brogatan','house_number' => '3B','postcode' => '252 25','city' => 'Helsingborg'], 'Lilla Brogatan 3', '252 25 - Helsingborg', 'SE');
check('3 -> 3B: letter not added', ($r['suggestion']['street'] ?? '') === 'Lilla Brogatan 3');
$r = run(['road' => 'Walter-Gropius-Straße','house_number' => '12a','postcode' => '80807','city' => 'München'], 'Walter Gropius Strasse 12A', '80807 - München', 'DE');
check('12A vs 12a: same letter, street correction kept', ($r['differences']['street']['found'] ?? '') === 'Walter-Gropius-Straße 12a');
$r = run(['road' => 'Chanturia Street','house_number' => '5','postcode' => '0108','city' => 'Tbilisi'], '5 Chanturia', '0108 - Tbilisi', 'GE');
check('"5 Chanturia": the C of the street name is not read as a house letter (correction still offered)', ($r['differences']['street']['found'] ?? '') === '5 Chanturia Street');
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
exit($fail ? 1 : 0);
