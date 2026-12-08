<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * TST-01: behaviour of the front controller (public/index.php + routes.php + endpoints.php), checked by sending real
 * HTTP requests through tests/_harness.php fn_probe(). Replaces the source-text checks on public/index.php that the
 * older version tests made (each replaced check names this file).
 */
require __DIR__ . '/_harness.php';
const FN_ADMIN_ROLE_ONLY_PROBE = '@admin-role';

$post = static fn (string $p, array $data, array $perms, string $role = 'operator', array $extra = []): array => fn_probe(array_replace_recursive(['method' => 'POST', 'get' => ['p' => $p], 'post' => $data + ['_csrf' => 'tok']] + fn_probe_user($perms, $role), $extra));
$get = static fn (string $p, array $query, array $perms, string $role = 'operator', array $extra = []): array => fn_probe(array_replace_recursive(['method' => 'GET', 'get' => ['p' => $p] + $query] + fn_probe_user($perms, $role), $extra));
$names = static fn (array $r): array => fn_probe_call_names($r);

// ---- routing basics ----------------------------------------------------------------------------------------------
$r = fn_probe(['method' => 'GET', 'get' => ['p' => 'dashboard'], 'headers' => [], 'path' => '/x'] + fn_probe_user(['dashboard.view']));
check('front controller: a known page with its permission does not answer 404/403', !in_array($r['status'], [403, 404], true) && in_array('require_perm:dashboard.view', $names($r), true));
$base = fn_probe_server()[0];
$ctx = stream_context_create(['http' => ['ignore_errors' => true, 'header' => 'X-Fn-Probe: ' . base64_encode((string)json_encode(['trace_file' => tempnam(sys_get_temp_dir(), 'p')] + fn_probe_user([])))]]);
$body = (string)@file_get_contents($base . '/no-such-page/deep', false, $ctx);
$st = (int)preg_replace('#^HTTP/\S+\s+(\d+).*#', '$1', $http_response_header[0] ?? '');
check('unknown paths answer a real 404 before any routing (no sign-in check, no app page)', $st === 404 && src_has($body, '404'));
$r = $get('no-such-route', [], ['dashboard.view']);
check('an unknown ?p= route answers 404', $r['status'] === 404);
$r = $get('view', [], []);
check('old route "view" is served by the shipments page (shipments.view)', $r['status'] === 403 && in_array('require_perm:shipments.view', $names($r), true));
foreach (['dashboard' => 'dashboard.view', 'new' => 'shipments.create', 'shipments' => 'shipments.view', 'detail' => 'shipments.view', 'loading' => 'loading.view', 'loading-scan' => 'loading.confirm', 'print-docs' => 'shipments.print', 'customers' => 'customers.view', 'customers-review' => 'customers.view', 'carriers' => 'carriers.view', 'users' => 'admin.users', 'history' => 'history.view', 'reports' => 'reports.view', 'update-database' => 'admin.database', 'system-update' => 'admin.updates', 'integrity' => 'admin.integrity', 'system-health' => 'admin.integrity', 'page-setup' => 'admin.page_setup', 'license' => 'admin.settings'] as $route => $perm) {
    $r = $get($route, [], []);
    check("page {$route}: refused (403) without {$perm}, checked before the view", $r['status'] === 403 && ($names($r)[0] ?? '') === 'require_perm:' . $perm);
}
$r = $get('new', ['edit' => 'NL1'], ['shipments.create']);
check('New CMR in correction mode (?edit=) needs shipments.correct instead of shipments.create', $r['status'] === 403 && in_array('require_perm:shipments.correct', $names($r), true));
foreach (['setup', 'references', 'password', 'changelog', 'search'] as $route) {
    check("page {$route} is a registered route (not 404)", fn_is_page_route_probe($route));
}
function fn_is_page_route_probe(string $route): bool
{
    require_once dirname(__DIR__) . '/app/core/routes.php';
    return fn_is_page_route($route);
}
$r = $get('settings', [], ['admin.integrity'], 'operator', ['returns' => []]);
check('General Settings without admin.settings goes to the first tab the user may open', $r['status'] === 302 && src_has((string)($r['headers']['location'] ?? ''), 'p=integrity'));
$r = $get('reports', [], ['reports.view'], 'admin', ['features' => ['analytics' => false], 'headers' => ['Accept' => 'application/json']]);
check('Analytics without the licence module: refused before the permission check, admin included', $r['status'] === 403 && in_array('require_login', $names($r), true) && !in_array('require_perm:reports.view', $names($r), true));
$r = $get('label-test', [], []);
check('old route label-test signs in and redirects to the label tab of Page setup', $r['status'] === 302 && src_has((string)($r['headers']['location'] ?? ''), 'p=page-setup') && src_has((string)($r['headers']['location'] ?? ''), 'tab=label'));

