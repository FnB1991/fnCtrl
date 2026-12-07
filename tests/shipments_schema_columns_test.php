<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$schema = (string)file_get_contents($root.'/sql/schema.sql');
$shipments = (string)file_get_contents($root.'/app/core/shipments.php');
$migrations = glob($root.'/sql/migrations/*.sql') ?: [];
$columns = [];
if (preg_match('/CREATE TABLE IF NOT EXISTS shipments\\s*\\((.*?)\\)\\s*ENGINE=/is', $schema, $m)) {
    if (preg_match_all('/\\b([a-z][a-z0-9_]*)\\s+(?:INT|BIGINT|TINYINT|SMALLINT|VARCHAR|CHAR|DECIMAL|ENUM|DATE|DATETIME|TEXT|MEDIUMTEXT|TIMESTAMP|BOOLEAN)\\b/i', $m[1], $matches)) {
        foreach ($matches[1] as $c) {
            $columns[strtolower($c)] = true;
        }
    }
}
foreach ($migrations as $file) {
    $sql = (string)file_get_contents($file);
    if (preg_match_all('/ALTER\\s+TABLE\\s+`?shipments`?\\s+ADD\\s+COLUMN\\s+(?:IF\\s+NOT\\s+EXISTS\\s+)?`?([a-z][a-z0-9_]*)`?/i', $sql, $matches)) {
        foreach ($matches[1] as $c) {
            $columns[strtolower($c)] = true;
        }
    }
}
$used = [];
if (preg_match_all('/INSERT\s+INTO\s+shipments\s*\(([^)]*)\)/i', $shipments, $matches)) {
    foreach ($matches[1] as $list) {
        if (src_has($list, '$columns')) {
            continue;
        }foreach (explode(',', $list) as $c) {
            $used[] = strtolower(trim($c, " \t\n\r\0\x0B`"));
        }
    }
}
if (preg_match("/\$columns='([^']+)'/", $shipments, $dynamicColumns)) {
    foreach (explode(',', $dynamicColumns[1]) as $c) {
        $used[] = strtolower(trim($c));
    }
}
if (preg_match_all('/UPDATE\s+shipments\s+SET\s+(.*?)\s+WHERE/is', $shipments, $matches)) {
    foreach ($matches[1] as $list) {
        foreach (explode(',', $list) as $assignment) {
            if (preg_match('/^\s*`?([a-z][a-z0-9_]*)`?\s*=/i', $assignment, $c)) {
                $used[] = strtolower($c[1]);
            }
        }
    }
}
$missing = array_values(array_unique(array_filter($used, static fn ($c) => $c !== '' && !isset($columns[$c]))));
echo $missing ? "FAIL missing shipment columns: ".implode(', ', $missing)."\n" : "PASS every INSERT/UPDATE shipments column exists in schema + migrations\n";
exit($missing ? 1 : 0);
