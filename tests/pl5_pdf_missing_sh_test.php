<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$child = <<<'CHILD'
function get_shipment(string $sh): ?array { return null; }
function t(string $key,array $vars=[]): string { return 'Shipment not found (translated fixture)'; }
register_shutdown_function(static function(){echo "\nHTTP_STATUS=".http_response_code();});
require __ROOT__.'/app/core/documents.php';
if (($argv[1]??'')==='cmr') cmr_pdf('MISSING-SH'); else labels_pdf('MISSING-SH');
CHILD;
$child = str_replace('__ROOT__', var_export($root, true), $child);
foreach (['cmr','labels'] as $kind) {
    $cmd = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($child).' '.escapeshellarg($kind);
    exec($cmd.' 2>&1', $lines, $status);
    $out = implode("\n", $lines);
    $lines = [];
    if ($status !== 0 || !src_has($out, 'Shipment not found (translated fixture)') || !src_has($out, 'HTTP_STATUS=404')) {
        throw new RuntimeException("{$kind} missing-SH path did not return translated HTTP 404: {$out}");
    }
    echo "PASS {$kind} PDF missing SH returns translated 404 without throwing\n";
}
