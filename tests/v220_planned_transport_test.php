<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2.2.0: optional planned transport details on the CMR (planned pickup date, driver name, truck and trailer plates)
 * and the automatic CMR date.
 *
 * Part 1 runs the real save_shipment() / validate_shipment() against the shared SQLite shim
 * (tests/_fn_shipment_sqlite_shim.php) with migration 027's columns added, so the "migration applied" path is
 * exercised end to end. The "migration not yet applied" path (no planned_* columns) is the one every other
 * save_shipment() test in this suite already runs, since the shim's base schema has no such columns.
 * Part 2 is static wiring: migration 027, the form, the CMR print layer, the Outbound list and the history view.
 * SQLite only: nothing here is MariaDB, a real HTTP request or the real print output.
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
    echo "SKIP v220_planned_transport (pdo_sqlite not available)\n";
    exit(0);
}

require $root . '/tests/_fn_shipment_sqlite_shim.php';
function current_user(): ?array
{
    return ['login' => 'joao', 'role' => 'operator'];
}
function db(): PDO
{
    return $GLOBALS['pdo'];
}
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/customer_quality.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
date_default_timezone_set('Europe/Amsterdam');

// ---- Part 1: migration 027 applied ---------------------------------------------------------------
$GLOBALS['pdo'] = fn_build_test_db(true);
$GLOBALS['FN_LAST_CUSTOMER_CREATED'] = false;
$colIns = $GLOBALS['pdo']->prepare('INSERT INTO information_schema.COLUMNS(TABLE_SCHEMA,TABLE_NAME,COLUMN_NAME) VALUES(?,?,?)');
foreach (['planned_pickup_date', 'planned_driver_name', 'planned_truck_plate', 'planned_trailer_plate'] as $c) {
    $GLOBALS['pdo']->exec("ALTER TABLE shipments ADD COLUMN $c TEXT NULL");
    $colIns->execute(['main', 'shipments', $c]);
}
$inf = ref_infer(['2611NNR370001', '2611NNR370002', '2612NNR380003'], 2026);
$GLOBALS['pdo']->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config',?)")->execute([(string)json_encode(['mode' => 'reference', 'segments' => $inf['segments'], 'extra' => true, 'examples' => []])]);
check('shipment_planned_transport_ready(): true once the 027 columns exist', shipment_planned_transport_ready());

function v220_payload(array $o = []): array
{
    return array_merge([
        'company' => 'Acme Logistics BV', 'street' => 'Teststraat 1', 'postcode_city' => '1234 AB - Eindhoven',
        'country' => 'Netherlands', 'country_iso' => 'NL', 'pallets' => '2', 'ctn' => '10', 'gross_kg' => '100.00',
        'po' => [], 'planned_carrier' => 'Northline Freight B.V.',
        // a CMR date in the form must be ignored: the server sets it
        'cmr_date' => '2020-01-01',
    ], $o);
}
function v220_row(string $sh): array
{
    $q = $GLOBALS['pdo']->prepare('SELECT * FROM shipments WHERE sh=?');
    $q->execute([$sh]);
    return (array)$q->fetch(PDO::FETCH_ASSOC);
}
function v220_throws(array $payload): string
{
    try {
        save_shipment($payload);
    } catch (Throwable $e) {
        return $e->getMessage();
    } return '';
}

$today = date('Y-m-d');
$sh = save_shipment(v220_payload(['crn' => [1 => '2611NNR370011'], 'planned_pickup_date' => '2026-12-03',
    'planned_driver_name' => "  J.   de Vries ", 'planned_truck_plate' => ' 12-abc-3 ', 'planned_trailer_plate' => 'or-45-xy']));
$row = v220_row($sh);
check('create: CMR date is the local date of the save, not the posted value', $row['cmr_date'] === $today);
check('create: planned pickup date stored as Y-m-d', $row['planned_pickup_date'] === '2026-12-03');
check('create: driver name trimmed with inner whitespace collapsed', $row['planned_driver_name'] === 'J. de Vries');
check('create: truck and trailer plates trimmed and upper-cased', $row['planned_truck_plate'] === '12-ABC-3' && $row['planned_trailer_plate'] === 'OR-45-XY');
$created = json_decode((string)$GLOBALS['pdo']->query("SELECT new_value FROM history WHERE sh='$sh' AND event_type='CMR created'")->fetchColumn(), true);
check('create: the "CMR created" history snapshot records the CMR date and the planned details', is_array($created) && $created['cmr_date'] === $today && $created['planned_driver_name'] === 'J. de Vries' && $created['planned_trailer_plate'] === 'OR-45-XY');