// ---- SEC-01: central CSRF check ------------------------------------------------------------------------------------
foreach (['loading-save', 'loading-scan-api', 'keepalive', 'print-event', 'customers', 'carriers', 'settings', 'api-customer-match'] as $route) {
    $r = fn_probe(['method' => 'POST', 'get' => ['p' => $route], 'post' => ['_csrf' => 'wrong']] + fn_probe_user(['loading.confirm', 'customers.view', 'carriers.view', 'admin.settings', 'shipments.print', 'shipments.create']));
    check("POST {$route} with a wrong CSRF token: 419, refused before any permission or domain call", $r['status'] === 419 && $r['calls'] === []);
}
$r = fn_probe(['method' => 'POST', 'get' => ['p' => 'loading-save'], 'post' => []] + fn_probe_user(['loading.confirm']));
check('POST without a CSRF token: 419', $r['status'] === 419);
$r = fn_probe(['method' => 'POST', 'get' => ['p' => 'loading-save'], 'post' => ['_csrf' => 'wrong'], 'headers' => ['Accept' => 'application/json']] + fn_probe_user(['loading.confirm']));
check('D-2: signed in, fetch POST with a wrong token: 419 with a JSON body', $r['status'] === 419 && (json_decode($r['body'], true)['csrf'] ?? false) === true);

// ---- D-2: POST without a signed-in user ------------------------------------------------------------------------------
foreach (['new', 'customers', 'carriers', 'settings'] as $route) {
    $r = fn_probe(['method' => 'POST', 'get' => ['p' => $route], 'post' => ['_csrf' => 'whatever']]);
    check("D-2: browser POST {$route} without a session: redirect to the sign-in page, nothing runs", $r['status'] === 302 && src_has((string)($r['headers']['location'] ?? ''), 'login.php') && $r['calls'] === []);
}
foreach (['loading-save', 'loading-scan-api', 'api-customer-match'] as $route) {
    foreach ([['Accept' => 'application/json'], ['X-Requested-With' => 'fetch']] as $h) {
        $r = fn_probe(['method' => 'POST', 'get' => ['p' => $route], 'post' => ['_csrf' => 'whatever'], 'headers' => $h]);
        $j = json_decode($r['body'], true);
        check("D-2: fetch POST {$route} without a session (" . array_key_first($h) . "): 401 JSON {expired, login}", $r['status'] === 401 && ($j['expired'] ?? false) === true && ($j['login'] ?? false) === true && $r['calls'] === []);
    }
}
$r = $post('loading-save', ['sh' => ''], ['loading.confirm']);
check('D-2: signed in with a valid token: the POST is processed (reaches the handler)', $r['status'] !== 419 && $r['status'] !== 401 && in_array('require_perm:loading.confirm', fn_probe_call_names($r), true));

