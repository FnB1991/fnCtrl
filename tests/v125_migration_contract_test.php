<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$sql = (string)file_get_contents($root.'/sql/migrations/019_shipment_recorded_by.sql');
$assert = static function (bool $ok, string $message): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$message."\n";
    if (!$ok) {
        exit(1);
    }
};
$assert(!preg_match('/\bSELECT\b/i', $sql), 'migration 019 contains no SELECT');
$assert(src_count(strtoupper($sql), 'ADD COLUMN IF NOT EXISTS') === 2, 'both recorded-by columns use idempotent ADD COLUMN IF NOT EXISTS');
$assert((bool)preg_match('/UPDATE\s+customers\s+SET\s+company\s*=\s*REGEXP_REPLACE\(REGEXP_REPLACE\(company,/i', $sql), 'customer company UPDATE uses the specified nested REGEXP_REPLACE expression');
$assert((bool)preg_match('/WHERE\s+company\s+REGEXP\s+/i', $sql), 'customer company UPDATE has a WHERE guard');
$assert(src_count(trim($sql), ';') === 3, 'migration has exactly three executable statements');
