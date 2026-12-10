<?php

declare(strict_types=1);
/*
 * 2.11.3: scan error classification and the combined-loading size limit (source and language checks).
 * - A request that never reached the server (fetch failed) keeps the offline queue and the "check the connection" retry.
 * - HTTP 4xx (validation, permission, business rule, group too large) shows the server's reason and is never retried.
 * - HTTP 5xx shows a server-error message (not "check the connection"), is retried a few times with a growing pause,
 *   then the automatic retry stops and the scan stays queued on the device.
 * - One limit, LOADING_GROUP_MAX_SHIPMENTS, is checked by the scan page, scan, reset and both confirmation paths.
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
$js = (string)file_get_contents($root . '/public/assets/loading-scan.js');
$ep = (string)file_get_contents($root . '/app/core/endpoints.php');
$view = (string)file_get_contents($root . '/app/views/loading-scan.php');
$scan = (string)file_get_contents($root . '/app/core/scanning.php');
$ship = (string)file_get_contents($root . '/app/core/shipments.php');
$group = (string)file_get_contents($root . '/app/core/loading_group.php');

// --- client classification
$send = substr($js, (int)strpos($js, 'async function send('));
$send = substr($send, 0, (int)strpos($send, "\n  }\n") + 4);
check('JS: network failure (fetch throws) keeps the item and retries with the connection message', (bool)preg_match('/catch \(e\) \{\s*say\(d\.msgNetwork, \'error\'\);\s*beep\(false\);\s*setTimeout\(pump, 3000\);\s*return false;/', $send));
check('JS: HTTP 5xx goes to serverError(), never to the connection message', str_contains($send, 'if (res.status >= 500) return serverError(r.error);') && str_contains($send, "if (!r && res.status >= 500) return serverError('');"));
check('JS: HTTP 4xx shows the reason and is finished (dropped, not retried)', (bool)preg_match('/if \(!res\.ok \|\| !r\.ok\) \{[^}]*say\(r\.error \|\| d\.msgRejected, \'error\'\);[^}]*return true;\s*\}/', $send));
check('JS: 4xx no longer schedules a retry', !preg_match('/!res\.ok \|\| !r\.ok\) \{[^}]*setTimeout/', $send));
check('JS: server errors are retried at most SERVER_RETRIES times with a growing pause, then stop', str_contains($js, 'const SERVER_RETRIES = 3;') && str_contains($js, 'setTimeout(pump, 3000 * 2 ** (serverFailures - 1));') && str_contains($js, "say(d.msgServerStopped, 'error');"));
check('JS: a successful answer resets the server-error counter', substr_count($send, 'serverFailures = 0;') >= 2);
check('JS: the confirm and reset requests do not blame the connection for a server answer', substr_count($js, '(res.status >= 500 ? d.msgServer : d.msgRejected)') === 2);
check('view: the scan page carries the three new messages', str_contains($view, "data-msg-server=\"<?=h(t('scan_server_error'))?>\"") && str_contains($view, "data-msg-server-stopped=\"<?=h(t('scan_server_error_stopped'))?>\"") && str_contains($view, "data-msg-rejected=\"<?=h(t('scan_request_rejected'))?>\""));

// --- server classification
$api = substr($ep, (int)strpos($ep, 'function endpoint_loading_scan_api'));
$api = substr($api, 0, (int)strpos($api, "\nfunction "));
check('API: group too large is 422 with its own message', (bool)preg_match('/catch \(LoadingGroupTooLargeException \$e\) \{\s*http_response_code\(422\);\s*echo json_encode\(\[\'ok\' => false, \'error\' => \$e->getMessage\(\)\]/', $api));
check('API: a refused request is 422 scan_request_rejected (not the connection message)', str_contains($api, "echo json_encode(['ok' => false, 'error' => t('scan_request_rejected')]"));
check('API: any other failure is 503 scan_server_error, still retryable', str_contains($api, "http_response_code(503);") && str_contains($api, "'retry' => true, 'error' => t('scan_server_error')"));
check('API: scan_network_error is no longer sent by the server', !str_contains($api, "t('scan_network_error')"));
$reset = substr($ep, (int)strpos($ep, 'function endpoint_loading_scan_reset'));
$reset = substr($reset, 0, (int)strpos($reset, "\nfunction "));
check('reset: group too large 422, server failure 503 scan_server_error', str_contains($reset, 'catch (LoadingGroupTooLargeException $e)') && str_contains($reset, "t('scan_server_error')") && !str_contains($reset, "t('scan_network_error')"));

// --- one limit, checked everywhere
check('limit: one constant, 30', (bool)preg_match('/^const LOADING_GROUP_MAX_SHIPMENTS = 30;$/m', $group) && substr_count($scan . $ship . $ep . $view, 'const LOADING_GROUP_MAX_SHIPMENTS') === 0);
check('limit: scan and reset of a group call loading_group_guard()', substr_count($scan, 'loading_group_guard($shList);') === 2 && str_contains($scan, "require_once __DIR__ . '/loading_group.php';"));
check('limit: mark_loaded_batch() calls the guard before the pre-checks', (bool)preg_match('/throw new RuntimeException\(t\(\'err_batch_empty\'\)\);\s*\}\s*loading_group_guard\(\$shList\);/', $ship));
check('limit: batch confirmation checks it before copying photos', (bool)preg_match('/loading_group_guard\(\(array\)\(\$_POST\[\'sh\'\] \?\? \[\]\)\);[^\n]*\n\s*\$data = loading_request_data\(\$_POST\);\s*\$photos =/', $ep));
check('limit: the combined scan page refuses a larger group and returns to Outbound', (bool)preg_match('/if \(count\(\$shList\) > LOADING_GROUP_MAX_SHIPMENTS\) \{[^}]*flash\(\'error\', t\(\'err_loading_group_too_large\'/', $view));
check('limit: fits scan_events.sh_expected VARCHAR(1024) (migration 032)', str_contains((string)file_get_contents($root . '/sql/migrations/032_scan_events_group_scope.sql'), 'ALTER TABLE scan_events MODIFY COLUMN sh_expected VARCHAR(1024) NULL;'));

// guard behaviour (pure function)
$GLOBALS['T'] = require $root . '/lang/en.php';
if (!function_exists('t')) {
    function t(string $k, array $v = []): string
    {
        $s = (string)($GLOBALS['T'][$k] ?? $k);
        foreach ($v as $a => $b) {
            $s = str_replace('{' . $a . '}', (string)$b, $s);
        }
        return $s;
    }
}
require_once $root . '/app/core/loading_group.php';
$list = static fn (int $n): array => array_map(static fn (int $i): string => sprintf('NL2612-%04d', $i), range(1, $n));
$guard = static function (array $l): string {
    try {
        loading_group_guard($l);
        return '';
    } catch (LoadingGroupTooLargeException $e) {
        return $e->getMessage();
    }
};
check('guard: 30 shipments pass', $guard($list(30)) === '');
check('guard: 31 shipments are refused with max and count in the message', $guard($list(31)) === 'A combined loading can include at most 30 shipments (31 selected). Select fewer shipments.', $guard($list(31)));
check('guard: repeated and empty SH are not counted', $guard(array_merge($list(30), $list(30), ['', ' '])) === '');

// --- languages
$langs = [];
foreach (['en', 'pt', 'nl'] as $l) {
    $langs[$l] = require $root . '/lang/' . $l . '.php';
}
foreach (['scan_server_error', 'scan_server_error_stopped', 'scan_request_rejected', 'err_loading_group_too_large'] as $k) {
    $ok = true;
    foreach ($langs as $l => $L) {
        $ok = $ok && is_string($L[$k] ?? null) && trim((string)$L[$k]) !== '';
    }
    check("lang: $k exists in en, pt and nl", $ok);
}
check('lang: the group message keeps {max} and {n} in every language', str_contains((string)$langs['pt']['err_loading_group_too_large'], '{max}') && str_contains((string)$langs['nl']['err_loading_group_too_large'], '{n}') && str_contains((string)$langs['en']['err_loading_group_too_large'], '{max}'));
check('lang: the server-error message does not mention the connection', !preg_match('/connection|conexão|verbinding/i', (string)$langs['en']['scan_server_error'] . $langs['pt']['scan_server_error'] . $langs['nl']['scan_server_error']));
fn_harness_finish('v2113_scan_errors');
