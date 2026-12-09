<?php

declare(strict_types=1);
/*
 * 2.9.0: templates, seal number, loading photos, proof of delivery and licence modules against a REAL MariaDB
 * (migration 031 included). Same switches as tests/mariadb_integration_test.php: runs when FN_TEST_MARIADB_HOST is set,
 * is skipped otherwise unless FN_REQUIRE_TOOLS contains "mariadb" (CI).
 */
require __DIR__ . '/_harness.php';

$host = (string)getenv('FN_TEST_MARIADB_HOST');
$required = in_array('mariadb', array_map('trim', explode(',', (string)getenv('FN_REQUIRE_TOOLS'))), true);
if ($host === '') {
    if ($required) {
        echo "FAIL FN_TEST_MARIADB_HOST is not set but FN_REQUIRE_TOOLS requires mariadb\n";
        exit(1);
    }
    echo "SKIP v290 on MariaDB (FN_TEST_MARIADB_HOST not set)\n";
    exit(0);
}
$base = ['host' => $host, 'port' => (int)(getenv('FN_TEST_MARIADB_PORT') ?: 3306), 'user' => (string)getenv('FN_TEST_MARIADB_USER'), 'pass' => (string)getenv('FN_TEST_MARIADB_PASS'), 'charset' => 'utf8mb4'];
// the checks after the installation run in a second PHP process (current_user() keeps the signed-out state of the
// installation for the rest of a process)
$phase2 = ($argv[1] ?? '') === 'phase2';
$dbName = $phase2 ? (string)$argv[2] : 'fnit_v290' . bin2hex(random_bytes(5)); // CI grants fnit_% only
$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $base['host'], $base['port']), $base['user'], $base['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!$phase2) {
    $server->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}

// a private copy of the application, so the installation writes its storage/ there
$repo = dirname(__DIR__);
$root = $phase2 ? (string)$argv[3] : sys_get_temp_dir() . '/fnv290-' . bin2hex(random_bytes(5));
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0755, true);
        foreach (scandir($from) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                $copy($from . '/' . $f, $to . '/' . $f);
            }
        }
    } else {
        copy($from, $to);
    }
};
foreach ($phase2 ? [] : ['app', 'sql', 'lang', 'data', 'VERSION'] as $p) {
    if (file_exists($repo . '/' . $p)) {
        $copy($repo . '/' . $p, $root . '/' . $p);
    }
}
// the 2FA/encryption key of this test lives in the temporary copy, never in the real storage/
define('FN_TEST_TOTP_KEY_PATH', $root . '/storage/secrets/totp.key');
register_shutdown_function(static function () use ($server, $dbName, $root, $phase2): void {
    if ($phase2) {
        return;
    }
    try {
        $server->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
    } catch (Throwable $e) {
    }
    exec('rm -rf ' . escapeshellarg($root));
});

