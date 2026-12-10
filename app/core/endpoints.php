<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * ARC-02 / ARC-04: the JSON and file endpoints of public/index.php (no view of their own), one function each.
 * Every handler authorises itself first (require_post / require_perm / csrf_check, unchanged from the inline code
 * they replace) and normally ends the request (exit) after sending its answer; index.php stops after a handler returns.
 * The central CSRF check in index.php runs before any of them for every POST (SEC-01); the checks inside each handler
 * stay as defence in depth.
 */

/**
 * Endpoints answered before the page router (outside its error page): name => handler.
 * @return array<string, callable():void>
 */
function fn_endpoints(): array
{
    return [
        'label-test' => 'endpoint_label_test',
        'user-dialog' => 'endpoint_user_dialog',
        'print-event' => 'endpoint_print_event',
        'keepalive' => 'endpoint_keepalive',
        'language-save' => 'endpoint_language_save',
        'session-status' => 'endpoint_session_status',
        'country-iso' => 'endpoint_country_iso',
        'loading-data' => 'endpoint_loading_data',
        'csrf-token' => 'endpoint_csrf_token',
        'loading-scan-api' => 'endpoint_loading_scan_api',
        'loading-scan-reset' => 'endpoint_loading_scan_reset',
        'loading-save' => 'endpoint_loading_save',
        'loading-save-batch' => 'endpoint_loading_save_batch',
        'customers-verify-batch' => 'endpoint_customers_verify_batch',
    ];
}

/**
 * Endpoints answered inside the page router's error handling (a crash shows the error page): name => handler.
 * @return array<string, callable():void>
 */
function fn_guarded_endpoints(): array
{
    return [
        'print-cmr' => 'endpoint_legacy_print_page',
        'print-labels' => 'endpoint_legacy_print_page',
        'both' => 'endpoint_legacy_print_page',
        'pdf-cmr' => 'endpoint_pdf_cmr',
        'pdf-cmr-multi' => 'endpoint_pdf_cmr_multi',
        'shipment-file' => 'endpoint_shipment_file',
        'pod-signature' => 'endpoint_pod_signature',
        'pdf-pod' => 'endpoint_pdf_pod',
        'pdf-labels' => 'endpoint_pdf_labels',
        'calibration' => 'endpoint_calibration',
        'pdf-label-test' => 'endpoint_label_test_pdf',
        'label-test-pdf' => 'endpoint_label_test_pdf',
        'download-backup' => 'endpoint_download_backup',
        'api-customers' => 'endpoint_api_customers',
        'api-customer-match' => 'endpoint_api_customer_check',
        'api-customer-verify' => 'endpoint_api_customer_check',
    ];
}

/** @param array<mixed> $data */
function fn_json_exit(array $data, int $status = 200, bool $noStore = true): never
{
    if ($status !== 200) {
        http_response_code($status);
    }
    header('Content-Type: application/json; charset=utf-8');
    if ($noStore) {
        header('Cache-Control: no-store');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function endpoint_label_test(): void
{
    require_login();
    redirect(app_url('page-setup', ['tab' => 'label']));
}

function endpoint_user_dialog(): void
{
    require_perm('admin.users');
    require dirname(__DIR__) . '/views/user-dialog.php';
}

function endpoint_print_event(): void
{
    require_post();
    csrf_check();
    require_perm('shipments.print');
    $sh = to_str($_POST['sh'] ?? '');
    $kind = to_str($_POST['kind'] ?? '');
    if (!get_shipment($sh) || !in_array($kind, ['cmr', 'labels'], true) || ($kind === 'labels' && !license_feature('labels'))) {
        http_response_code(400);
        exit(h(t('err_invalid_print_event')));
    }
    add_print_history_once($sh, $kind === 'cmr' ? 'CMR PDF prepared' : 'Labels generated');
    if (to_str($_POST['ajax'] ?? '') === '1') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
        exit;
    }
    header('Location: ' . app_url($kind === 'cmr' ? 'pdf-cmr' : 'pdf-labels', ['sh' => $sh]));
    exit;
}

function endpoint_keepalive(): void
{
    require_post();
    csrf_check();
    require_login();
    $_SESSION['last_activity'] = time();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'last_activity' => $_SESSION['last_activity']]);
    exit;
}

