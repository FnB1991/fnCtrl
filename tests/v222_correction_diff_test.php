<?php
declare(strict_types=1);
/*
 * 2.2.2: CMR corrections without a free-text reason, decided by what actually changed, plus the two new opt-in
 * permissions for choosing another responsible user (shipments.assign_responsible, loading.assign_responsible).
 *
 * Part 1 runs the real save_shipment() against the shared SQLite shim (tests/_fn_shipment_sqlite_shim.php) with
 * migration 027's planned columns added:
 *   - nothing changed            -> refused with err_correction_no_changes, nothing written
 *   - only planned transport     -> updated in place, revision and CMR date kept, "Planned transport updated" event
 *   - a printed field changed    -> full correction: revision + 1, CMR date = today, diff in the history details
 * Part 2 runs the real resolve_shipment_responsible() with can() stubbed per scenario.
 * Part 3 is static wiring (catalog, defaults, dependencies, matrix groups, licence, migration 028, views).
 * SQLite only: nothing here is MariaDB or a real HTTP request.
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
if (!extension_loaded('pdo_sqlite')) { echo "SKIP v222_correction_diff (pdo_sqlite not available)\n"; exit(0); }

require $root . '/tests/_fn_shipment_sqlite_shim.php';
function current_user(): ?array { return $GLOBALS['FN_TEST_ACTOR'] ?? ['login' => 'joao', 'role' => 'operator']; }
function can(string $perm): bool { return in_array($perm, $GLOBALS['FN_TEST_PERMS'] ?? [], true); }
function db(): PDO { return $GLOBALS['pdo']; }
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/customer_quality.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
date_default_timezone_set('Europe/Amsterdam');

// ---- Part 1: corrections ----------------------------------------------------------------------------
$pdo = $GLOBALS['pdo'] = fn_build_test_db(true);
$GLOBALS['FN_LAST_CUSTOMER_CREATED'] = false;
$colIns = $pdo->prepare('INSERT INTO information_schema.COLUMNS(TABLE_SCHEMA,TABLE_NAME,COLUMN_NAME) VALUES(?,?,?)');
foreach (['planned_pickup_date', 'planned_driver_name', 'planned_truck_plate', 'planned_trailer_plate'] as $c) {
    $pdo->exec("ALTER TABLE shipments ADD COLUMN $c TEXT NULL");
    $colIns->execute(['main', 'shipments', $c]);
}
$inf = ref_infer(['2611NNR370001', '2611NNR370002', '2612NNR380003'], 2026);
$pdo->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config',?)")->execute([(string)json_encode(['mode' => 'reference', 'segments' => $inf['segments'], 'extra' => true, 'examples' => []])]);

function v222_payload(array $o = []): array {
    return array_merge([
        'company' => 'Acme Logistics BV', 'street' => 'Teststraat 1', 'postcode_city' => '1234 AB - Eindhoven',
        'country' => 'Netherlands', 'country_iso' => 'NL', 'pallets' => '2', 'ctn' => '10', 'gross_kg' => '100.00',
        'po' => [], 'planned_carrier' => 'Northline Freight B.V.', 'goods' => 'Computer Parts', 'instructions' => "Keep dry\r\nDo not stack",
        'crn' => [1 => '2611NNR370021'], 'planned_pickup_date' => '2026-12-03', 'planned_driver_name' => 'J. de Vries',
        'planned_truck_plate' => '12-ABC-3', 'planned_trailer_plate' => '',
    ], $o);
}
function v222_row(string $sh): array { $q = $GLOBALS['pdo']->prepare('SELECT * FROM shipments WHERE sh=?'); $q->execute([$sh]); return (array)$q->fetch(PDO::FETCH_ASSOC); }
function v222_count(string $sql): int { return (int)$GLOBALS['pdo']->query($sql)->fetchColumn(); }
function v222_try(array $payload, string $sh): string { try { save_shipment($payload, $sh); } catch (Throwable $e) { return $e->getMessage(); } return ''; }

$today = date('Y-m-d');
$sh = save_shipment(v222_payload());
$pdo->prepare('UPDATE shipments SET cmr_date=? WHERE sh=?')->execute(['2026-11-15', $sh]);
$historyBefore = v222_count('SELECT COUNT(*) FROM history');
$refsBefore = v222_count("SELECT COUNT(*) FROM shipment_refs WHERE sh='$sh'");

// 1. nothing changed (the textarea comes back with \r\n, the date field the form may still post is ignored)
$err = v222_try(v222_payload(['cmr_date' => '2020-01-01']), $sh);
check('no change: refused with "No changes to save."', $err === t('err_correction_no_changes') && $err === 'No changes to save.');
$row = v222_row($sh);
check('no change: nothing written (revision, CMR date, history, references untouched)', (int)$row['rev'] === 1 && $row['cmr_date'] === '2026-11-15' && v222_count('SELECT COUNT(*) FROM history') === $historyBefore && v222_count("SELECT COUNT(*) FROM shipment_refs WHERE sh='$sh'") === $refsBefore);
check('no change: a posted correction_reason does not count as a change', v222_try(v222_payload(['correction_reason' => 'anything']), $sh) === t('err_correction_no_changes'));
check('no change: only whitespace / case of a plate is not a change after normalisation', v222_try(v222_payload(['planned_truck_plate' => ' 12-abc-3 ', 'planned_driver_name' => ' J.  de Vries ']), $sh) === t('err_correction_no_changes'));

// 2. only planned transport changed
$err = v222_try(v222_payload(['planned_driver_name' => 'M. Dubois', 'planned_trailer_plate' => 'or-45-xy', 'planned_pickup_date' => '']), $sh);
$row = v222_row($sh);
check('planned only: saved without error, flagged as planned-only for the form (no print redirect)', $err === '' && ($GLOBALS['FN_LAST_CORRECTION_KIND'] ?? '') === 'planned');
check('planned only: revision and CMR date kept', (int)$row['rev'] === 1 && $row['cmr_date'] === '2026-11-15');
check('planned only: planned fields updated (cleared date becomes NULL, plate upper-cased)', $row['planned_driver_name'] === 'M. Dubois' && $row['planned_trailer_plate'] === 'OR-45-XY' && $row['planned_pickup_date'] === null && $row['planned_truck_plate'] === '12-ABC-3');
check('planned only: references not rewritten', v222_count("SELECT COUNT(*) FROM shipment_refs WHERE sh='$sh'") === $refsBefore);
$ev = $pdo->query("SELECT * FROM history WHERE sh='$sh' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('planned only: one "Planned transport updated" event, no "Correction"', $ev['event_type'] === 'Planned transport updated' && v222_count("SELECT COUNT(*) FROM history WHERE sh='$sh' AND event_type='Correction'") === 0 && (int)$ev['revision'] === 1);
check('planned only: details list each field old -> new', str_contains((string)$ev['details'], 'Planned driver: J. de Vries → M. Dubois') && str_contains((string)$ev['details'], 'Planned trailer plate: — → OR-45-XY') && str_contains((string)$ev['details'], 'Planned pickup date: 2026-12-03 → —') && !str_contains((string)$ev['details'], 'truck plate'));
$prev = json_decode((string)$ev['previous_value'], true); $new = json_decode((string)$ev['new_value'], true);
check('planned only: history before/after carry the four planned fields', ($prev['planned_driver_name'] ?? null) === 'J. de Vries' && ($new['planned_driver_name'] ?? null) === 'M. Dubois' && array_key_exists('planned_pickup_date', $new));
check('planned only: recorded by the signed-in user', $ev['user_login'] === 'joao' && $row['last_change_by'] === 'joao');

// 3. a printed field changed (planned carrier = CMR box 16), together with a planned field
$base = v222_payload(['planned_driver_name' => 'M. Dubois', 'planned_trailer_plate' => 'OR-45-XY', 'planned_pickup_date' => '']);
$err = v222_try(array_merge($base, ['planned_carrier' => 'Southline Transport', 'planned_truck_plate' => '99-XYZ-9']), $sh);
$row = v222_row($sh);
check('printed: saved without error, not flagged as planned-only', $err === '' && ($GLOBALS['FN_LAST_CORRECTION_KIND'] ?? 'x') === '');
check('printed: revision + 1 and CMR date = today', (int)$row['rev'] === 2 && $row['cmr_date'] === $today && $row['planned_carrier'] === 'Southline Transport');
$ev = $pdo->query("SELECT * FROM history WHERE sh='$sh' AND event_type='Correction' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('printed: "Correction" event with the diff instead of a reason', is_array($ev) && (int)$ev['revision'] === 2 && str_contains((string)$ev['details'], 'Shipment corrected: Planned carrier: Northline Freight B.V. → Southline Transport') && str_contains((string)$ev['details'], 'Planned truck plate: 12-ABC-3 → 99-XYZ-9') && !str_contains((string)$ev['details'], 'Reason:'));

// 4. references and quantities are printed fields too
$base2 = array_merge($base, ['planned_carrier' => 'Southline Transport', 'planned_truck_plate' => '99-XYZ-9']);
check('printed: changing the reference is a full correction', v222_try(array_merge($base2, ['crn' => [1 => '2611NNR370022']]), $sh) === '' && (int)v222_row($sh)['rev'] === 3);
$ev = $pdo->query("SELECT details FROM history WHERE sh='$sh' AND event_type='Correction' ORDER BY id DESC LIMIT 1")->fetchColumn();
check('printed: reference diff shown', str_contains((string)$ev, 'References: 2611NNR370021 → 2611NNR370022'));
$base3 = array_merge($base2, ['crn' => [1 => '2611NNR370022']]);
check('printed: changing the gross weight is a full correction', v222_try(array_merge($base3, ['gross_kg' => '101']), $sh) === '' && (int)v222_row($sh)['rev'] === 4);
check('printed: 101 vs 101.00 is not a change', v222_try(array_merge($base3, ['gross_kg' => '101.00']), $sh) === t('err_correction_no_changes'));

// pure diff helper
$d = shipment_correction_diff(['company' => 'A', 'pallets' => 2, 'ctn' => 5, 'gross_kg' => '10.00', 'goods' => 'Computer Parts', 'is_amazon' => 0, 'instructions' => "x\r\ny"], [], ['company' => 'A'], ['pallets' => '2', 'ctn' => '5', 'gross_kg' => '10', 'instructions' => "x\ny"], [], false, false);
check('diff helper: identical values (number format, line endings, default goods) give no change', $d === ['printed' => [], 'planned' => []]);
$oldRef = [['position' => 1, 'crn' => 'DEMO1001', 'crn_display' => 'DEMO-1001', 'po' => '', 'ref_type' => 'crn', 'ref_value' => 'DEMO1001']];
$newRef = [['position' => 1, 'crn' => 'DEMO1001', 'typed' => 'DEMO1001', 'po' => '', 'ref_type' => 'crn', 'ref_value' => 'DEMO1001']];
$d = shipment_correction_diff(['company' => 'A', 'pallets' => 2, 'ctn' => 5, 'gross_kg' => '10.00', 'goods' => 'Computer Parts'], $oldRef, ['company' => 'A'], ['pallets' => '2', 'ctn' => '5', 'gross_kg' => '10'], $newRef, false, false);
check('diff helper: a reference typed as DEMO-1001 and posted back as DEMO1001 (same canonical value) is not a change', $d['printed'] === []);
$newRef[0]['po'] = '4500012345';
check('diff helper: a changed PO is a change', isset(shipment_correction_diff(['company' => 'A', 'pallets' => 2, 'ctn' => 5, 'gross_kg' => '10.00', 'goods' => 'Computer Parts'], $oldRef, ['company' => 'A'], ['pallets' => '2', 'ctn' => '5', 'gross_kg' => '10'], $newRef, false, false)['printed']['References']));
check('diff text: empty values shown as a dash', shipment_correction_diff_text(['Goods' => ['', 'Toys']]) === 'Goods: — → Toys');

// ---- Part 2: responsible user resolution -----------------------------------------------------------
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY AUTOINCREMENT, login TEXT, display_name TEXT, active INTEGER, deleted_at TEXT)');
$pdo->exec("INSERT INTO users(login,display_name,active) VALUES('joao','Joao',1),('maria','Maria',1),('old','Old',0)");
$GLOBALS['FN_TEST_PERMS'] = [];
$op = ['login' => 'joao', 'role' => 'operator'];
check('responsible: operator without permission -> signed-in user, request ignored', resolve_shipment_responsible(['responsible' => 'maria'], $op, 'loading.assign_responsible') === 'joao');
$GLOBALS['FN_TEST_PERMS'] = ['loading.assign_responsible'];
check('responsible: operator with loading.assign_responsible -> chosen user on loading', resolve_shipment_responsible(['responsible' => 'maria'], $op, 'loading.assign_responsible') === 'maria');
check('responsible: loading permission does not grant the new-CMR picker', resolve_shipment_responsible(['responsible' => 'maria'], $op, 'shipments.assign_responsible') === 'joao');
$GLOBALS['FN_TEST_PERMS'] = ['shipments.assign_responsible'];
check('responsible: shipments.assign_responsible -> chosen user on new CMR only', resolve_shipment_responsible(['responsible' => 'maria'], $op, 'shipments.assign_responsible') === 'maria' && resolve_shipment_responsible(['responsible' => 'maria'], $op, 'loading.assign_responsible') === 'joao');
$threw = false; try { resolve_shipment_responsible(['responsible' => 'old'], $op, 'shipments.assign_responsible'); } catch (RuntimeException $e) { $threw = $e->getMessage() === t('err_responsible_invalid'); }
check('responsible: an inactive user is refused even with the permission', $threw);
$GLOBALS['FN_TEST_PERMS'] = [];
check('responsible: Admin may always choose', resolve_shipment_responsible(['responsible' => 'maria'], ['login' => 'joao', 'role' => 'admin'], 'loading.assign_responsible') === 'maria');
check('responsible: default permission argument is the new-CMR one (old 2-argument call sites)', (new ReflectionFunction('resolve_shipment_responsible'))->getParameters()[2]->getDefaultValue() === 'shipments.assign_responsible');

// ---- Part 3: static wiring ---------------------------------------------------------------------------
$auth = (string)file_get_contents("$root/app/core/auth.php");
$license = (string)file_get_contents("$root/app/core/license.php");
$mig = (string)file_get_contents("$root/sql/migrations/028_assign_responsible_permissions.sql");
$users = (string)file_get_contents("$root/app/views/users.php");
$dialog = (string)file_get_contents("$root/app/views/user-dialog.php");
$newView = (string)file_get_contents("$root/app/views/new.php");
$scanView = (string)file_get_contents("$root/app/views/loading-scan.php");
$shipments = (string)file_get_contents("$root/app/core/shipments.php");
check('catalog: both permissions listed after their parent', str_contains($auth, "'shipments.create','shipments.assign_responsible'") && str_contains($auth, "'loading.confirm','loading.assign_responsible'"));
check('defaults: *.assign_responsible denied for non-admin roles', str_contains($auth, "if (str_ends_with(\$perm, '.assign_responsible')) return false;"));
check('dependencies: shipments.create and loading.confirm', str_contains($auth, "if (\$perm === 'shipments.assign_responsible') return ['shipments.create'];") && str_contains($auth, "if (\$perm === 'loading.assign_responsible') return ['loading.confirm'];"));
check('role matrix and user dialog: both permissions in their groups', substr_count($users . $dialog, "'shipments.create','shipments.assign_responsible'") === 2 && substr_count($users . $dialog, "'loading.confirm','loading.assign_responsible'") === 2);
check('licence: both are write permissions (read-only licence removes them)', str_contains($license, "'shipments.assign_responsible'") && str_contains($license, "'loading.assign_responsible'"));
check('migration 028: both permissions seeded denied for every non-admin role, re-runnable', substr_count($mig, 'INSERT IGNORE INTO role_permissions') === 2 && str_contains($mig, "'shipments.assign_responsible', 0 FROM roles WHERE `key` <> 'admin'") && str_contains($mig, "'loading.assign_responsible', 0 FROM roles WHERE `key` <> 'admin'"));
foreach (['en', 'pt', 'nl'] as $lang) {
    $L = require "$root/lang/$lang.php";
    check("lang $lang: permission labels, no-change error and new history event", !empty($L['perm_shipments_assign_responsible']) && !empty($L['perm_loading_assign_responsible']) && !empty($L['err_correction_no_changes']) && !empty($L['event_planned_transport_updated']) && !isset($L['correction_reason']) && !isset($L['err_correction_reason']));
}
check('correction form: no reason field any more', !str_contains($newView, 'correction_reason'));
check('correction form: planned-only save goes to the shipment page with its own message instead of printing', str_contains($newView, "\$plannedOnly=(\$GLOBALS['FN_LAST_CORRECTION_KIND']??'')==='planned'") && str_contains($newView, "if(\$plannedOnly){flash('ok',\$savedMessage);redirect(app_url('detail',['sh'=>\$sh]));}"));
check('server: no reason validation any more', !str_contains($shipments, 'correction_reason') && !str_contains($shipments, 'err_correction_reason'));
check('scan confirmation: Loaded by picker behind loading.assign_responsible', str_contains($scanView, "actor_may_assign_responsible(\$u,'loading.assign_responsible')") && str_contains($scanView, '<select name="responsible">'));
check('history views label the new event', str_contains((string)file_get_contents("$root/app/views/history.php"), "'Planned transport updated'=>'event_planned_transport_updated'") && str_contains((string)file_get_contents("$root/app/views/detail.php"), "'Planned transport updated'=>'event_planned_transport_updated'"));

echo $fail ? "v222_correction_diff: $fail failed checks\n" : "v222_correction_diff: all checks passed\n";
exit($fail ? 1 : 0);
