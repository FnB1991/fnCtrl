<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
require_once dirname(__DIR__) . '/app/core/typed.php';
$GLOBALS['audit_events'] = [];
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $eventId = null): string
{
    $GLOBALS['audit_events'][] = compact('sh', 'type', 'before', 'after', 'details', 'source');
    return 'test-event-id';
}
$source = (string)file_get_contents(dirname(__DIR__).'/app/core/helpers.php');
if (!preg_match('/function audit_party_change\(.*?\n\}/s', $source, $m)) {
    fwrite(STDERR, "FAIL audit helper missing\n");
    exit(1);
}
eval($m[0]);
$before = ['company' => 'Old BV','street' => 'Old Street 12','postcode_city' => '1234 AB - Eindhoven','country' => 'Netherlands','country_iso' => 'NL','vat_number' => 'NL123','active' => 1];
$after = ['company' => 'New BV','street' => 'New Street 99','postcode_city' => '5678 CD - Eindhoven','country' => 'Germany','country_iso' => 'DE','vat_number' => 'NL999','active' => 0];
audit_party_change('customer', 42, $before, $after, 'Customer updated');
$e = $GLOBALS['audit_events'][0] ?? [];
$expected = ['company','street','postcode_city','country','country_iso','vat_number','active'];
$ok = ($e['before'] ?? null) === $before && ($e['after'] ?? null) === $after && src_has((string)($e['details'] ?? ''), 'customer #42') && src_has((string)($e['details'] ?? ''), 'company, street, postcode_city, country, country_iso, vat_number, active');
if (!$ok) {
    fwrite(STDERR, "FAIL complete before/after audit payload\n");
    exit(1);
}
echo "PASS customer #42 audit stores exact reversible before/after values for all seven required fields\n";