/** 2.10.1 (R12): saves the signed-in user's language (POST + CSRF); the language links themselves change the session only */
function endpoint_language_save(): void
{
    require_post();
    csrf_check();
    require_login();
    $lang = to_str($_POST['lang'] ?? '');
    $u = current_user();
    header('Content-Type: application/json; charset=utf-8');
    if ($u === null || !in_array($lang, ['en', 'pt', 'nl'], true) || $lang !== to_str($_SESSION['lang'] ?? '')) {
        http_response_code(422);
        echo json_encode(['ok' => false]);
        exit;
    }
    db()->prepare('UPDATE users SET language=? WHERE id=?')->execute([$lang, to_int($u['id'])]);
    unset($_SESSION['lang_save']);
    echo json_encode(['ok' => true]);
    exit;
}

function endpoint_session_status(): void
{
    require_login();
    [$idle, $absolute] = session_limits();
    $last = to_int($_SESSION['last_activity'] ?? time());
    $login = to_int($_SESSION['login_at'] ?? time());
    $remaining = max(0, min($last + $idle, $login + $absolute) - time());
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'remaining_seconds' => $remaining, 'last_activity' => $last]);
    exit;
}

/**
 * the ISO code and full English name of a typed country ("NL" -> NL, "The Netherlands"); both empty when unknown.
 * Used by the country fields (New CMR, Customers, Carriers, Settings) to replace an abbreviation when the field is left.
 */
function endpoint_country_iso(): void
{
    if (!can('customers.view') && !can('shipments.create') && !can('admin.settings') && !can('carriers.view')) {
        require_perm('customers.view');
    }
    header('Content-Type: application/json; charset=utf-8');
    $iso = country_iso(mb_substr(to_str($_GET['country'] ?? ''), 0, 100));
    echo json_encode(['iso' => $iso, 'name' => $iso !== '' ? country_name_from_iso($iso) : ''], JSON_UNESCAPED_UNICODE);
    exit;
}

function endpoint_loading_data(): void
{
    require_perm('loading.view');
    $loadingQ = mb_substr(trim(to_str($_GET['q'] ?? '')), 0, 100);
    $rows = loading_pending_rows($loadingQ);
    $loadingTotal = loading_pending_count($loadingQ);
    foreach ($rows as &$row) {
        $row['qty_text'] = qty_label(to_int($row['ctn']));
        unset($row['ctn'], $row['planned_pickup_date'], $row['planned_driver_name'], $row['planned_trailer_plate']);
        $row['planned_truck_plate'] = to_str($row['planned_truck_plate'] ?? '');
        $row['pallet_total'] = to_int($row['pallet_total']);
        $row['pallet_scanned'] = to_int($row['pallet_scanned']);
    }
    unset($row);
    fn_json_exit(['ok' => true, 'rows' => $rows, 'total' => $loadingTotal, 'limit' => FN_OUTBOUND_LIMIT]);
}

function endpoint_csrf_token(): void
{
    // lets a long-open scan page renew its CSRF token (same-origin JSON, never cached) and resend its queue.
    require_login();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'token' => csrf_token(), 'login' => to_str(current_user()['login'] ?? '')]);
    exit;
}

/** @return list<string> the SH list of a scan request ('sh' = one SH, or a comma-separated list from a combined scan session) */
function loading_request_sh_list(): array
{
    return array_values(array_filter(array_map('trim', explode(',', trim(to_str($_POST['sh'] ?? '')))), static fn ($v) => $v !== ''));
}

