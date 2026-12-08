<?php

declare(strict_types=1);

/**
 * Set up by app/pages/update-database.php (shared request setup, same scope):
 * @var string $backup
 * @var string $migrationErrorFile
 */

// ARC-02: POST handling for the 'update-database' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/update-database.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/update-database.php in the same scope.
csrf_check();
try {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'backup') {
        $backup = migration_backup();
        flash('ok', t('database_backup_created', ['file' => $backup]));
    } elseif ($action === 'migrate') {
        if (($_POST['confirm'] ?? '') !== 'yes' || ($_POST['understand'] ?? '') !== '1') {
            throw new RuntimeException(t('err_confirm_migration'));
        }$backup = migration_backup();
        $ran = run_pending_migrations();
        if (is_file($migrationErrorFile)) {
            @unlink($migrationErrorFile);
        }flash('ok', t('database_migrations_done', ['backup' => $backup,'migrations' => $ran ? implode(', ', $ran) : t('none_pending')]));
    }redirect(app_url('update-database', $backup !== '' ? ['backup' => $backup] : []));
} catch (Throwable $e) {
    $error = $e->getMessage();
    if (($_POST['action'] ?? '') === 'migrate') {
        $dir = dirname($migrationErrorFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }@file_put_contents($migrationErrorFile, json_encode(['at' => date('c'),'message' => $error], JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}
