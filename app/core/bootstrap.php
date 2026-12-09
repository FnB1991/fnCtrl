<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/* production mode by default. PHP errors go to the server log, never into the page (stack traces and paths
   would leak to the browser). config.php 'app' => ['debug' => true] turns the display back on for diagnosis only. */
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/* A-04: a database outage (or any other uncaught error) must end in a plain "temporarily unavailable"
 * response, never a stack trace or PHP's own blank fatal-error page. See error_handling.php for the
 * handler itself; it is loaded first, before anything below touches the database. */
require_once __DIR__ . '/error_handling.php';
/* no page takes an array query parameter; one (?q[]=x) is dropped here instead of
 * raising "Array to string conversion" warnings in every view that reads it as text. */
foreach ($_GET as $fnGetKey => $fnGetValue) {
    if (!is_scalar($fnGetValue)) {
        unset($_GET[$fnGetKey]);
    }
}
unset($fnGetKey, $fnGetValue);
fn_install_global_error_handlers();

$GLOBALS['CSP_NONCE'] = base64_encode(random_bytes(16));
if (!function_exists('csp_nonce')) {
    function csp_nonce(): string
    {
        return to_str($GLOBALS['CSP_NONCE'] ?? '');
    }
}
// F-14: every inline style="..." attribute in the app was converted to a CSS class or (for the one genuinely
// data-driven case, the CMR label preview) a nonced <style> block, so style-src no longer needs 'unsafe-inline'.
$cspPolicy = "default-src 'self'; script-src 'self'; style-src 'self' 'nonce-" . $GLOBALS['CSP_NONCE'] . "'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";
$sendSecurityHeaders = static function (bool $enforce) use ($cspPolicy): void {
    if ($enforce) {
        header('Content-Security-Policy: ' . $cspPolicy);
    } else {
        header("Content-Security-Policy: frame-ancestors 'self'");
        header('Content-Security-Policy-Report-Only: ' . $cspPolicy);
    }
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-XSS-Protection: 0');
    // stop browsers from sniffing a response into another content type (uploaded logos, PDFs, JSON), and do not
    // leak full document URLs (which carry shipment numbers) to other sites. Strict-Transport-Security is set by the
    // web server (see release/production/nginx-example.conf) because only the HTTPS vhost may send it.
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    // A-10: HSTS is normally set by the web server (release/production/nginx-example.conf), since only the
    // HTTPS vhost may send it -- sending it over a plain HTTP connection would be a lie the browser then
    // enforces. This is a defense-in-depth second layer for when the vhost config drifts or is misapplied:
    // PHP only adds the header when the request itself arrived over HTTPS ($_SERVER['HTTPS'], which the
    // example nginx config explicitly passes through via fastcgi_param HTTPS on). An HTTP-only install
    // (local dev, a misconfigured vhost) is therefore never told to pin to HTTPS by this line.
    $https = to_str($_SERVER['HTTPS'] ?? '');
    if ($https !== '' && strtolower($https) !== 'off') {
        header('Strict-Transport-Security: max-age=31536000');
    }
};
$ROOT = dirname(__DIR__, 2);
$configFile = $ROOT . '/config.php';
// 2.10.1: a command-line tool (cron) gets exit code 3 and the reason on stderr, so cron monitoring sees it
if (!is_file($configFile) && PHP_SAPI === 'cli') {
    fwrite(STDERR, 'error: ' . $configFile . " not found; fnCtrl is not installed or config.php is missing (exit 3)\n");
    exit(3);
}
if (!is_file($configFile)) {
    // An unconfigured installation must still receive the strict policy.
    $sendSecurityHeaders(true);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    // no session or language file yet, so the browser's preferred language picks the text
    $accept = strtolower(substr(to_str($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'en'), 0, 2));
    exit(['pt' => 'O fnCtrl não está configurado. Fale com o administrador do sistema.', 'nl' => 'fnCtrl is niet geconfigureerd. Neem contact op met de systeembeheerder.'][$accept] ?? 'fnCtrl is not configured. Contact the system administrator.');
}
$bootConfig = to_arr(require $configFile);
$GLOBALS['CONFIG'] = $bootConfig;
if (!empty(to_arr($bootConfig['app'] ?? null)['debug'])) {
    ini_set('display_errors', '1');
}
$enforce = (bool)($bootConfig['csp_enforce'] ?? true);
unset($bootConfig);
$sendSecurityHeaders($enforce);
/* the installation's own time zone (config app.timezone), Amsterdam when missing or invalid */
$tz = to_str(config_value('app', 'timezone') ?? 'Europe/Amsterdam');
date_default_timezone_set(in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Europe/Amsterdam');
ini_set('session.use_strict_mode', '1');
session_name('__Host-fnc');
// Keep PHP's garbage collector from deleting sessions before the app's own limits.
require_once __DIR__.'/db.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/locks.php';
require_once __DIR__.'/auth.php';
// RX-02 / DUP-08: the same limits as session_limits(); reading them loads the settings once for the whole request
$idleSeconds = 3600;
$absoluteSeconds = 43200;
try {
    [$idleSeconds, $absoluteSeconds] = session_limits();
} catch (Throwable $e) {
}
ini_set('session.gc_maxlifetime', (string)max($idleSeconds, $absoluteSeconds));
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime' => 0,'path' => '/','secure' => true,'httponly' => true,'samesite' => 'Lax']);
// 2.8.0: the integration API (public/api.php) authenticates every request by token and never opens a session
if (session_status() !== PHP_SESSION_ACTIVE && !defined('FNCONTROL_NO_SESSION')) {
    session_start();
}
require_once __DIR__.'/db.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/history_text.php';
require_once __DIR__.'/references.php';
require_once __DIR__.'/customer_verification.php';
require_once __DIR__.'/customer_quality.php';
require_once __DIR__.'/license.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/totp.php';
require_once __DIR__.'/pdf.php';
require_once __DIR__.'/shipments.php';
require_once __DIR__.'/shipment_templates.php';
require_once __DIR__.'/shipment_files.php';
require_once __DIR__.'/pod.php';
require_once __DIR__.'/render.php';
require_once __DIR__.'/documents.php';
require_once __DIR__.'/scanning.php';
require_once __DIR__.'/reports.php';
require_once __DIR__.'/migrations.php';
require_once __DIR__.'/system_updates.php';
require_once __DIR__.'/update_online.php';
require_once __DIR__.'/mailer.php';
require_once __DIR__.'/password_links.php';
require_once __DIR__.'/api.php';

$T = require dirname(__DIR__, 2) . '/lang/' . current_lang() . '.php';
if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['uid'])) {
    enforce_session_lifetime();
}
if (!defined('FNCONTROL_NO_SESSION')) {
    enforce_maintenance_access();
}


// Create a stable QR signing secret once; never rotate an existing value.
try {
    $secret = setting('app_secret', '');
    if (strlen($secret) < 32) {
        $configured = to_str(config_value('app', 'app_secret') ?? '');
        $secret = strlen($configured) >= 32 ? $configured : bin2hex(random_bytes(32));
        save_setting('app_secret', $secret);
    } $GLOBALS['CONFIG'] = array_replace_recursive(to_arr($GLOBALS['CONFIG']), ['app' => ['app_secret' => $secret]]);
} catch (Throwable $e) { /* Database setup/update screen reports connection or migration errors. */
}

// Session lifetime and revocation are enforced before route dispatch above.
