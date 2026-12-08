<?php

declare(strict_types=1);
/*
 * 2.8.0: entry point of the integration API (docs/API.md). The web server sends /api/v1/... to index.php, which hands
 * the request over to this file before any session is opened. Servers without that fallback can call
 * api.php?path=/v1/... instead. No session, no cookies, no CSRF: every request carries a bearer token.
 */
const FNCONTROL_NO_SESSION = true;
require dirname(__DIR__) . '/app/core/bootstrap.php';
header('Cache-Control: no-store');
$fnApiUri = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '');
$fnApiPos = strpos($fnApiUri, '/api/v');
$fnApiPath = $fnApiPos !== false ? substr($fnApiUri, $fnApiPos + 4) : (string)($_GET['path'] ?? '');
$fnApiBody = (string)file_get_contents('php://input', false, null, 0, FN_API_MAX_BODY + 1);
api_handle(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), $fnApiPath, $fnApiBody);
