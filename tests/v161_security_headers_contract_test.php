<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.6.1: every response (including the not-configured 503 page) must carry these two headers. Source contract.
$src = (string)file_get_contents(dirname(__DIR__) . '/app/core/bootstrap.php');
foreach (["header('X-Content-Type-Options: nosniff');", "header('Referrer-Policy: same-origin');"] as $needle) {
    if (!src_has($src, $needle)) {
        throw new RuntimeException('FAIL: missing security header line: ' . $needle);
    }
}
// The helper closure must be the single place that sends them (both enforced and report-only branches use it).
if (src_count($src, 'nosniff') !== 1) {
    throw new RuntimeException('FAIL: nosniff must be sent once, from the shared closure');
}

// A-10: PHP-level HSTS is a defense-in-depth layer behind the web server's own header (nginx-example.conf), so it
// must only fire for a request that itself arrived over HTTPS -- never unconditionally, or an HTTP-only install
// would get pinned to HTTPS by a lying header.
if (!src_has($src, "header('Strict-Transport-Security: max-age=31536000');")) {
    throw new RuntimeException('FAIL: missing PHP-level Strict-Transport-Security header line');
}
if (!preg_match('/\$https\s*=.*HTTPS.*\bif\s*\(\s*\$https\s*!==\s*\'\'\s*&&\s*strtolower\(\$https\)\s*!==\s*\'off\'\s*\)\s*\{\s*header\(\'Strict-Transport-Security/s', $src)) {
    throw new RuntimeException('FAIL: Strict-Transport-Security must be guarded by a check that the request itself arrived over HTTPS ($_SERVER[\'HTTPS\'])');
}
echo "ok v161_security_headers_contract\n";