// ---- loading endpoints ---------------------------------------------------------------------------------------------
$r = $get('loading-save', [], ['loading.confirm']);
check('loading-save: GET refused (405)', $r['status'] === 405 && !in_array('mark_loaded', $names($r), true));
$r = $post('loading-save', ['sh' => 'NL1'], []);
check('loading-save: without loading.confirm 403, nothing loaded', $r['status'] === 403 && !in_array('mark_loaded', $names($r), true));
$carriers = ['db' => ["INSERT INTO carriers(name,active) VALUES('DHL',1),('Old Co',0)"]];
$form = ['sh' => ' NL1 ', 'truck_plate' => ' ab-12 ', 'load_notes' => ' n ', 'loaded_at_local' => '2026-12-07T10:00', 'responsible' => 'op2', 'confirm_incomplete' => '1'];
$r = $post('loading-save', $form + ['carrier_choice' => 'DHL'], ['loading.confirm'], 'operator', $carriers);
$args = fn_probe_args($r, 'mark_loaded');
check('loading-save: an active saved carrier is accepted and passed to mark_loaded with the trimmed form', $r['status'] === 200 && json_decode($r['body'], true) === ['ok' => true] && $args !== null && $args[0] === 'NL1' && $args[1]['loaded_carrier'] === 'DHL' && $args[1]['truck_plate'] === 'ab-12' && $args[1]['load_notes'] === 'n');
check('loading-save: the chosen responsible user and the "load anyway" tick reach the core flow (validated there)', $args !== null && $args[1]['responsible'] === 'op2' && $args[1]['confirm_incomplete'] === '1');
check('loading-save: success sets the flash message shown after the page reload', ($r['session']['_flash'][0] ?? null) === ['ok', 'Shipment marked as loaded.'] || (($r['session']['_flash'][0][0] ?? '') === 'ok'));
$r = $post('loading-save', $form + ['carrier_choice' => 'Old Co'], ['loading.confirm'], 'operator', $carriers);
check('loading-save: an inactive (or unknown) carrier is refused with 422, nothing loaded', $r['status'] === 422 && !in_array('mark_loaded', $names($r), true) && (json_decode($r['body'], true)['ok'] ?? null) === false);
$r = $post('loading-save', $form + ['carrier_choice' => '__other__', 'other_carrier' => '  Fast Freight  '], ['loading.confirm'], 'operator', $carriers);
check('loading-save: "Other" takes the typed carrier name', (fn_probe_args($r, 'mark_loaded')[1]['loaded_carrier'] ?? '') === 'Fast Freight');
$r = $post('loading-save', $form + ['carrier_choice' => '__other__', 'other_carrier' => str_repeat('x', 151)], ['loading.confirm'], 'operator', $carriers);
check('loading-save: a carrier name over 150 characters is refused', $r['status'] === 422 && !in_array('mark_loaded', $names($r), true));
$r = $post('loading-save', $form + ['carrier_choice' => 'DHL'], ['loading.confirm'], 'operator', $carriers + ['returns' => ['mark_loaded' => ['throw' => 'RuntimeException', 'message' => 'Not pending']]]);
check('loading-save: a domain error is shown as it is (422 JSON)', $r['status'] === 422 && (json_decode($r['body'], true)['error'] ?? '') === 'Not pending');
$r = $post('loading-save', $form + ['carrier_choice' => 'DHL'], ['loading.confirm'], 'operator', $carriers + ['returns' => ['mark_loaded' => ['throw' => 'PDOException', 'message' => 'SQLSTATE secret table']]]);
check('loading-save: an internal error is hidden behind a reference and counted for the fnAdmin error notice (OBS-01)', $r['status'] === 422 && !str_contains($r['body'], 'secret') && ($r['error_report']['total'] ?? 0) === 1);

