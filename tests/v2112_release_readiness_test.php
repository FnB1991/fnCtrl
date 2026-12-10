<?php

declare(strict_types=1);
/*
 * 2.11.2: defects found by the 2.11.1 commercial readiness validation (clean install and licence lifecycle).
 * - LIC-01: the integration API followed the licence module but not the licence state. A revoked, suspended or
 *   offline-blocked installation kept accepting and serving orders; a read-only installation kept accepting writes.
 * - API-01: validation errors of POST /v1/shipments carried an empty `field`.
 * - INST-03: the installer named only the housekeeping job, not the required licence check.
 * - UX-01: the setup wizard said "three" steps and shows four.
 * - MON-01: a new installation had no integrity baseline until its first update.
 * - MON-02..04: System health did not show the licence state, failed webhook deliveries or a missing baseline.
 */
define('FNCONTROL_TEST_BOOTSTRAP', true);
require __DIR__ . '/_harness.php';
require __DIR__ . '/_source_match.php';
require_once dirname(__DIR__) . '/app/core/typed.php';
require_once dirname(__DIR__) . '/app/core/helpers.php';
require_once dirname(__DIR__) . '/app/core/api.php';

$root = dirname(__DIR__);

// LIC-01: licence state -> API answer
$active = ['status' => 'licensed', 'writable' => true];
$expiring = ['status' => 'expiring', 'writable' => true];
$grace = ['status' => 'grace', 'writable' => true];
$trial = ['status' => 'trial', 'writable' => true];
$readonly = ['status' => 'readonly', 'writable' => false];
$blocked = ['status' => 'blocked', 'writable' => false, 'block_reason' => 'revoked'];
foreach (['GET', 'POST'] as $m) {
    foreach (['licensed' => $active, 'expiring' => $expiring, 'grace' => $grace, 'trial' => $trial] as $name => $state) {
        check("LIC-01 $name licence: $m goes on", api_license_problem($state, $m) === null);
    }
}
check('LIC-01 read-only licence: GET still answers', api_license_problem($readonly, 'GET') === null);
check('LIC-01 read-only licence: POST is refused with licence_read_only', (api_license_problem($readonly, 'POST')[0] ?? '') === 'licence_read_only');
foreach (['revoked', 'suspended', 'unknown', 'offline'] as $reason) {
    $b = ['block_reason' => $reason] + $blocked;
    check("LIC-01 blocked ($reason): GET is refused with licence_blocked", (api_license_problem($b, 'GET')[0] ?? '') === 'licence_blocked');
    check("LIC-01 blocked ($reason): POST is refused with licence_blocked", (api_license_problem($b, 'POST')[0] ?? '') === 'licence_blocked');
}
check('LIC-01 an empty state (no licence information) is treated as not writable for writes', api_license_problem([], 'POST') !== null);
$handle = src_function(src_file("$root/app/core/api.php"), 'api_handle');
check('LIC-01 api_handle() applies the licence gate after the token, rate limit and maintenance checks and before any route', src_pos($handle, 'maintenance_active()') !== false
    && src_pos($handle, 'api_license_gate($method);') !== false
    && src_pos($handle, 'api_license_gate($method);') > src_pos($handle, 'maintenance_active()')
    && src_pos($handle, 'api_license_gate($method);') < src_pos($handle, "'/v1/ping'"));

// API-01: field names of validation errors
$map = ['company' => 'consignee.company', 'street' => 'consignee.street', 'postcode_city' => 'consignee.postcode_city', 'country' => 'consignee.country_iso',
    'pallets' => 'pallets', 'ctn' => 'cartons', 'gross_kg' => 'gross_weight_kg', 'net_kg_manual' => 'net_weight_kg', 'goods' => 'goods_description',
    'instructions' => 'instructions', 'planned_pickup_date' => 'planned_pickup_date', 'planned_driver_name' => 'planned_driver_name',
    'crn[1]' => 'references[0].crn', 'crn[10]' => 'references[9].crn', 'po[2]' => 'references[1].po', 'manual_reason' => '', 'unknown' => ''];
$bad = [];
foreach ($map as $form => $api) {
    if (api_error_field($form) !== $api) {
        $bad[] = "$form => " . api_error_field($form);
    }
}
check('API-01 every New CMR form field maps to its API field name (fields the API has no equivalent for stay empty)', $bad === [], implode(', ', $bad));
$orderForm = src_function(src_file("$root/app/core/api.php"), 'api_order_form');
check('API-01 api_order_form() uses the field map of validate_shipment() (6th element)', src_pos($orderForm, '$validated[5]') !== false && src_pos($orderForm, 'api_error_field(') !== false);