function endpoint_loading_scan_api(): void
{
    // one pallet scan (camera or typed). JSON in/out, idempotent per client_event_id.
    require_post();
    $scanUser = require_perm('loading.confirm');
    csrf_check();
    // typing a code by hand skips the label's signed token, so it needs its own permission;
    // without loading.manual_entry the entry is treated as a camera scan, which requires the token.
    $scanSource = to_str($_POST['source'] ?? 'camera');
    if ($scanSource === 'manual' && !can('loading.manual_entry')) {
        $scanSource = 'camera';
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    // A queued scan belongs to the user who made it: never record it under a different signed-in user (409, kept queued).
    if (to_str($_POST['expected_user'] ?? '') !== to_str($scanUser['login'] ?? '')) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'user_mismatch' => true, 'error' => t('scan_other_user')]);
        exit;
    }
    $scanShList = loading_request_sh_list();
    try {
        $scanResult = count($scanShList) > 1
            ? pallet_scan_record_group(db(), $scanShList, to_str($_POST['code'] ?? ''), $scanSource, to_str($_POST['client_event_id'] ?? ''), to_str($scanUser['login'] ?? ''))
            : pallet_scan_record(db(), trim(to_str($_POST['sh'] ?? '')), to_str($_POST['code'] ?? ''), $scanSource, to_str($_POST['client_event_id'] ?? ''), to_str($scanUser['login'] ?? ''));
        echo json_encode($scanResult, JSON_UNESCAPED_UNICODE);
    }
    // 422 only for a bad request (the client drops it); any other failure (deadlock, DB down…) is 503 so the
    // queued scan is retried with the same client_event_id and is never lost.
    // 2.11.3: the messages say what happened. A refused request or a server error is not a connection problem
    // (the browser shows scan_network_error itself when the request does not reach the server at all).
    catch (LoadingGroupTooLargeException $e) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (ScanRequestException $e) {
        error_log('[fnControl][scan] rejected: ' . $e->getMessage());
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => t('scan_request_rejected')], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[fnControl][scan] transient: ' . $e->getMessage());
        http_response_code(503);
        header('Retry-After: 3');
        echo json_encode(['ok' => false, 'retry' => true, 'error' => t('scan_server_error')], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function endpoint_loading_scan_reset(): void
{
    // cancel a scan session: the shipment's pallets go back to "not scanned" (scan_events keep the audit trail).
    require_post();
    $resetUser = require_perm('loading.confirm');
    csrf_check();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $resetShList = loading_request_sh_list();
    try {
        $n = count($resetShList) > 1 ? pallet_scan_reset_group(db(), $resetShList, to_str($resetUser['login'] ?? '')) : pallet_scan_reset(db(), trim(to_str($_POST['sh'] ?? '')), to_str($resetUser['login'] ?? ''));
        echo json_encode(['ok' => true, 'reset' => $n]);
    } catch (LoadingGroupTooLargeException $e) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (ScanRequestException $e) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => t('err_unavailable_loading')]);
    } catch (Throwable $e) {
        error_log('[fnControl][scan-reset] ' . $e->getMessage());
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => t('scan_server_error')], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

/**
 * DUP-02 / G-6: the loading form of the Outbound dialogs (single and batch): the actual carrier (an active saved carrier,
 * or "Other" typed in) and the loading details, validated the same way for both.
 * @param array<mixed> $post
 * @return array{loaded_carrier:string,truck_plate:string,load_notes:string,loaded_at_local:string,responsible:string}
 */
function loading_request_data(array $post): array
{
    $choice = trim(to_str($post['carrier_choice'] ?? ''));
    if ($choice === '__other__') {
        $carrier = trim(to_str($post['other_carrier'] ?? ''));
    } else {
        $q = db()->prepare('SELECT name FROM carriers WHERE active=1 AND name=? LIMIT 1');
        $q->execute([$choice]);
        $carrier = (string)($q->fetchColumn() ?: '');
    }
    if ($carrier === '') {
        throw new RuntimeException(t('err_actual_carrier'));
    }
    if (mb_strlen($carrier) > 150) {
        throw new RuntimeException(t('err_carrier_too_long'));
    }
    return [
        'loaded_carrier' => $carrier,
        'truck_plate' => trim(to_str($post['truck_plate'] ?? '')),
        'seal_number' => trim(to_str($post['seal_number'] ?? '')),
        'load_notes' => trim(to_str($post['load_notes'] ?? '')),
        'loaded_at_local' => trim(to_str($post['loaded_at_local'] ?? '')),
        'responsible' => to_str($post['responsible'] ?? ''),
    ];
}

function endpoint_loading_save(): void
{
    require_post();
    require_perm('loading.confirm');
    csrf_check();
    try {
        $data = loading_request_data($_POST);
        $data['confirm_incomplete'] = to_str($_POST['confirm_incomplete'] ?? '');
        // 2.10.0: loading photos are checked and copied first, then recorded in the loading's own transaction: the
        // shipment is Loaded with its photos, or nothing is saved (and the copied files are removed again)
        $photos = loading_photos_enabled() ? shipment_file_uploads($_FILES, 'loading_photos', 'loading', LOADING_PHOTOS_MAX) : [];
        $loadSh = trim(to_str($_POST['sh'] ?? ''));
        $login = to_str((current_user() ?? [])['login'] ?? '');
        $staged = shipment_file_stage($loadSh, 'loading', $photos);
        try {
            mark_loaded($loadSh, $data, null, $staged === [] ? null : static function (PDO $pdo, string $sh) use ($staged, $login): void {
                shipment_file_commit($pdo, $sh, 'loading', $staged, $login);
            });
        } catch (Throwable $e) {
            shipment_file_discard($staged);
            throw $e;
        }
        flash('ok', t('shipment_marked_loaded', ['sh' => $loadSh]));
        fn_json_exit(['ok' => true]);
    } catch (Throwable $e) {
        fn_json_exit(['ok' => false, 'error' => user_error_message($e, 'loading-save')], 422);
    }
}

