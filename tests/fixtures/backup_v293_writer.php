<?php

declare(strict_types=1);
/*
 * 2.10.0 tests: the database dump exactly as fnCtrl 2.3.0-2.9.3 wrote it (migration_backup() at 4017fb0, without
 * encryption, pruning and history), so the restore tool is tested against real format-1 dumps: tables in
 * alphabetical order without FOREIGN_KEY_CHECKS=0, generated column values included, no SET NAMES, no triggers.
 */
function backup_v293_write(PDO $pdo, string $path): void
{
    $gz = gzopen($path, 'wb9');
    if ($gz === false) {
        throw new RuntimeException('fixture: cannot write ' . $path);
    }
    try {
        $tables = pdo_query($pdo, 'SHOW FULL TABLES WHERE Table_type="BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $row) {
            $table = to_str(to_arr($row)[0] ?? '');
            $q = to_arr(pdo_query($pdo, 'SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`')->fetch(PDO::FETCH_NUM));
            gzwrite($gz, "-- Table " . $table . "\n" . to_str($q[1] ?? '') . ";\n");
            $rows = pdo_query($pdo, 'SELECT * FROM `' . str_replace('`', '``', $table) . '`');
            while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
                $r = to_arr($r);
                $cols = array_map(fn ($c) => '`' . str_replace('`', '``', (string)$c) . '`', array_keys($r));
                $vals = array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote(to_str($v)), array_values($r));
                gzwrite($gz, 'INSERT INTO `' . $table . '` (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ");\n");
            }
        }
    } finally {
        gzclose($gz);
    }
}