$r = $post('loading-save-batch', ['sh' => ['NL1', 'NL2'], 'carrier_choice' => 'DHL', 'loaded_at_local' => '2026-12-07T10:00'], ['loading.confirm'], 'operator', $carriers);
$args = fn_probe_args($r, 'mark_loaded_batch');
check('loading-save-batch: POST + loading.confirm + CSRF, the list and the same validated carrier reach mark_loaded_batch', $r['status'] === 200 && $args !== null && $args[0] === ['NL1', 'NL2'] && $args[1]['loaded_carrier'] === 'DHL' && (json_decode($r['body'], true)['loaded'] ?? null) === ['NL1', 'NL2']);
$r = $get('loading-save-batch', [], ['loading.confirm']);
check('loading-save-batch: GET refused', $r['status'] === 405);
$r = $post('loading-save-batch', ['sh' => ['NL1'], 'carrier_choice' => 'DHL'], [], 'operator', $carriers);
check('loading-save-batch: without loading.confirm 403', $r['status'] === 403 && !in_array('mark_loaded_batch', $names($r), true));
$r = $post('loading-save-batch', ['sh' => ['NL1', 'NL2'], 'carrier_choice' => 'DHL'], ['loading.confirm'], 'operator', $carriers + ['returns' => ['mark_loaded_batch' => ['throw' => 'BatchLoadException', 'message' => 'NL2 failed']]]);
check('loading-save-batch: a failure part-way (BatchLoadException) is reported as 422 with its message, not a generic 500', $r['status'] === 422 && src_has($r['body'], 'NL2 failed') && array_key_exists('loaded', (array)json_decode($r['body'], true)));

$r = $get('loading-data', ['q' => str_repeat('a', 150)], ['loading.view'], 'operator', ['returns' => ['loading_pending_rows' => [['sh' => 'NL1', 'ctn' => 12, 'planned_pickup_date' => 'x', 'planned_driver_name' => 'y', 'planned_trailer_plate' => 'z', 'planned_truck_plate' => null, 'pallet_total' => '3', 'pallet_scanned' => '1']], 'loading_pending_count' => 1]]);
$j = json_decode($r['body'], true);
$row = $j['rows'][0] ?? [];
check('loading-data: needs loading.view; JSON rows carry the formatted quantity text, not the raw carton count', $r['status'] === 200 && ($row['qty_text'] ?? '') !== '' && !array_key_exists('ctn', $row) && in_array('require_perm:loading.view', $names($r), true));
check('loading-data: pallet_total / pallet_scanned are integers for the batch checkbox; planned driver/date/trailer are not sent', ($row['pallet_total'] ?? null) === 3 && ($row['pallet_scanned'] ?? null) === 1 && !isset($row['planned_driver_name']) && ($row['planned_truck_plate'] ?? null) === '');
check('loading-data: the search text is cut to 100 characters, never cached', strlen((string)(fn_probe_args($r, 'loading_pending_rows')[0] ?? '')) === 100 && src_has((string)($r['headers']['cache-control'] ?? ''), 'no-store'));