/**
 * 2.10.0: a batch loading with photos. The photos are copied once per shipment before the batch starts and recorded
 * inside each shipment's own loading transaction; the copies of shipments that were not loaded are removed again.
 * @param array<mixed> $shList
 * @param array<mixed> $data
 * @param list<array{0:string,1:string,2:int}> $photos
 * @return array<mixed> mark_loaded_batch() result
 */
function loading_batch_with_photos(array $shList, array $data, array $photos, string $login): array
{
    $staged = [];
    $loaded = [];
    try {
        if ($photos !== []) {
            foreach (array_unique(array_filter(array_map(static fn ($v) => trim(to_str($v)), $shList), static fn ($v) => $v !== '')) as $sh) {
                $staged[$sh] = shipment_file_stage($sh, 'loading', $photos);
            }
        }
        $result = mark_loaded_batch($shList, $data, $photos === [] ? null : static function (PDO $pdo, string $sh) use ($staged, $login): void {
            shipment_file_commit($pdo, $sh, 'loading', $staged[$sh] ?? [], $login);
        });
        $loaded = to_str_list($result['loaded'] ?? []);
        return $result;
    } catch (BatchLoadException $e) {
        $loaded = $e->loaded;
        throw $e;
    } finally {
        foreach ($staged as $sh => $files) {
            if (!in_array((string)$sh, $loaded, true)) {
                shipment_file_discard($files);
            }
        }
    }
}

function endpoint_loading_save_batch(): void
{
    // confirms several pending, fully-scanned shipments at once with one carrier/plate/time: the same validation and
    // the same mark_loaded() as the single loading-save, looped by mark_loaded_batch() with a shared loading_event_id.
    require_post();
    require_perm('loading.confirm');
    csrf_check();
    try {
        loading_group_guard((array)($_POST['sh'] ?? [])); // 2.11.3: before any photo is copied
        $data = loading_request_data($_POST);
        $photos = loading_photos_enabled() ? shipment_file_uploads($_FILES, 'loading_photos', 'loading', LOADING_PHOTOS_MAX) : [];
        $result = loading_batch_with_photos((array)($_POST['sh'] ?? []), $data, $photos, to_str((current_user() ?? [])['login'] ?? ''));
        flash('ok', t('shipments_marked_loaded', ['n' => (string)count(to_arr($result['loaded'])), 'sh' => implode(', ', to_str_list($result['loaded'] ?? []))]));
        fn_json_exit(['ok' => true, 'loaded' => $result['loaded']]);
    } catch (BatchLoadException $e) {
        fn_json_exit(['ok' => false, 'error' => user_error_message($e, 'loading-save-batch'), 'loaded' => $e->loaded], 422);
    } catch (Throwable $e) {
        fn_json_exit(['ok' => false, 'error' => user_error_message($e, 'loading-save-batch')], 422);
    }
}

