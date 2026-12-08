<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$GLOBALS['verify_history'] = [];
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $value, ?string $encoding = null): string
    {
        return strtolower($value);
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
    $GLOBALS['verify_history'][] = [$type,$details];
    return 'evt';
}
function country_iso(string $country): string
{
    return 'NL';
}
function country_name_from_iso(string $iso): string
{
    return 'Netherlands';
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
$base = sys_get_temp_dir().'/fnctrl-pl6-'.bin2hex(random_bytes(5));
$GLOBALS['FN_CUSTOMER_RATE_PATH'] = $base.'.rate';
$GLOBALS['FN_CUSTOMER_PAUSE_PATH'] = $base.'.pause';
$GLOBALS['FN_CUSTOMER_HTTP_MOCK'] = static fn (string $url, array $headers, int $timeout): array => ['ok' => false,'status' => 429,'body' => 'private response body','error' => ''];
$r = customer_verify_online(['company' => 'Test BV','street' => 'Street 1','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
$event = end($GLOBALS['verify_history']);
$ok = customer_nominatim_pause_remaining() >= 590 && src_has($event[1], 'http_429') && !str_contains($event[1], 'private response body') && src_has($r['message'], 'customer_verify_paused');
if (!$ok) {
    fwrite(STDERR, "FAIL 429 reason/pause/message\n");
    exit(1);
}
$before = count($GLOBALS['verify_history']);
$r2 = customer_verify_online(['company' => 'Test BV','street' => 'Street 1','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL']);
$ok2 = count($GLOBALS['verify_history']) === $before && src_has($r2['message'], 'customer_verify_paused');
@unlink($GLOBALS['FN_CUSTOMER_RATE_PATH']);
@unlink($GLOBALS['FN_CUSTOMER_PAUSE_PATH']);
if (!$ok2) {
    fwrite(STDERR, "FAIL paused request retried or missing message\n");
    exit(1);
}
echo "PASS OSM 429 logs HTTP reason without response body, pauses for 10 minutes and suppresses repeat requests\n";
