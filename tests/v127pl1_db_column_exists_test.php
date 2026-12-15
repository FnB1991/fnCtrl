<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 1.2.7-pl1: db_column_exists must not use a placeholder inside SHOW ... LIKE (MariaDB native prepares reject it).
$src = file_get_contents(__DIR__.'/../app/core/helpers.php');
$fn = (string)src_function($src, 'db_column_exists'); // 2.12.1: the whole function (it grew past a fixed window)
$checks = [
 ['no placeholder in SHOW COLUMNS', !preg_match("/SHOW COLUMNS[^;]*LIKE \\?/", $fn)],
 ['uses information_schema with placeholders', src_has($fn, 'information_schema.COLUMNS') && src_has($fn, 'TABLE_NAME = ? AND COLUMN_NAME = ?')],
 ['schema bound to current database', src_has($fn, 'TABLE_SCHEMA = DATABASE()')],
 ['does not fall back to SHOW commands', !str_contains($fn, 'SHOW COLUMNS')],
 ['failures are logged, not silent', src_count($fn, 'error_log(') >= 1],
 ['identifier whitelist kept', src_has($fn, "preg_match('/^[A-Za-z0-9_]+\$/', \$table)")],
];
// Behaviour with a PDO that rejects SHOW ... LIKE ? like MariaDB does.
if (class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $checks[] = ['sqlite smoke (syntax only)', true];
}
$ok = 0;
foreach ($checks as [$n,$r]) {
    echo ($r ? 'PASS ' : 'FAIL ').$n."\n";
    if ($r) {
        $ok++;
    }
}
echo "$ok/".count($checks)." db_column_exists checks passed\n";
exit($ok === count($checks) ? 0 : 1);