function endpoint_customers_verify_batch(): void
{
    // Admin role only (FN_ADMIN_ROLE_ONLY = the admin role and the licence's review feature, see is_admin_role_user()).
    require_post();
    require_perm(FN_ADMIN_ROLE_ONLY);
    csrf_check();
    if (!license_feature('verification')) {
        require_login();
        license_module_denied('verification');
    }
    if (!license_writable()) {
        fn_json_exit(['ok' => false, 'error' => t('license_readonly_action')], 403, false);
    } // read-only = no writes
    if (setting('customer_bulk_verify', '1') !== '1') {
        fn_json_exit(['ok' => false, 'error' => t('err_bulk_verification_disabled')], 403, false);
    }
    $dir = dirname(__DIR__, 2) . '/storage/verification';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        fn_json_exit(['ok' => false, 'error' => t('err_verification_storage')], 500);
    }
    $fp = fopen($dir . '/bulk.lock', 'c');
    if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
        fn_json_exit(['ok' => false, 'error' => t('err_verification_running')], 409);
    }
    try {
        if (customer_nominatim_pause_remaining() > 0) {
            fn_json_exit(['ok' => true, 'processed' => 0, 'done' => true, 'paused' => true]);
        }
        $after = max(0, to_int($_POST['after_id'] ?? 0));
        $limit = max(1, min(5, to_int($_POST['limit'] ?? 5)));
        $r = customer_bulk_verify_batch($limit, $after, false);
        $r['paused'] = customer_nominatim_pause_remaining() > 0;
        $r['ok'] = true;
        fn_json_exit($r);
    } catch (Throwable $e) {
        error_log('[fnControl][customer-bulk-verify] ' . $e->getMessage());
        fn_json_exit(['ok' => false, 'error' => t('err_verification_batch_failed')], 500);
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function endpoint_legacy_print_page(): void
{
    // the old preview pages now go to the single print page (bookmarks keep working).
    $p = to_str($_GET['p'] ?? '');
    require_perm('shipments.print');
    redirect(app_url('print-docs', ['sh' => to_str($_GET['sh'] ?? ''), 'only' => $p === 'print-cmr' ? 'cmr' : ($p === 'print-labels' ? 'labels' : ''), 'first' => to_str($_GET['first'] ?? ''), 'auto' => '1']));
}

function endpoint_pdf_cmr(): void
{
    require_perm('shipments.print');
    cmr_pdf(to_str($_GET['sh'] ?? ''), max(0, min(4, to_int($_GET['copy'] ?? 0))));
}

/** 2.9.0: a stored loading/delivery photo or proof-of-delivery document of a shipment (signed-in users with shipments.view) */
function endpoint_shipment_file(): void
{
    require_perm('shipments.view');
    $file = shipment_file_get(to_int($_GET['id'] ?? 0));
    if ($file === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit(t('err_file_not_found'));
    }
    shipment_file_send($file);
}

/** 2.9.0: the signature drawn by the receiver on the proof-of-delivery page */
function endpoint_pod_signature(): void
{
    require_perm('shipments.view');
    $q = db()->prepare('SELECT sh,signature_path FROM shipment_pod WHERE id=?');
    $q->execute([to_int($_GET['id'] ?? 0)]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    $path = is_array($r) ? to_str($r['signature_path']) : '';
    $file = shipment_files_dir() . '/' . $path;
    if ($path === '' || str_contains($path, '..') || !is_file($file)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit(t('err_file_not_found'));
    }
    shipment_file_send(['path' => $file, 'mime' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg']);
}

/** 2.9.0: the proof-of-delivery report of a shipment as PDF */
function endpoint_pdf_pod(): void
{
    require_perm('shipments.view');
    $s = get_shipment(to_str($_GET['sh'] ?? ''));
    if (!$s || !pod_ready()) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit(t('err_shipment_not_found'));
    }
    pod_pdf($s)->output('POD-' . to_str($s['sh']) . '.pdf');
}

/** 2.9.0: the CMRs of several shipments in one PDF (?sh=SH1,SH2,..., at most CMR_MULTI_MAX) */
/** 2.10.1 (R12): the print history is written only on the POST (CSRF-checked) of the Shipments page; a GET only shows the PDF */
function endpoint_pdf_cmr_multi(): void
{
    require_perm('shipments.print');
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if ($post) {
        csrf_check();
    }
    $shs = array_values(array_filter(array_map('trim', explode(',', to_str($post ? ($_POST['sh'] ?? '') : ($_GET['sh'] ?? '')))), static fn (string $v): bool => $v !== ''));
    $result = cmr_pdf_multi(array_slice($shs, 0, CMR_MULTI_MAX));
    if ($result === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit(t('err_cmr_multi_none'));
    }
    foreach ($post ? $result['printed'] : [] as $sh) {
        add_print_history_once($sh, 'CMR PDF prepared');
    }
    $result['pdf']->output('CMR-'.count($result['printed']).'-shipments.pdf');
}

function endpoint_pdf_labels(): void
{
    if (!license_feature('labels')) {
        require_login();
        license_module_denied('labels');
    }
    require_perm('shipments.print');
    labels_pdf(to_str($_GET['sh'] ?? ''));
}

function endpoint_calibration(): void
{
    require_perm('admin.page_setup');
    calibration_pdf();
}

function endpoint_label_test_pdf(): void
{
    if (!license_feature('labels')) {
        require_login();
        license_module_denied('labels');
    }
    require_perm('admin.page_setup');
    label_test_pdf();
}

function endpoint_download_backup(): void
{
    // a backup holds every password hash and secret, so downloading one needs the Admin role and the
    // account password again (POST + CSRF); every download is recorded in the history.
    $dlUser = require_perm('admin.database');
    require_post();
    csrf_check();
    if (($dlUser['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit(h(t('permission_denied')));
    }
    $f = basename(to_str($_POST['file'] ?? ''));
    $path = dirname(__DIR__, 2) . '/storage/backups/' . $f;
    require_once __DIR__ . '/backup_crypto.php';
    if (!preg_match(FN_BACKUP_SET_FILE_RE, $f) || !is_file($path)) { // 2.10.0: every file of a set (dump, manifest, files archive)
        http_response_code(404);
        exit(h(t('err_not_found_plain')));
    }
    $pq = db()->prepare('SELECT password_hash FROM users WHERE id=?');
    $pq->execute([to_int($dlUser['id'])]);
    if (!password_verify(to_str($_POST['confirm_password'] ?? ''), to_str($pq->fetchColumn()))) {
        flash('error', t('totp_password_incorrect'));
        redirect(app_url('update-database', ['backup' => $f]));
    }
    try {
        add_history(null, 'Backup downloaded', null, $f, null, 'Backup downloaded', 'web');
    } catch (Throwable $e) {
    }
    header('Content-Type: ' . (str_ends_with($f, '.fncb') ? 'application/octet-stream' : (str_ends_with($f, '.json') ? 'application/json' : 'application/gzip')));
    header('Content-Disposition: attachment; filename="' . $f . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

function endpoint_api_customers(): void
{
    require_perm('customers.view');
    // SEC-04: the search text is limited to 100 characters and matched literally (a typed % or _ is not a wildcard)
    $q = sql_like_contains(mb_substr(trim(to_str($_GET['q'] ?? '')), 0, 100));
    $st = db()->prepare("SELECT id,company,street,postcode_city,country,country_iso FROM customers WHERE active=1 AND (company LIKE ? ESCAPE '!' OR postcode_city LIKE ? ESCAPE '!') ORDER BY company LIMIT 20");
    $st->execute([$q, $q]);
    header('Content-Type: application/json');
    echo json_encode($st->fetchAll());
    exit;
}

function endpoint_api_customer_check(): void
{
    // 2.5.0: New CMR customer check. Match = field-by-field comparison with the saved customers (database only, fast).
    // Verify = the online address/VAT check, asked in the background while the form is filled in; the session is
    // released first so a slow map or VAT service never holds up the operator's other requests.
    $p = to_str($_GET['p'] ?? '');
    require_post();
    csrf_check();
    if (!can('shipments.create') && !can('shipments.correct') && !can('customers.edit')) {
        require_perm('shipments.create');
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $in = [];
    foreach (['company', 'street', 'postcode_city', 'country', 'vat_number'] as $f) {
        $in[$f] = mb_substr(trim(to_str($_POST[$f] ?? '')), 0, 190);
    }
    $in['country_iso'] = country_iso($in['country']);
    if ($p === 'api-customer-match') {
        echo json_encode(['ok' => true] + customer_match_report($in), JSON_UNESCAPED_UNICODE);
        exit;
    }
    session_write_close();
    if (!customer_online_verification_enabled()) {
        echo json_encode(['ok' => true, 'available' => false, 'enabled' => false]);
        exit;
    }
    if ($in['company'] === '' || $in['street'] === '' || $in['postcode_city'] === '' || $in['country'] === '') {
        echo json_encode(['ok' => true, 'available' => false, 'incomplete' => true]);
        exit;
    }
    $r = customer_verify_with_cache($in);
    echo json_encode(['ok' => true, 'enabled' => true, 'available' => !empty($r['available']), 'verified' => !empty($r['verified_at']), 'differences' => $r['differences'] ?? [], 'suggestion' => array_intersect_key((array)($r['suggestion'] ?? []), array_flip(['company', 'street', 'postcode_city', 'country'])), 'message' => to_str($r['message'] ?? '')], JSON_UNESCAPED_UNICODE);
    exit;
}
