<?php
declare(strict_types=1);
// v1.6.1: every response (including the not-configured 503 page) must carry these two headers. Source contract.
$src = (string)file_get_contents(dirname(__DIR__) . '/app/core/bootstrap.php');
foreach (["header('X-Content-Type-Options: nosniff');", "header('Referrer-Policy: same-origin');"] as $needle) {
    if (!str_contains($src, $needle)) { throw new RuntimeException('FAIL: missing security header line: ' . $needle); }
}
// The helper closure must be the single place that sends them (both enforced and report-only branches use it).
if (substr_count($src, 'nosniff') !== 1) { throw new RuntimeException('FAIL: nosniff must be sent once, from the shared closure'); }
echo "ok v161_security_headers_contract\n";
