<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__).'/app/core/bootstrap.php';
if (setting('customer_bulk_verify', '1') !== '1') {
    fwrite(STDERR, "Bulk verification is disabled in Settings.\n");
    exit(2);
}
$limit = 200;
$dry = false;
$after = null;
foreach (array_slice((array)($_SERVER['argv'] ?? []), 1) as $arg) { // PHP 8.5: $argv is not guaranteed in every scope
    if (preg_match('/^--limit=(\d+)$/', to_str($arg), $m)) {
        $limit = max(1, min(1000, (int)$m[1]));
    } elseif (preg_match('/^--after=(\d+)$/', to_str($arg), $m)) {
        $after = (int)$m[1];
    } elseif ($arg === '--dry-run') {
        $dry = true;
    } elseif ($arg === '--help') {
        echo "Usage: php bin/fncontrol-verify-customers.php [--limit=200] [--after=ID] [--dry-run]\n";
        exit(0);
    }
}
// applying results writes data -> needs the verification module and a writable licence
if (!$dry && (!license_feature('verification') || !license_writable())) {
    fwrite(STDERR, "Not available with the current licence (module or read-only).\n");
    exit(2);
}
$dir = dirname(__DIR__).'/storage/verification';
if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
    throw new RuntimeException('Cannot create verification storage');
}
$fp = fopen($dir.'/bulk.lock', 'c');
if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another verification process is running.\n");
    exit(3);
}
try {
    $total = ['processed' => 0,'verified' => 0,'review' => 0,'failed' => 0];
    $cursor = $after;
    do {
        if (customer_nominatim_pause_remaining() > 0) {
            echo "Paused by Nominatim rate limit.\n";
            break;
        }
        $r = customer_bulk_verify_batch(min(50, $limit - $total['processed']), to_int_or_null($cursor), $dry);
        foreach (['processed','verified','review','failed'] as $k) {
            $total[$k] += to_int($r[$k]);
        }
        $cursor = $r['last_id'] ?: $cursor;
        printf("Processed %d; verified %d; review %d; failed %d\n", $total['processed'], $total['verified'], $total['review'], $total['failed']);
        if ($r['processed'] === 0 || $r['done'] || $total['processed'] >= $limit) {
            break;
        }
    } while (true);
    if (!$dry) {
        add_history(null, 'Customer bulk verification', null, $total, null, 'bulk OSM verification; applied', 'auto');
    }
    echo json_encode($total, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n";
} finally {
    flock($fp, LOCK_UN);
    fclose($fp);
}