// ---- scanning ------------------------------------------------------------------------------------------------------
$scan = ['sh' => 'NL1', 'code' => 'NL1-P01', 'source' => 'camera', 'client_event_id' => 'e1', 'expected_user' => 'op1'];
$r = $get('loading-scan-api', [], ['loading.confirm']);
check('scan API: GET refused', $r['status'] === 405);
$r = $post('loading-scan-api', $scan, []);
check('scan API: without loading.confirm 403', $r['status'] === 403 && !in_array('pallet_scan_record', $names($r), true));
$r = $post('loading-scan-api', $scan, ['loading.confirm']);
check('scan API: one SH calls pallet_scan_record() with the signed-in user', $r['status'] === 200 && (fn_probe_args($r, 'pallet_scan_record') ?? [])[4] === 'op1' && !in_array('pallet_scan_record_group', $names($r), true));
$r = $post('loading-scan-api', ['sh' => 'NL1, NL2,'] + $scan, ['loading.confirm']);
check('scan API: a comma-separated list of 2+ SH calls the group function with the trimmed list', (fn_probe_args($r, 'pallet_scan_record_group') ?? [])[0] === ['NL1', 'NL2'] && !in_array('pallet_scan_record', $names($r), true));
$r = $post('loading-scan-api', ['expected_user' => 'someone-else'] + $scan, ['loading.confirm']);
check('scan API: a queued scan of another user is refused with 409 and nothing is recorded', $r['status'] === 409 && (json_decode($r['body'], true)['user_mismatch'] ?? false) === true && !in_array('pallet_scan_record', $names($r), true));
$r = $post('loading-scan-api', ['source' => 'manual'] + $scan, ['loading.confirm']);
check('scan API: a typed code without loading.manual_entry is treated as a camera scan (token required)', (fn_probe_args($r, 'pallet_scan_record') ?? [])[2] === 'camera');
$r = $post('loading-scan-api', ['source' => 'manual'] + $scan, ['loading.confirm', 'loading.manual_entry']);
check('scan API: with loading.manual_entry a typed code stays a manual entry', (fn_probe_args($r, 'pallet_scan_record') ?? [])[2] === 'manual');
$r = $post('loading-scan-api', $scan, ['loading.confirm'], 'operator', ['returns' => ['pallet_scan_record' => ['throw' => 'ScanRequestException', 'message' => 'bad']]]);
check('scan API: a bad request answers 422 (the client drops it)', $r['status'] === 422);
$r = $post('loading-scan-api', $scan, ['loading.confirm'], 'operator', ['returns' => ['pallet_scan_record' => ['throw' => 'RuntimeException', 'message' => 'deadlock']]]);
check('scan API: any other failure answers 503 with Retry-After (the queued scan is retried, never lost)', $r['status'] === 503 && ($r['headers']['retry-after'] ?? '') === '3' && (json_decode($r['body'], true)['retry'] ?? false) === true);
$r = $post('loading-scan-reset', ['sh' => 'NL1'], ['loading.confirm']);
check('scan reset: POST + loading.confirm + CSRF, one SH calls pallet_scan_reset()', $r['status'] === 200 && fn_probe_args($r, 'pallet_scan_reset') === ['NL1', 'op1']);
$r = $post('loading-scan-reset', ['sh' => 'NL1,NL2'], ['loading.confirm']);
check('scan reset: 2+ SH use the group reset', fn_probe_args($r, 'pallet_scan_reset_group') === [['NL1', 'NL2'], 'op1']);
$r = $post('loading-scan-reset', ['sh' => 'NL1'], []);
check('scan reset: without loading.confirm 403', $r['status'] === 403 && !in_array('pallet_scan_reset', $names($r), true));
$r = $get('csrf-token', [], []);
check('csrf-token: a signed-in scan page gets the current token and login as JSON, never cached', ($j = json_decode($r['body'], true)) && $j['token'] === 'tok' && $j['login'] === 'op1' && src_has((string)($r['headers']['cache-control'] ?? ''), 'no-store'));
$r = $get('loading-scan', [], []);
check('camera allowed only on the scan page (Permissions-Policy camera=(self))', src_has((string)($r['headers']['permissions-policy'] ?? ''), 'camera=(self)'));
$r = $get('loading', [], []);
check('other pages do not get the camera permission from the front controller', !str_contains((string)($r['headers']['permissions-policy'] ?? ''), 'camera=(self)'));

