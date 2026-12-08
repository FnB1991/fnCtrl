<?php

declare(strict_types=1);
/*
 * health check for uptime monitors and load balancers. Answers {"status":"ok"} (HTTP 200) when the
 * configuration is present and the database answers, otherwise {"status":"unavailable"} (HTTP 503).
 * It starts no session, sets no cookie and tells nothing about the version, the server or the data.
 */
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$ok = false;
try {
    $configFile = dirname(__DIR__) . '/config.php';
    if (is_file($configFile)) {
        $GLOBALS['CONFIG'] = require $configFile;
        require_once dirname(__DIR__) . '/app/core/db.php';
        require_once dirname(__DIR__) . '/app/core/typed.php';
        $ok = (int)pdo_query(db(), 'SELECT 1')->fetchColumn() === 1;
    }
} catch (Throwable $e) {
    error_log('[fnControl][health] ' . $e->getMessage());
}
http_response_code($ok ? 200 : 503);
echo $ok ? '{"status":"ok"}' : '{"status":"unavailable"}';
