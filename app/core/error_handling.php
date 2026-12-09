<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/* A-04 (production readiness): a database outage, or any other uncaught error, must end in a plain
 * "temporarily unavailable" response — never a PHP stack trace, a file path, or a blank fatal-error
 * page. Most routes and views call db() directly with no try/catch of their own, by design (see the
 * scan-api route in public/index.php for the one place that already did this per-route); this file is
 * the single safety net for everything else. It is required by bootstrap.php before anything touches
 * the database, so it also covers a connection failure during bootstrap itself, and by auth.php for
 * the A-05 fail-closed session check (see enforce_session_registration()). Full detail always goes to
 * the PHP error log (bootstrap.php turns log_errors on); it never reaches the response unless
 * app.debug is explicitly on in config.php, matching the existing display_errors toggle there. */

require_once __DIR__ . '/error_report.php';

if (!function_exists('fn_unavailable_response')) {
    function fn_unavailable_response(Throwable $e, string $context): void
    {
        error_log('[fnControl][' . $context . '] ' . get_class($e) . ': ' . $e->getMessage());
        // counted for the error notice in the author's fnAdmin panel (sent with the licence check)
        if (function_exists('error_report_record')) {
            error_report_record($e, $context);
        }
        if (!headers_sent()) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            http_response_code(503);
            header('Retry-After: 15');
        }
        $debug = !empty(config_value('app', 'debug') ?? false);
        $accept = to_str($_SERVER['HTTP_ACCEPT'] ?? '');
        $xhr = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || str_contains($accept, 'application/json');
        $lang = to_str($_SESSION['lang'] ?? 'en');
        $messages = [
            'en' => 'fnCtrl is temporarily unavailable. Please try again in a moment.',
            'pt' => 'O fnCtrl está temporariamente indisponível. Tente novamente em instantes.',
            'nl' => 'fnCtrl is tijdelijk niet beschikbaar. Probeer het straks opnieuw.',
        ];
        $message = $messages[$lang] ?? $messages['en'];
        if ($debug) {
            $message .= ' [' . get_class($e) . ': ' . $e->getMessage() . ']';
        }
        if ($xhr) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $message]);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $message;
        }
    }
}
if (!function_exists('fn_install_global_error_handlers')) {
    function fn_install_global_error_handlers(): void
    {
        set_exception_handler(static function (Throwable $e): void {
            fn_unavailable_response($e, 'uncaught');
        });
        register_shutdown_function(static function (): void {
            $err = error_get_last();
            if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                fn_unavailable_response(new ErrorException($err['message'], 0, $err['type'], $err['file'], $err['line']), 'fatal');
            }
        });
    }
}
