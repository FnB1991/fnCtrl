<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.3.0 data quality (V1-V5): server-side checks that used to rely on the browser or on the database.
 *  V1 consignee street, postcode/city and country required; gross weight above zero; net weight not above gross.
 *  V2 one operating timezone (app_timezone()) instead of hardcoded Europe/Amsterdam.
 *  V3 a correction opened before someone else's save is refused (optimistic lock on rev + last_change_at).
 *  V4 text longer than its column gets a field message instead of a database error.
 *  V5 invalid dates in the Shipments filter are ignored.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP v230_data_quality (pdo_sqlite not available)\n";
    exit(0);
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT, description TEXT)');
$pdo->exec('CREATE TABLE sh_counters(period TEXT PRIMARY KEY, last_no INTEGER NOT NULL DEFAULT 0)');
function db(): PDO
{
    return $GLOBALS['pdo'];
}
function current_user(): ?array
{
    return null;
}
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
date_default_timezone_set('Europe/Amsterdam');

$base = ['company' => 'ACME BV', 'street' => 'Main 1', 'postcode_city' => '1000 AA Amsterdam', 'country' => 'Netherlands',
    'pallets' => '2', 'ctn' => '10', 'gross_kg' => '120.5', 'net_kg_manual' => '', 'goods' => 'Computer parts', 'instructions' => '',
    'planned_carrier' => '', 'sh_mode' => 'manual', 'manual_sh' => 'NL2612-0001', 'manual_reason' => 'Test shipment', 'crn' => [], 'po' => []];
$errs = static function (array $over) use ($base): array {
    $r = validate_shipment(array_replace($base, $over));
    return $r['errors'] ?? $r[0] ?? [];
};
$has = static fn (array $e, string $needle): bool => (bool)array_filter($e, static fn ($m) => src_has((string)$m, $needle));

$ok = $errs([]);
check('V1 baseline has no address or weight error', !$has($ok, 'is required') && !$has($ok, 'Gross weight') && !$has($ok, 'too long'));
foreach (['street' => 'Street', 'postcode_city' => 'Postcode/city', 'country' => 'Country'] as $k => $label) {
    check("V1 empty $k is refused", in_array($label . ' is required.', $errs([$k => '  ']), true));
}
check('V1 gross weight 0 refused', $has($errs(['gross_kg' => '0']), 'Gross weight'));
check('V4 gross weight above the column refused', $has($errs(['gross_kg' => '100000000']), 'Gross weight'));
check('V1 net above gross refused', in_array(t('err_net_above_gross'), $errs(['net_kg_manual' => '200']), true));
check('V1 net equal to gross accepted', !in_array(t('err_net_above_gross'), $errs(['net_kg_manual' => '120.5']), true));
check('V4 company over 190 characters refused', $has($errs(['company' => str_repeat('A', 191)]), 'maximum 190'));
check('V4 multibyte company of 190 characters accepted', !$has($errs(['company' => str_repeat('É', 190)]), 'too long'));
check('V4 goods over 200 refused', $has($errs(['goods' => str_repeat('g', 201)]), 'maximum 200'));
check('V4 carrier over 150 refused', $has($errs(['planned_carrier' => str_repeat('c', 151)]), 'maximum 150'));
check('V4 cartons over the column refused', in_array(t('err_qty'), $errs(['ctn' => '10000000']), true));

// V2: no hardcoded zone left in the application, and app_timezone follows the configured zone
$left = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php' || str_ends_with($f->getPathname(), 'core/bootstrap.php')) {
        continue;
    }
    if (src_has((string)file_get_contents($f->getPathname()), "DateTimeZone('Europe/Amsterdam')")) {
        $left[] = $f->getFilename();
    }
}
check('V2 no hardcoded Europe/Amsterdam outside bootstrap: ' . implode(',', $left), $left === []);
date_default_timezone_set('Europe/Lisbon');
check('V2 app_timezone follows the configured timezone', app_timezone()->getName() === 'Europe/Lisbon');
date_default_timezone_set('Europe/Amsterdam');

// V3: the lock is in save_shipment and the correction form posts both values
$core = (string)file_get_contents($root . '/app/core/shipments.php');
check('V3 save_shipment compares expected_rev and expected_change', src_has($core, "\$d['expected_rev']") && src_has($core, "\$d['expected_change']") && src_has($core, "err_correction_conflict"));
$form = (string)file_get_contents($root . '/app/views/new.php');
check('V3 correction form posts expected_rev and expected_change', src_has($form, 'name="expected_rev"') && src_has($form, 'name="expected_change"'));
$msg = t('err_correction_conflict', ['user' => 'Ana', 'time' => '04-12-2026 10:00']);
check('V3 conflict message names user and time', src_has($msg, 'Ana') && src_has($msg, '04-12-2026 10:00'));

// V5: the Shipments filter only accepts real calendar dates
$view = (string)file_get_contents($root . '/app/views/shipments.php');
check('V5 shipments view validates dates with checkdate', src_has($view, 'checkdate(') && src_has($view, '$dateFrom=$validYmd($dateFrom)'));
exit($fail ? 1 : 0);