$GLOBALS['CONFIG'] = ['db' => $base + ['name' => $dbName], 'app' => ['timezone' => 'Europe/Amsterdam', 'base_url' => 'https://fnctrl.example.test', 'installed' => true, 'app_secret' => str_repeat('a', 64)]];
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$T = require $root . '/lang/en.php';
$GLOBALS['T'] = $T;
foreach (['db', 'helpers', 'history_text', 'references', 'customer_verification', 'customer_quality', 'license', 'auth', 'totp', 'pdf', 'shipments', 'shipment_templates', 'shipment_files', 'pod', 'render', 'documents', 'scanning', 'migrations', 'system_updates', 'install', 'mailer', 'password_links', 'api'] as $f) {
    require_once $root . '/app/core/' . $f . '.php';
}
if (!$phase2) {
    $install = install_run($root, ['lang' => 'en', 'timezone' => 'Europe/Amsterdam', 'admin_login' => 'owner', 'admin_name' => 'Owner Test', 'admin_password' => 'Integration-Test-Pass-1', 'admin_must_change' => false, 'admin_2fa_required' => false, 'sender_name' => 'Test Sender BV', 'place_city' => 'Venlo'], static function (string $k): void {
    });
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' phase2 ' . escapeshellarg($dbName) . ' ' . escapeshellarg($root) . ' ' . (int)$install['admin_id'], $code);
    exit($code);
}
$pdo = db();
$_SESSION['uid'] = (int)$argv[4];
check('install: migration 031 is applied', (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version LIKE '031_%'")->fetchColumn() === 1);
foreach (['shipment_templates', 'shipment_files', 'shipment_pod'] as $table) {
    check("031: table $table exists", (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->fetchColumn() === 1);
}
check('031: shipments.seal_number, delivery_status, delivered_at exist', db_column_exists('shipments', 'seal_number') && db_column_exists('shipments', 'delivery_status') && db_column_exists('shipments', 'delivered_at'));
check('031: running the migrations again applies nothing', run_pending_migrations() === []);
check('new installation prints on plain A4', setting('cmr_print_mode', '') === 'plain' && cmr_print_mode() === 'plain');
check('licence modules: pod and api are known', in_array('pod', FN_LICENSE_MODULES, true) && in_array('api', FN_LICENSE_MODULES, true));
check('trial: pod and api are available', license_feature('pod') && license_feature('api'));
check('permissions: shipments.templates and shipments.pod in the catalogue', in_array('shipments.templates', permission_catalog(), true) && in_array('shipments.pod', permission_catalog(), true));
check('permissions: Operator has both by default, Viewer neither', permission_default('operator', 'shipments.templates') && permission_default('operator', 'shipments.pod') && !permission_default('viewer', 'shipments.pod'));

$pdo->prepare("INSERT INTO carriers(name,active) VALUES('DSV',1)")->execute();
$sh = save_shipment(['company' => 'Acme GmbH', 'street' => 'Hauptstrasse 1', 'postcode_city' => '10115 Berlin', 'country' => 'DE', 'pallets' => 2, 'ctn' => 12, 'gross_kg' => 350.5, 'goods' => 'Parts', 'instructions' => 'Keep dry', 'planned_carrier' => 'DSV', 'crn' => [1 => 'TPL-1'], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
check('a shipment is created', $sh !== '');

// ------------------------------------------------------------------ B: duplicate and templates
$copy = shipment_copy_values((array)get_shipment($sh));
check('duplicate: consignee, cargo and carrier are copied', $copy['company'] === 'Acme GmbH' && $copy['pallets'] === '2' && $copy['planned_carrier'] === 'DSV' && $copy['instructions'] === 'Keep dry');
check('duplicate: references and planned transport are not copied', !isset($copy['refs']) && !isset($copy['planned_pickup_date']) && !isset($copy['planned_truck_plate']));
$tplId = shipment_template_save_from('Acme Berlin', $sh, 'owner');
check('template: saved', $tplId > 0 && count(shipment_template_list()) === 1);
$tpl = shipment_template_get($tplId);
check('template: values come back', $tpl !== null && $tpl['name'] === 'Acme Berlin' && $tpl['values']['company'] === 'Acme GmbH' && $tpl['values']['pallets'] === '2');
$dup = false;
try {
    shipment_template_save_from('Acme Berlin', $sh, 'owner');
} catch (RuntimeException) {
    $dup = true;
}
check('template: the same name twice is refused', $dup);
check('template: History records the save', (int)$pdo->query("SELECT COUNT(*) FROM history WHERE event_type='Shipment template saved'")->fetchColumn() === 1);
shipment_template_delete($tplId);
check('template: deleted', shipment_template_get($tplId) === null);

// ------------------------------------------------------------------ C: seal number and loading photos
save_setting('cmr_print_seal', '1');
mark_loaded($sh, ['loaded_carrier' => 'DSV', 'truck_plate' => 'ab-12-cd', 'seal_number' => ' sl 778 01 ', 'load_notes' => '', 'loaded_at_local' => (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d\TH:i'), 'confirm_incomplete' => '1']);
$s = (array)get_shipment($sh);
check('seal: stored normalised (upper case, single spaces)', $s['seal_number'] === 'SL 778 01', (string)$s['seal_number']);
check('seal: in the loading History', str_contains((string)$pdo->query("SELECT new_value FROM history WHERE sh=" . $pdo->quote($sh) . " AND event_type='Loaded'")->fetchColumn(), 'SL 778 01'));
$pdf = cmr_pdf_print($s)->bytes();
check('seal: printed on the CMR when switched on', str_contains($pdf, 'Seal no.: SL 778 01'));
$jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true);
$tmp = tempnam(sys_get_temp_dir(), 'fnph');
file_put_contents($tmp, (string)$jpeg);
$files = ['p' => ['tmp_name' => [$tmp], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($tmp)], 'name' => ['a.jpg'], 'type' => ['image/jpeg']]];
$checked = shipment_file_uploads($files, 'p', 'loading', LOADING_PHOTOS_MAX);
check('photos: a JPEG upload is accepted', count($checked) === 1 && $checked[0][1] === 'image/jpeg');
$ids = shipment_file_store($sh, 'loading', $checked, 'owner');
check('photos: stored outside the web root and listed', count($ids) === 1 && count(shipment_file_list($sh, 'loading')) === 1 && is_file((string)(shipment_file_get($ids[0])['path'] ?? '')) && str_contains((string)(shipment_file_get($ids[0])['path'] ?? ''), '/storage/shipment-files/'));
$txt = tempnam(sys_get_temp_dir(), 'fntx');
file_put_contents($txt, "<?php echo 1;\n");
$wrong = false;
try {
    shipment_file_uploads(['p' => ['tmp_name' => $txt, 'error' => UPLOAD_ERR_OK, 'size' => filesize($txt)]], 'p', 'loading', 5);
} catch (RuntimeException) {
    $wrong = true;
}
check('photos: a PHP file disguised as a photo is refused', $wrong);
$many = false;
try {
    shipment_file_store($sh, 'loading', array_fill(0, 5, $checked[0]), 'owner');
} catch (RuntimeException) {
    $many = true;
}
check('photos: at most 5 per shipment', $many && count(shipment_file_list($sh, 'loading')) === 1);

// ------------------------------------------------------------------ D: proof of delivery
check('POD: off by default', !pod_active());
save_setting('pod_enabled', '1');
check('POD: on with the switch and the module', pod_active());
$token = pod_token($sh);
check('POD: link token is 32 hex characters and verifies', (bool)preg_match('/^[0-9a-f]{32}$/', $token) && pod_token_valid($sh, $token) && !pod_token_valid($sh, str_repeat('0', 32)) && !pod_token_valid('OTHER', $token));
check('POD: link points to pod.php on the base URL', pod_link($sh) === 'https://fnctrl.example.test/pod.php?sh=' . rawurlencode($sh) . '&t=' . $token);
$pdfQr = cmr_pdf_print((array)get_shipment($sh))->bytes();
check('POD: the CMR carries the QR code text', str_contains($pdfQr, 'Scan to confirm'));
$noRemarks = false;
try {
    pod_record($sh, ['outcome' => 'refused', 'receiver_name' => 'Hans Muller', 'remarks' => ''], 'receiver', '');
} catch (RuntimeException) {
    $noRemarks = true;
}
check('POD: a refusal needs remarks', $noRemarks);
$sig = 'data:image/jpeg;base64,' . base64_encode((string)$jpeg);
pod_record($sh, ['outcome' => 'delivered_with_reservations', 'receiver_name' => 'Hans Muller', 'remarks' => 'One pallet damaged', 'signature' => $sig], 'receiver', '', [], '198.51.100.4');
$s = (array)get_shipment($sh);
check('POD: delivery status set', $s['delivery_status'] === 'delivered_with_reservations' && $s['delivered_at'] !== null);
$recs = pod_records($sh);
check('POD: record kept with signature', count($recs) === 1 && $recs[0]['has_signature'] && $recs[0]['source'] === 'receiver');
check('POD: History "Delivery confirmed"', (int)$pdo->query("SELECT COUNT(*) FROM history WHERE sh=" . $pdo->quote($sh) . " AND event_type='Delivery confirmed'")->fetchColumn() === 1);
$again = false;
try {
    pod_record($sh, ['outcome' => 'delivered', 'receiver_name' => 'Someone Else'], 'receiver', '');
} catch (RuntimeException) {
    $again = true;
}
check('POD: the receiver can answer only once', $again);
pod_record($sh, ['outcome' => 'delivered', 'receiver_name' => 'Hans Muller', 'remarks' => 'Damage settled'], 'office', 'owner');
check('POD: the office can still record; the latest decides', (array)get_shipment($sh) !== [] && ((array)get_shipment($sh))['delivery_status'] === 'delivered' && count(pod_records($sh)) === 2);
// 2.9.2: a recorded delivery blocks undoing the loading
$revertBlocked = false;
try {
    revert_loaded($sh, 'Test revert after delivery');
} catch (RuntimeException $e) {
    $revertBlocked = $e->getMessage() === t('err_revert_delivered');
}
check('2.9.2: loading cannot be reverted once a delivery is recorded', $revertBlocked && ((array)get_shipment($sh))['loading_status'] === 'Loaded');
// 2.9.2: reverting a loading also clears the seal number
$sh2 = save_shipment(['company' => 'Acme GmbH', 'street' => 'Hauptstrasse 1', 'postcode_city' => '10115 Berlin', 'country' => 'DE', 'pallets' => 1, 'ctn' => 2, 'gross_kg' => 20, 'goods' => 'Parts', 'instructions' => '', 'planned_carrier' => 'DSV', 'crn' => [1 => 'SEAL-2'], 'po' => [], 'sh_mode' => 'auto'], null, bin2hex(random_bytes(16)));
mark_loaded($sh2, ['loaded_carrier' => 'DSV', 'truck_plate' => '', 'seal_number' => 'SL 9', 'load_notes' => '', 'loaded_at_local' => (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d\TH:i'), 'confirm_incomplete' => '1']);
revert_loaded($sh2, 'Wrong truck');
$s2 = (array)get_shipment($sh2);
check('2.9.2: reverting the loading clears the seal number', $s2['loading_status'] === 'Pending' && ($s2['seal_number'] ?? '') === '');
$podPdf = pod_pdf((array)get_shipment($sh))->bytes();
check('POD PDF: produced with outcomes and the signature image', str_starts_with($podPdf, '%PDF-') && str_contains($podPdf, 'Delivered with reservations') && str_contains($podPdf, '/Subtype /Image'));
$pdo->exec('UPDATE shipment_pod SET created_at=UTC_TIMESTAMP()-INTERVAL 800 DAY');
$pdo->exec("UPDATE shipment_files SET created_at=UTC_TIMESTAMP()-INTERVAL 800 DAY WHERE kind<>'loading'");
check('POD: records older than 2 years are removed by housekeeping', pod_purge_old() >= 2 && pod_records($sh) === []);

// ------------------------------------------------------------------ G: licence module api gates the API
save_setting('api_enabled', '1');
check('API: enabled during the trial (module included)', api_enabled());
$GLOBALS['_license_state'] = ['status' => 'licensed', 'licensed' => true, 'writable' => true, 'features' => ['cmr' => true, 'labels' => true, 'dock' => true, 'verification' => true, 'analytics' => true, 'pod' => false, 'api' => false], 'max_users' => 10, 'days_left' => 100, 'until' => '2027-12-31', 'data' => null];
check('API: off without the api module, even when switched on', !api_enabled());
check('POD: off without the pod module, even when switched on', !pod_active());
unset($GLOBALS['_license_state']);
fn_harness_finish('v290_mariadb');
