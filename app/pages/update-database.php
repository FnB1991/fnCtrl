<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/update-database.php) and the page (app/views/update-database.php)
$u = require_perm('admin.database');
/** @return array<mixed> */
function migration_diagnosis_snapshot(): array
{
    $pdo = db();
    $tables = pdo_query($pdo, 'SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $details = [];
    foreach ($tables as $table) {
        $safe = str_replace('`', '``', (string)$table);
        $details[(string)$table] = pdo_query($pdo, 'SHOW COLUMNS FROM `'.$safe.'`')->fetchAll(PDO::FETCH_COLUMN);
    } $applied = [];
    if (in_array('schema_migrations', $tables, true)) {
        $applied = pdo_query($pdo, 'SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    }return ['tables' => $details,'applied' => $applied,'captured_at' => date('Y-m-d H:i:s')];
}
$error = '';
$backup = (string)($_GET['backup'] ?? '');
$migrationErrorFile = dirname(__DIR__, 2).'/storage/migrations/last-error.json';
try {
    $current = migration_diagnosis_snapshot();
    $done = $current['applied'];
    $pending = [];
    foreach (migration_files() as $f) {
        if (!in_array(basename($f), $done, true)) {
            $pending[] = basename($f);
        }
    }if ($pending && is_file($migrationErrorFile)) {
        $lastError = json_decode((string)file_get_contents($migrationErrorFile), true);
        $error = (string)($lastError['message'] ?? '');
    } elseif (!$pending && is_file($migrationErrorFile)) {
        @unlink($migrationErrorFile);
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
    $current = ['tables' => [],'applied' => [],'captured_at' => date('Y-m-d H:i:s')];
    $pending = [];
}