// ---- printing ------------------------------------------------------------------------------------------------------
foreach (['print-cmr' => 'cmr', 'print-labels' => 'labels', 'both' => ''] as $old => $only) {
    $r = $get($old, ['sh' => 'NL1'], ['shipments.print']);
    $loc = (string)($r['headers']['location'] ?? '');
    check("old print page {$old} redirects to the print page (bookmarks keep working)", $r['status'] === 302 && src_has($loc, 'p=print-docs') && src_has($loc, 'sh=NL1') && src_has($loc, 'only=' . $only) && src_has($loc, 'auto=1'));
}
$r = $get('print-cmr', ['sh' => 'NL1'], []);
check('old print pages need shipments.print', $r['status'] === 403);
$r = $post('print-event', ['sh' => 'NL1', 'kind' => 'cmr', 'ajax' => '1'], ['shipments.print'], 'operator', ['db' => []]);
check('print-event: POST + CSRF + shipments.print; the print page gets JSON {ok:true}', $r['status'] === 200 && json_decode($r['body'], true) === ['ok' => true]);
$r = $post('print-event', ['sh' => 'NL1', 'kind' => 'cmr'], ['shipments.print']);
check('print-event without ajax redirects to the CMR PDF', $r['status'] === 302 && src_has((string)($r['headers']['location'] ?? ''), 'p=pdf-cmr'));
$r = $post('print-event', ['sh' => 'NL1', 'kind' => 'labels', 'ajax' => '1'], ['shipments.print'], 'operator', ['features' => ['labels' => false]]);
check('label print events are refused without the labels module (400)', $r['status'] === 400);
$r = $post('print-event', ['sh' => 'NL1', 'kind' => 'other'], ['shipments.print']);
check('print-event: unknown kind refused (400)', $r['status'] === 400);
$r = $get('pdf-labels', ['sh' => 'NL1'], ['shipments.print'], 'operator', ['features' => ['labels' => false], 'headers' => ['Accept' => 'application/json']]);
check('label PDF refused without the labels module, before the permission check', $r['status'] === 403 && !in_array('labels_pdf', $names($r), true) && !in_array('require_perm:shipments.print', $names($r), true));
foreach (['pdf-label-test', 'label-test-pdf'] as $route) {
    $r = $get($route, [], ['admin.page_setup'], 'admin', ['features' => ['labels' => false], 'headers' => ['Accept' => 'application/json']]);
    check("{$route} refused without the labels module", $r['status'] === 403 && !in_array('label_test_pdf', $names($r), true));
    $r = $get($route, [], ['admin.page_setup']);
    check("{$route} with the module and admin.page_setup prints the test label", in_array('label_test_pdf', $names($r), true));
}
$r = $get('pdf-cmr', ['sh' => 'NL1'], ['shipments.print']);
check('CMR PDF needs shipments.print and renders for the requested SH', fn_probe_args($r, 'cmr_pdf') === ['NL1']);
$r = $get('calibration', [], []);
check('calibration PDF needs admin.page_setup', $r['status'] === 403 && !in_array('calibration_pdf', $names($r), true));

// ---- small JSON endpoints ------------------------------------------------------------------------------------------
$r = $get('country-iso', ['country' => 'Netherlands'], []);
check('country-iso needs customers.view', $r['status'] === 403);
$r = $get('country-iso', ['country' => 'Netherlands'], ['customers.view']);
check('country-iso answers the ISO code and the full English name', json_decode($r['body'], true) === ['iso' => 'NL', 'name' => 'The Netherlands']);
$r = $post('keepalive', [], []);
check('keepalive: POST + CSRF + sign-in, renews the activity time', $r['status'] === 200 && (json_decode($r['body'], true)['ok'] ?? false) === true && isset($r['session']['last_activity']));
$r = $get('session-status', [], [], 'operator', ['session' => ['last_activity' => time(), 'login_at' => time()]]);
check('session-status reports the remaining seconds', ($j = json_decode($r['body'], true)) && $j['ok'] === true && $j['remaining_seconds'] > 0);

