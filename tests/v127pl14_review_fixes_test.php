<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl14: acceptance run in production — placeholders and same-postcode city level.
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
// 1. Real language files: placeholders use {name}, never :name, in the keys added since pl11
// TST-01: reads the loaded language arrays (not the file text), so the check is independent of the file layout
foreach (['en','pt','nl'] as $l) {
    $T = require "$root/lang/$l.php";
    foreach (['customer_review_postcode_found' => ['{postcode}','{source}'],'customer_verify_postcode_mismatch' => ['{postcode}']] as $k => $need) {
        $v = is_string($T[$k] ?? null) ? $T[$k] : '';
        $ok = $v !== '';
        foreach ($need as $ph) {
            $ok = $ok && str_contains($v, $ph);
        }
        check("$l $k uses {placeholders}", $ok && !preg_match('/(?<![a-z]):(postcode|source)\b/', $v));
    }
    $colon = array_filter($T, static fn ($v, $k) => is_string($k) && preg_match('/^customer_(review|verify)_[a-z_]+$/', $k) && is_string($v) && preg_match('/(?<![a-zA-Z0-9]):[a-z_]{3,}\b/', $v), ARRAY_FILTER_USE_BOTH);
    check("$l has no :word placeholders in customer_review_/customer_verify_ keys", $colon === []);
}
// 2. Same postcode, clearly different city name -> typed city kept; typo still suggested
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
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = sys_get_temp_dir().'/fnctrl-pl14-rate-'.bin2hex(random_bytes(4));
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = sys_get_temp_dir().'/fnctrl-pl14-pause-'.bin2hex(random_bytes(4));
function osmOnce(array $addr): void
{
    $GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static fn () => ['ok' => true,'status' => 200,'body' => json_encode([['address' => $addr]])];
}
osmOnce(['road' => 'Bredenhop','house_number' => '20','postcode' => '32609','village' => 'Schnathorst','county' => 'Kreis Minden-Lübbecke','country_code' => 'de']);
$r = customer_verify_online(['company' => 'Wortmann AG','street' => 'Bredenhop 20','postcode_city' => '32609 - Hüllhorst','country' => 'Germany','country_iso' => 'DE']);
check('Hüllhorst kept and Schnathorst flagged for review (pl15)', !isset($r['differences']['postcode_city']) && ($r['notes']['city_found'] ?? '') === 'Schnathorst' && empty($r['verified_at']));
osmOnce(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5611 AA','city' => 'Eindhoven','country_code' => 'nl']);
$r = customer_verify_online(['company' => 'X','street' => 'Hoofdstraat 1','postcode_city' => '5611 AA - Eindhovn','country' => 'Netherlands','country_iso' => 'NL']);
check('typo in city still suggested (Eindhovn -> Eindhoven)', ($r['differences']['postcode_city']['found'] ?? '') === '5611 AA - Eindhoven');
osmOnce(['road' => 'Hoofdstraat','house_number' => '1','postcode' => '5612 BB','city' => 'Eindhoven','country_code' => 'nl']);
$r = customer_verify_online(['company' => 'X','street' => 'Hoofdstraat 1','postcode_city' => '5611 - Veldhoven','country' => 'Netherlands','country_iso' => 'NL']);
check('different postcode + different city (invalid typed postcode) still suggested', isset($r['differences']['postcode_city']));
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
exit($fail ? 1 : 0);