// INST-03: the installer prints every scheduled job, the licence check first
$installer = (string)file_get_contents("$root/bin/fncontrol-install.php");
$posLicence = strpos($installer, "/bin/fncontrol-license-check.php");
$posHouse = strpos($installer, "/bin/fncontrol-housekeeping.php >/dev/null");
check('INST-03 installer output lists the licence check (every minute) before housekeeping', $posLicence !== false && $posHouse !== false && $posLicence < $posHouse
    && str_contains($installer, "'  * * * * * php ' . \$root . '/bin/fncontrol-license-check.php"));
check('INST-03 installer output also names the backup and webhook retry jobs', str_contains($installer, '/bin/fncontrol-backup.php') && str_contains($installer, '/bin/fncontrol-housekeeping.php --webhooks'));

// UX-01: the setup wizard intro matches its four steps in every language
$words = ['en' => 'Four', 'pt' => 'Quatro', 'nl' => 'Vier'];
foreach ($words as $lang => $word) {
    $L = require "$root/lang/$lang.php";
    check("UX-01 setup_intro ($lang) says four steps", is_array($L) && str_starts_with((string)($L['setup_intro'] ?? ''), $word . ' '));
    check("INST-03 install_done_cron_optional exists ($lang)", is_array($L) && ($L['install_done_cron_optional'] ?? '') !== '');
}
// MON-01: the installer writes the integrity baseline after config.php, never fatal
$posConfig = strpos($installer, 'install_write_config(');
$posBaseline = strpos($installer, 'update_integrity_baseline(install_app_version())');
check('MON-01 the installer writes the integrity baseline after config.php and before the self-check', $posConfig !== false && $posBaseline !== false && $posBaseline > $posConfig
    && $posBaseline < (int)strpos($installer, 'install_verify('));
check('MON-01 a failed baseline is reported, not fatal (inside try/catch, no exit)', (bool)preg_match('/try \{\s*\$baselineProblems = update_integrity_baseline\(install_app_version\(\)\);\s*\} catch \(Throwable \$e\)/', $installer));

// MON-02..04: System health lines
$health = (string)file_get_contents("$root/app/views/system-health.php");
foreach (['health_license' => 'MON-02 licence state', 'health_webhooks' => 'MON-03 webhook deliveries', 'health_integrity_baseline' => 'MON-04 integrity baseline'] as $key => $label) {
    check("$label is a System health line", str_contains($health, "t('$key')"));
}
check(
    'MON-03 the webhook line counts failed deliveries of the last 7 days and pending retries, only when a webhook is set',
    str_contains($health, "status='failed' AND created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY") && str_contains($health, "status='pending' AND attempts > 0") && str_contains($health, "setting('webhook_url', '') !== ''")
);
check('MON-02 a blocked or read-only licence is red, ending soon / grace is amber', str_contains($health, "in_array(\$licStatus, ['licensed', 'trial'], true) ? 'ok' : (in_array(\$licStatus, ['expiring', 'grace'], true) ? 'warn' : 'error')"));

// UI-30: every key saved (and logged) by the General Settings form has a History label in the map.
$settingsSrc = (string)file_get_contents($root . '/app/actions/settings.php');
$historySrc = (string)file_get_contents($root . '/app/core/history_text.php');
check('UI-30: settings key list found', preg_match('/\$keys = \[([^\]]+)\];/', $settingsSrc, $km) === 1);
$labelMap = (string)(src_function($historySrc, 'history_setting_label') ?? '');
foreach (array_map(static fn (string $k): string => trim($k, " '"), explode(',', $km[1] ?? '')) as $key) {
    check("UI-30: History label for setting {$key}", str_contains($labelMap, "'{$key}' =>"));
}

// UI-32: the status column of System health does not wrap (white-space:nowrap), so the webhook value must stay short
// enough for a 375 px phone in every language (it overflowed in PT and NL with the first wording).
foreach (['en', 'pt', 'nl'] as $lc) {
    $L = require $root . "/lang/{$lc}.php";
    $value = str_replace(['{failed}', '{waiting}'], '9', (string)($L['health_webhooks_value'] ?? ''));
    check("UI-32: short webhook status value ({$lc})", $value !== '' && mb_strlen($value) <= 28, $value);
}

fn_harness_finish('v2112_release_readiness');
