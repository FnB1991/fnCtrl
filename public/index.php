<?php

declare(strict_types=1);
/*
 * Front controller. Order of work for every request:
 * 1. bootstrap (configuration, session, lifetime and maintenance checks, language $T);
 * 2. unknown paths get a real 404; a sign-in waiting for its 2FA code goes back to that step;
 * 3. every POST: without a signed-in user -> sign-in (browser) or 401 JSON (fetch); then SEC-01, one central CSRF check
 *    (each handler and view still checks too);
 * 4. JSON/file endpoints (endpoints.php), then pages (routes.php: permission first, then app/views/<route>.php).
 */
// 2.8.3: the typed accessors (to_str() ...) are used below before bootstrap.php loads them
require_once dirname(__DIR__) . '/app/core/typed.php';
if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
    // 2.8.0: /api/v1/... is the integration API (public/api.php): token authentication, no session
    if (preg_match('#/api/v\d+(/|$)#', to_str(parse_url(to_str($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '')) === 1) {
        require __DIR__ . '/api.php';
        return;
    }
    require dirname(__DIR__) . '/app/core/bootstrap.php';
}
require_once dirname(__DIR__) . '/app/core/routes.php';
require_once dirname(__DIR__) . '/app/core/endpoints.php';
// the web server sends every unknown path to index.php; answer those with a real 404, not the app.
if (!fn_request_path_is_front_controller(to_str($_SERVER['REQUEST_URI'] ?? '/'), to_str($_SERVER['SCRIPT_NAME'] ?? '/index.php'))) {
    fn_send_plain_not_found(to_str($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
}
if (!empty($_SESSION['pending_2fa']) && empty($_SESSION['uid'])) {
    $pending = $_SESSION['pending_2fa'];
    if (time() - to_int(to_arr($pending)['started_at'] ?? 0) > 300) {
        unset($_SESSION['pending_2fa']);
    } else {
        redirect('login.php?step=2fa');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // D-2: no signed-in user -> sign-in page (browser) or 401 JSON (fetch); a signed-in user without a valid token -> 419
    if (current_user() === null) {
        reject_post_without_session();
    }
    csrf_check();
}
$p = to_str($_GET['p'] ?? 'dashboard');
if ($p === 'loading-scan') {
    // the camera is allowed on this page only; every other page keeps camera=() from bootstrap.
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), payment=(), usb=()', true);
}
$endpoints = fn_endpoints();
if (isset($endpoints[$p])) {
    $endpoints[$p]();
    return;
}
try {
    $guarded = fn_guarded_endpoints();
    if (isset($guarded[$p])) {
        $guarded[$p]();
        return;
    }
    $p = fn_route_aliases()[$p] ?? $p;
    if (!fn_is_page_route($p)) {
        http_response_code(404);
        $p = 'not-found';
    }
    // FNCTRL Analytics is its own licensed module -- checked in the backend before the route even
    // loads (and again, independently, inside license_perm_allowed() for reports.* permissions), so no role
    // or per-user permission override, admin included, can reach the module without the licence.
    if ($p === 'reports' && !license_feature('analytics')) {
        require_login();
        license_module_denied('analytics');
    }
    // a user who may open some General Settings tabs but not the settings page itself goes to the first one allowed
    if ($p === 'settings') {
        require_login();
        if (!can('admin.settings') && admin_settings_entry_route() !== 'settings') {
            redirect(app_url(admin_settings_entry_route()));
        }
    }
    $perm = fn_route_permission($p);
    if ($p === 'new' && isset($_GET['edit'])) {
        $perm = 'shipments.correct';
    }
    if ($perm !== null) {
        require_perm($perm);
    }
    // ARC-02: setup (app/pages), POST action (app/actions) and view (app/views), in that order and in this scope
    foreach (fn_page_files($p, to_str($_SERVER['REQUEST_METHOD'] ?? 'GET')) as $pageFile) {
        require $pageFile;
    }
} catch (Throwable $e) {
    $requestId = bin2hex(random_bytes(8));
    error_log('[fnControl][' . $requestId . '] ' . $e);
    // OBS-01: a crash of a page counts for the fnAdmin error notice like every other unexpected error
    if (function_exists('error_report_record')) {
        error_report_record($e, 'page');
    }
    http_response_code(500);
    $cssVersion = (string)(@filemtime(__DIR__ . '/assets/app.css') ?: 1);
    echo '<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="assets/app.css?v=' . rawurlencode($cssVersion) . '"><title>fnControl error</title></head><body><main><h1>fnControl</h1><div class="alert error">An unexpected error occurred. Reference: ' . h($requestId) . '</div><a class="btn" href="index.php">Back</a></main></body></html>';
}