$sh2 = save_shipment(v220_payload(['crn' => [1 => '2611NNR370012']]));
$row2 = v220_row($sh2);
check('create: none of the planned details is required; empty values are stored as NULL', $row2['planned_pickup_date'] === null && $row2['planned_driver_name'] === null && $row2['planned_truck_plate'] === null && $row2['planned_trailer_plate'] === null && $row2['cmr_date'] === $today);

check('validation: an impossible pickup date is refused', src_has(v220_throws(v220_payload(['crn' => [1 => '2611NNR370013'], 'planned_pickup_date' => '2026-02-30'])), t('err_planned_pickup_date')));
check('validation: a pickup date that is not Y-m-d is refused', src_has(v220_throws(v220_payload(['crn' => [1 => '2611NNR370013'], 'planned_pickup_date' => '03-12-2026'])), t('err_planned_pickup_date')));
check('validation: a driver name over 100 characters is refused', src_has(v220_throws(v220_payload(['crn' => [1 => '2611NNR370013'], 'planned_driver_name' => str_repeat('a', 101)])), t('err_driver_name_length')));
check('validation: a trailer plate over 40 characters is refused', src_has(v220_throws(v220_payload(['crn' => [1 => '2611NNR370013'], 'planned_trailer_plate' => str_repeat('A', 41)])), t('err_plate_length')));
check('validation: limits are inclusive (100-character driver, 40-character plates accepted)', v220_throws(v220_payload(['crn' => [1 => '2611NNR370013'], 'planned_driver_name' => str_repeat('a', 100), 'planned_truck_plate' => str_repeat('A', 40), 'planned_trailer_plate' => str_repeat('B', 40)])) === '');

// correction: the CMR date becomes the date of the valid correction; planned details can be changed or cleared
// (2.2.2: no correction reason any more, and the correction must change a printed field -- here the cartons -- for
// the CMR date to move; a planned-only change keeps it, see tests/v222_correction_diff_test.php)
$GLOBALS['pdo']->prepare('UPDATE shipments SET cmr_date=? WHERE sh=?')->execute(['2026-11-15', $sh]);
save_shipment(v220_payload(['crn' => [1 => '2611NNR370011'], 'ctn' => '12', 'cmr_date' => '2026-11-15',
    'planned_pickup_date' => '2026-12-04', 'planned_driver_name' => 'M. Dubois', 'planned_truck_plate' => '12-ABC-3', 'planned_trailer_plate' => '']), $sh);
$row = v220_row($sh);
check('correction: CMR date is set to the correction date (was 2026-11-15)', $row['cmr_date'] === $today);
check('correction: planned details updated, a cleared trailer plate becomes NULL', $row['planned_pickup_date'] === '2026-12-04' && $row['planned_driver_name'] === 'M. Dubois' && $row['planned_trailer_plate'] === null);
$corr = $GLOBALS['pdo']->query("SELECT previous_value,new_value FROM history WHERE sh='$sh' AND event_type='Correction'")->fetch(PDO::FETCH_ASSOC);
$before = json_decode((string)$corr['previous_value'], true);
$after = json_decode((string)$corr['new_value'], true);
check('correction: history keeps the previous CMR date and planned details in "before"', ($before['shipment']['cmr_date'] ?? null) === '2026-11-15' && ($before['shipment']['planned_driver_name'] ?? null) === 'J. de Vries');
check('correction: history "after" carries the new CMR date and planned details', ($after['shipment']['cmr_date'] ?? null) === $today && ($after['shipment']['planned_driver_name'] ?? null) === 'M. Dubois' && array_key_exists('planned_trailer_plate', $after['shipment']));

