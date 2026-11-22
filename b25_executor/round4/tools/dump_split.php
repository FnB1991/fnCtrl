<?php
declare(strict_types=1);
// usage: php dump_split.php <path to sql_statements.php> <project root>  -> JSON of every statement of 001-022 + schema.sql
require $argv[1];
$root = $argv[2];
$files = glob($root . '/sql/migrations/*.sql') ?: [];
sort($files);
$files[] = $root . '/sql/schema.sql';
$out = [];
foreach ($files as $f) {
    foreach (['', 'NO_BACKSLASH_ESCAPES', 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'ANSI', 'PIPES_AS_CONCAT'] as $mode) {
        try {
            $st = array_map(static fn (MigrationStatement $s): array => [$s->sql, $s->index, $s->line, $s->sha256], sql_split_statements((string)file_get_contents($f), $mode, basename($f)));
        } catch (MigrationSyntaxException $e) {
            $st = 'EXCEPTION: ' . $e->getMessage();
        }
        $out[basename($f) . ' [' . $mode . ']'] = $st;
    }
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