// ---- customers -----------------------------------------------------------------------------------------------------
$cust = ['db' => ["INSERT INTO customers(company,street,postcode_city,country,country_iso,active) VALUES('100% Fresh B.V.','S 1','1000 AA','NL','NL',1),('1000 Fresh','S 2','2000','NL','NL',1),('A_B Trading','S 3','3000','NL','NL',1),('AXB Trading','S 4','4000','NL','NL',1),('Hidden','S','1','NL','NL',0)"]];
$r = $get('api-customers', ['q' => '100%'], ['customers.view'], 'operator', $cust);
$companies = array_column((array)json_decode($r['body'], true), 'company');
check('api-customers (SEC-04): a typed % is matched literally, not as a wildcard', $companies === ['100% Fresh B.V.']);
$r = $get('api-customers', ['q' => 'A_B'], ['customers.view'], 'operator', $cust);
check('api-customers (SEC-04): a typed _ is matched literally', array_column((array)json_decode($r['body'], true), 'company') === ['A_B Trading']);
$r = $get('api-customers', ['q' => 'Hidden'], ['customers.view'], 'operator', $cust);
check('api-customers: inactive customers are not offered', json_decode($r['body'], true) === []);
$r = $get('api-customers', ['q' => 'Fresh'], [], 'operator', $cust);
check('api-customers needs customers.view', $r['status'] === 403);
$r = $get('api-customer-match', ['company' => 'x'], ['shipments.create']);
check('customer match: GET refused (POST + CSRF only)', $r['status'] === 405 && !in_array('customer_match_report', $names($r), true));
$r = $post('api-customer-match', ['company' => str_repeat('c', 300), 'country' => 'Netherlands'], ['shipments.create']);
$in = fn_probe_args($r, 'customer_match_report')[0] ?? [];
check('customer match: fields cut to 190 characters, country code added, answered as JSON', $r['status'] === 200 && mb_strlen((string)$in['company']) === 190 && $in['country_iso'] === 'NL' && (json_decode($r['body'], true)['ok'] ?? false) === true);
$r = $post('api-customer-match', ['company' => 'x'], []);
check('customer match: needs shipments.create, shipments.correct or customers.edit', $r['status'] === 403);
$r = $post('api-customer-match', ['company' => 'x'], ['customers.edit']);
check('customer match: customers.edit alone is enough', $r['status'] === 200);
$verify = ['company' => 'A', 'street' => 'B 1', 'postcode_city' => '1000', 'country' => 'Netherlands'];
$r = $post('api-customer-verify', $verify, ['shipments.create'], 'operator', ['db' => ["INSERT INTO settings VALUES('verify_customers_online','1')"]]);
check('customer verify: the session is released (closed) before the online services are called', (fn_probe_args($r, 'customer_verify_with_cache') ?? [1 => -1])[1] !== PHP_SESSION_ACTIVE && $r['status'] === 200);
$r = $post('api-customer-verify', ['street' => ''] + $verify, ['shipments.create']);
check('customer verify: an incomplete address is not sent online', (json_decode($r['body'], true)['incomplete'] ?? false) === true && !in_array('customer_verify_with_cache', $names($r), true));

// ---- bulk verification (admins only) -------------------------------------------------------------------------------
$r = $post('customers-verify-batch', [], ['customers.review'], 'operator');
check('bulk verify: refused for a non-admin even with customers.review', $r['status'] === 403 && !in_array('customer_bulk_verify_batch', $names($r), true));
$r = $post('customers-verify-batch', ['limit' => 50], [FN_ADMIN_ROLE_ONLY_PROBE], 'admin', ['db' => ["INSERT INTO settings VALUES('customer_bulk_verify','1')"]]);
check('bulk verify: an admin runs one batch, at most 5 customers', $r['status'] === 200 && (fn_probe_args($r, 'customer_bulk_verify_batch')[0] ?? 0) === 5);
$r = $post('customers-verify-batch', [], [FN_ADMIN_ROLE_ONLY_PROBE], 'admin', ['db' => ["INSERT INTO settings VALUES('customer_bulk_verify','0')"]]);
check('bulk verify: switched off in the settings = 403, nothing verified', $r['status'] === 403 && !in_array('customer_bulk_verify_batch', $names($r), true));
$r = $post('customers-verify-batch', [], [FN_ADMIN_ROLE_ONLY_PROBE], 'admin', ['writable' => false]);
check('bulk verify: a read-only licence writes nothing (403)', $r['status'] === 403 && !in_array('customer_bulk_verify_batch', $names($r), true));
$r = $post('customers-verify-batch', [], [FN_ADMIN_ROLE_ONLY_PROBE], 'admin', ['features' => ['verification' => false], 'headers' => ['Accept' => 'application/json']]);
check('bulk verify: refused without the verification module', $r['status'] === 403 && !in_array('customer_bulk_verify_batch', $names($r), true));
// ---- backups -------------------------------------------------------------------------------------------------------
$r = $get('download-backup', [], ['admin.database'], 'admin');
check('backup download: GET refused', $r['status'] === 405);
$r = $post('download-backup', ['file' => 'x'], ['admin.database'], 'operator');
check('backup download: needs the Admin role as well as admin.database', $r['status'] === 403);
$r = $post('download-backup', ['file' => '../config.php'], ['admin.database'], 'admin');
check('backup download: a name that is not a backup file is refused (404)', $r['status'] === 404);

fn_harness_finish('front_controller_behaviour');