// ---- Part 2: static wiring --------------------------------------------------------------------------
$mig = (string)file_get_contents($root . '/sql/migrations/027_shipment_planned_transport.sql');
foreach (['planned_pickup_date DATE NULL', 'planned_driver_name VARCHAR(100) NULL', 'planned_truck_plate VARCHAR(40) NULL', 'planned_trailer_plate VARCHAR(40) NULL'] as $def) {
    check("migration 027: ADD COLUMN IF NOT EXISTS $def", src_has($mig, 'ADD COLUMN IF NOT EXISTS ' . $def));
}
check('migration 027: purely additive (no DROP/UPDATE/DELETE statement outside comments)', !preg_match('/^\s*(DROP|UPDATE|DELETE)\b/mi', $mig));
// the real splitter the migration runner uses: exactly the four ADD COLUMN statements, none swallowed by a comment
require_once $root . '/app/core/sql_statements.php';
$stmts = array_map(static fn ($s) => $s->sql, sql_split_statements($mig, '', '027_shipment_planned_transport.sql'));
check('migration 027: the runner\'s splitter yields exactly 4 statements, one ADD COLUMN per planned column, in order', count($stmts) === 4
    && src_has($stmts[0], 'planned_pickup_date DATE NULL AFTER planned_carrier') && src_has($stmts[1], 'planned_driver_name VARCHAR(100) NULL AFTER planned_pickup_date')
    && src_has($stmts[2], 'planned_truck_plate VARCHAR(40) NULL AFTER planned_driver_name') && src_has($stmts[3], 'planned_trailer_plate VARCHAR(40) NULL AFTER planned_truck_plate'));

$new = (string)file_get_contents($root . '/app/views/new.php');
check('form: the CMR date is no longer a selectable date input', !str_contains($new, 'type="date" name="cmr_date"') && src_has($new, 'class="cmr-date-auto"') && src_has($new, ' readonly '));
check('form: the four optional planned inputs are present and not required', (bool)preg_match('/name="planned_pickup_date"(?![^>]*required)/', $new) && src_has($new, 'name="planned_driver_name" maxlength="100"') && src_has($new, 'name="planned_truck_plate" maxlength="40"') && src_has($new, 'name="planned_trailer_plate" maxlength="40"'));

$docs = (string)file_get_contents($root . '/app/core/documents.php');
check('print: the CMR print layer does not use any planned transport field (print unchanged)', !preg_match('/planned_(pickup_date|driver_name|truck_plate|trailer_plate)/', $docs));
check('print: boxes 4 and 21 still print the stored cmr_date', src_has($docs, "'t_date'=>date('d-m-Y',strtotime(\$s['cmr_date']))") && src_has($docs, "'e_date'=>date('d-m-Y',strtotime(\$s['cmr_date']))"));

$loading = (string)file_get_contents($root . '/app/views/loading.php');
$idx = (string)file_get_contents($root . '/public/index.php');
$js = (string)file_get_contents($root . '/public/assets/app.js');
check('Outbound: page and auto-refresh share loading_pending_rows()', src_has($loading, '$rows=loading_pending_rows($loadingQ);') && src_has((string)file_get_contents($root.'/app/core/endpoints.php'), '$rows = loading_pending_rows($loadingQ);')); // JSON shape: tests/front_controller_behaviour_test.php
check('Outbound: Planned pickup column in the page and in the auto-refresh rows, empty-row colspan widened', src_has($loading, "t('loading_planned_pickup')") && src_has($js, 'x.planned_pickup_text') && src_has($loading, "can('loading.confirm')?8:7") && src_has($js, 'td.colSpan=canConfirm?8:7;'));
check('Outbound: batch confirmation pre-fills the truck plate only when every selected shipment has the same planned plate', src_has($loading, 'data-batch-truck=') && src_has($js, 'trucks.length===1&&trucks[0]!==\'\''));
$scan = (string)file_get_contents($root . '/app/views/loading-scan.php');
check('scan confirmation: truck plate pre-filled from the planned truck plate', src_has($scan, 'value="<?=h($truckPrefill)?>"'));

$hist = (string)file_get_contents($root . '/app/core/history_text.php'); // v2.3.0: shared History renderer
check('history: corrections written before 2.2.0 (no cmr_date in "after") do not show a change to "-"', src_has($hist, "'planned_trailer_plate'], true) && !array_key_exists(\$key, \$a)) continue;"));

foreach (['en', 'pt', 'nl'] as $lang) {
    $L = require $root . "/lang/$lang.php";
    $missing = array_filter(['planned_pickup_date', 'driver_name', 'trailer_plate', 'planned_driver_name', 'planned_truck_plate', 'planned_trailer_plate', 'loading_planned_pickup', 'cmr_date_auto_note', 'cmr_date_auto_note_correction', 'field_planned_pickup_date', 'field_planned_driver_name', 'field_planned_truck_plate', 'field_planned_trailer_plate', 'field_cmr_date', 'err_planned_pickup_date', 'err_driver_name_length', 'err_plate_length'], static fn ($k) => !isset($L[$k]) || $L[$k] === '');
    check("lang/$lang.php: every 2.2.0 key is translated" . ($missing ? " (missing: " . implode(",", $missing) . ")" : ""), $missing === []);
}
exit($fail ? 1 : 0);
