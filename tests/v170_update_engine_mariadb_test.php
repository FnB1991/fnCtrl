<?php

declare(strict_types=1);

/*
 * UE-2026-11 — Update Engine against a REAL, DISPOSABLE MariaDB server (development only).
 *
 * The test starts its own mariadbd with an empty data directory in the system temporary directory, listening only on
 * 127.0.0.1 with a random port, creates the database fnctrl_ue_test_<random>, and stops and deletes everything at the
 * end. Nothing else is touched. Without mariadbd / mariadb-install-db on this machine it prints SKIP (never PASS).
 *
 * The REAL db.php, sql_statements.php, migrations.php (run_pending_migrations, migration_backup) and
 * system_updates.php are copied byte for byte into a disposable installation with SYNTHETIC migrations:
 * - success: package 1.6.1 with migration 002 (ALTER + UPDATE) is applied; the real dump is verified, then restored
 *   into a second database and compared row by row with the state before the update (manual restore is possible);
 * - Revert (with acknowledgement) restores the files only: the column added by 002 stays (evidence that database
 *   migrations are NOT rolled back);
 * - migration failure: migration 002 creates a table, then fails on its 2nd statement. The created table stays and
 *   002 is not recorded (evidence that a migration file is NOT atomic); run state migration_failed, maintenance on,
 *   exit refused while 002 is pending; a fix-forward package 1.6.2 replaces 002 with an idempotent version, runs it
 *   and resolves the state.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
$tmp = realpath(sys_get_temp_dir());
$failures = 0;
$checks = 0;
$check = static function (string $s, string $label, bool $ok, string $detail = '') use (&$failures, &$checks): void {
    $checks++;
    if ($ok) {
        echo "PASS [{$s}] {$label}\n";
        return;
    }
    $failures++;
    echo "FAIL [{$s}] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
};

$mariadbd = is_executable('/usr/sbin/mariadbd') ? '/usr/sbin/mariadbd' : trim((string)shell_exec('command -v mariadbd 2>/dev/null'));
$installDb = trim((string)shell_exec('command -v mariadb-install-db 2>/dev/null'));
if ($mariadbd === '' || $installDb === '' || !extension_loaded('pdo_mysql') || $tmp === false) {
    echo "SKIP mariadbd / mariadb-install-db / pdo_mysql not available: real-database scenarios not run\n";
    echo "update engine mariadb: 0 checks, 1 skipped, 0 failed\n";
    exit(0);
}

$base = $tmp . '/fnctrl-uedb-' . bin2hex(random_bytes(6));
$root = $base . '/root';
$data = $base . '/mysql-data';
$sock = $base . '/mysql.sock';
$port = random_int(20000, 39999);
$dbName = 'fnctrl_ue_test_' . bin2hex(random_bytes(4));
$server = null;

function uedb_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function uedb_package(string $dir, string $version, string $requires, array $files): void
{
    @mkdir($dir, 0755, true);
    $zip = new ZipArchive();
    $zip->open($dir . '/package.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $list = [];
    foreach ($files as $rel => $content) {
        $zip->addFromString($rel, $content);
        $list[] = ['path' => $rel, 'sha256' => hash('sha256', $content)];
    }
    $zip->close();
    file_put_contents($dir . '/manifest.json', json_encode(['app' => 'fnControl', 'version' => $version, 'requires' => $requires, 'files' => $list, 'delete' => [], 'migrations' => []]));
}

try {
    mkdir($base, 0755, true);
    $user = function_exists('posix_geteuid') && posix_geteuid() === 0 ? ' --user=root' : '';
    exec(escapeshellarg($installDb) . ' --no-defaults --datadir=' . escapeshellarg($data) . $user . ' --auth-root-authentication-method=socket --skip-test-db > ' . escapeshellarg($base . '/install.log') . ' 2>&1', $o, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('mariadb-install-db failed: ' . file_get_contents($base . '/install.log'));
    }
    $cmd = [$mariadbd, '--no-defaults', '--datadir=' . $data, '--socket=' . $sock, '--port=' . $port, '--bind-address=127.0.0.1', '--pid-file=' . $base . '/mysql.pid', '--log-error=' . $base . '/mysql.err', '--skip-log-bin'];
    if ($user !== '') {
        $cmd[] = '--user=root';
    }
    $server = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $admin = null;
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        usleep(200000);
        try {
            $admin = new PDO('mysql:unix_socket=' . $sock, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (Throwable) {
            $admin = null;
        }
    }
    if ($admin === null) {
        throw new RuntimeException('disposable MariaDB did not start: ' . @file_get_contents($base . '/mysql.err'));
    }
    $version = (string)$admin->query('SELECT VERSION()')->fetchColumn();
    echo "INFO disposable MariaDB {$version} on 127.0.0.1:{$port}, database {$dbName} (production uses MariaDB 11.8)\n";
    $admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4");
    $admin->exec("CREATE DATABASE `{$dbName}_restore` CHARACTER SET utf8mb4");
    $admin->exec("CREATE USER 'fnct'@'127.0.0.1' IDENTIFIED BY 'fnct-test-only'");
    $admin->exec("GRANT ALL ON `{$dbName}`.* TO 'fnct'@'127.0.0.1'");
    file_put_contents($base . '/db.json', json_encode(['host' => '127.0.0.1', 'port' => $port, 'name' => $dbName, 'user' => 'fnct', 'pass' => 'fnct-test-only', 'charset' => 'utf8mb4']));

    // ---- disposable installation with synthetic migrations
    foreach (['app/core', 'sql/migrations', 'storage/updates/history', 'storage/backups', 'pkg'] as $d) {
        mkdir($root . '/' . $d, 0755, true);
    }
    foreach (['db.php', 'sql_statements.php', 'migrations.php', 'system_updates.php'] as $f) {
        copy($repo . '/app/core/' . $f, $root . '/app/core/' . $f);
        $check('setup', "copied {$f} is byte-identical", hash_file('sha256', $repo . '/app/core/' . $f) === hash_file('sha256', $root . '/app/core/' . $f));
    }
    copy(__DIR__ . '/fixtures/update_engine_mariadb_scenario.php', $base . '/scenario.php');
    file_put_contents($root . '/VERSION', "1.6.0\n");
    file_put_contents($root . '/app/code.php', 'code 1.6.0');
    $hash = password_hash('Admin12345', PASSWORD_DEFAULT);
    file_put_contents($root . '/sql/migrations/001_base.sql', "CREATE TABLE users (id INT PRIMARY KEY, password_hash VARCHAR(255) NOT NULL) ENGINE=InnoDB;\nINSERT INTO users VALUES (1, '{$hash}');\nCREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(40) NOT NULL) ENGINE=InnoDB;\nINSERT INTO items VALUES (1,'pallet'),(2,'carton'),(3,'O''Brien \\\\ test');\n");
    $run = static function (string $op, string $pkg = '') use ($base, $root): array {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($base . '/scenario.php') . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($op) . ($pkg !== '' ? ' ' . escapeshellarg($pkg) : '');
        $out = [];
        exec('timeout 120 ' . $cmd . ' 2>&1', $out, $rc);
        $r = json_decode((string)end($out), true);
        return is_array($r) ? $r : ['exception' => ['class' => 'ChildError', 'message' => implode("\n", $out)], 'value' => null];
    };
    $pdo = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $dbName, 'fnct', 'fnct-test-only', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r = $run('migrate');
    $check('setup', 'initial migration 001 applied with the real run_pending_migrations()', $r['exception'] === null && $r['value'] === ['001_base.sql'], json_encode($r));
    $itemsBefore = $pdo->query('SELECT id,name FROM items ORDER BY id')->fetchAll(PDO::FETCH_NUM);

    // ---- A. success with a real migration and a real dump
    $s = 'real_success';
    uedb_package($root . '/pkg/a', '1.6.1', '1.6.0', [
        'app/code.php' => 'code 1.6.1',
        'sql/migrations/002_items_unit.sql' => "ALTER TABLE items ADD COLUMN unit VARCHAR(10) NOT NULL DEFAULT 'pc';\nUPDATE items SET unit='box' WHERE id=2;\n",
        'VERSION' => "1.6.1\n",
    ]);
    $r = $run('apply', $root . '/pkg/a');
    $check($s, 'update 1.6.0 → 1.6.1 applied', $r['exception'] === null, json_encode($r['exception']));
    $cols = $pdo->query('SHOW COLUMNS FROM items')->fetchAll(PDO::FETCH_COLUMN);
    $check($s, 'migration 002 ran on MariaDB (column unit exists, row 2 = box) and is recorded', in_array('unit', $cols, true) && $pdo->query('SELECT unit FROM items WHERE id=2')->fetchColumn() === 'box' && (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='002_items_unit.sql'")->fetchColumn() === 1);
    $check($s, 'VERSION 1.6.1, run state cleared, maintenance off', trim((string)file_get_contents($root . '/VERSION')) === '1.6.1' && !file_exists($root . '/storage/updates/run-state.json') && !file_exists($root . '/storage/updates/maintenance.flag'));
    $dumps = glob($root . '/storage/backups/cmr-before-migrations-*.sql.gz') ?: [];
    $check($s, 'one real dump written by migration_backup()', count($dumps) === 1);
    $bk = (glob($root . '/storage/updates/backup/1.6.1-*', GLOB_ONLYDIR) ?: [''])[0];
    $check($s, 'DATABASE_BACKUP.txt records the verified dump hash', $dumps !== [] && str_contains((string)@file_get_contents($bk . '/DATABASE_BACKUP.txt'), 'sha256 ' . hash_file('sha256', $dumps[0])));
    // restore the dump into a second database and compare with the state before the update
    $restore = new PDO('mysql:unix_socket=' . $sock . ';dbname=' . $dbName . '_restore', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sql = gzdecode((string)file_get_contents($dumps[0]));
    $restored = true;
    try {
        // the dump is "-- Table x" lines + one statement per line ending in ";\n" (synthetic data has no ";\n" in values)
        foreach (explode(";\n", (string)preg_replace('/^-- Table .*$/m', '', (string)$sql)) as $stmt) {
            if (trim($stmt) !== '') {
                $restore->exec($stmt);
            }
        }
    } catch (Throwable $e) {
        $restored = false;
        echo "INFO restore error: " . $e->getMessage() . "\n";
    }
    $itemsRestored = $restored ? $restore->query('SELECT id,name FROM items ORDER BY id')->fetchAll(PDO::FETCH_NUM) : [];
    $restoredCols = $restored ? $restore->query('SHOW COLUMNS FROM items')->fetchAll(PDO::FETCH_COLUMN) : [];
    $check($s, 'the dump restores into a fresh database: items identical to before the update, without the new column', $restored && $itemsRestored === $itemsBefore && !in_array('unit', $restoredCols, true), json_encode($itemsRestored));

    // ---- B. Revert restores files only; the schema stays migrated
    $s = 'real_revert';
    $r = $run('revert_ack');
    $check($s, 'Revert (acknowledged) succeeded', $r['exception'] === null, json_encode($r['exception']));
    $check($s, 'files back to 1.6.0 (VERSION, app/code.php, migration file removed)', trim((string)file_get_contents($root . '/VERSION')) === '1.6.0' && file_get_contents($root . '/app/code.php') === 'code 1.6.0' && !file_exists($root . '/sql/migrations/002_items_unit.sql'));
    $cols = $pdo->query('SHOW COLUMNS FROM items')->fetchAll(PDO::FETCH_COLUMN);
    $check($s, 'EVIDENCE: the database is NOT reverted (column unit and the 002 record remain)', in_array('unit', $cols, true) && (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='002_items_unit.sql'")->fetchColumn() === 1);

    // reset the database to the pre-update schema for the failure scenario (disposable database)
    $pdo->exec('ALTER TABLE items DROP COLUMN unit');
    $pdo->exec("DELETE FROM schema_migrations WHERE version='002_items_unit.sql'");

    // ---- C. migration failure in the middle of a file
    $s = 'real_migration_failure';
    uedb_package($root . '/pkg/c', '1.6.1', '1.6.0', [
        'app/code.php' => 'code 1.6.1',
        'sql/migrations/002_items_unit.sql' => "CREATE TABLE audit_marks (id INT PRIMARY KEY) ENGINE=InnoDB;\nALTER TABLE table_that_does_not_exist ADD COLUMN x INT;\n",
        'VERSION' => "1.6.1\n",
    ]);
    $r = $run('apply', $root . '/pkg/c');
    $check($s, 'UpdateMigrationFailure reported (never success)', ($r['exception']['class'] ?? '') === 'UpdateMigrationFailure', json_encode($r['exception']));
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $check($s, 'EVIDENCE: not atomic — the 1st statement (CREATE TABLE audit_marks) stays, 002 is not recorded', in_array('audit_marks', $tables, true) && (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='002_items_unit.sql'")->fetchColumn() === 0);
    $state = json_decode((string)@file_get_contents($root . '/storage/updates/run-state.json'), true);
    $check($s, 'run state migration_failed, maintenance on, files of 1.6.1 stay', ($state['phase'] ?? '') === 'migration_failed' && is_file($root . '/storage/updates/maintenance.flag') && file_get_contents($root . '/app/code.php') === 'code 1.6.1');
    $r = $run('exit');
    $check($s, 'maintenance exit refused: 1 migration pending (real schema_migrations)', ($r['exception']['message'] ?? '') === 'err_maint_migrations_pending{"count":"1"}', json_encode($r['exception']));
    $r = $run('revert_ack');
    $check($s, 'Revert refused after the migration failure', $r['exception'] !== null && file_get_contents($root . '/app/code.php') === 'code 1.6.1', json_encode($r['exception']));

    // ---- D. fix-forward package replaces 002 with an idempotent version
    $s = 'real_fix_forward';
    uedb_package($root . '/pkg/d', '1.6.2', '1.6.1', [
        'app/code.php' => 'code 1.6.2',
        'sql/migrations/002_items_unit.sql' => "CREATE TABLE IF NOT EXISTS audit_marks (id INT PRIMARY KEY) ENGINE=InnoDB;\nALTER TABLE items ADD COLUMN IF NOT EXISTS unit VARCHAR(10) NOT NULL DEFAULT 'pc';\n",
        'VERSION' => "1.6.2\n",
    ]);
    $r = $run('apply', $root . '/pkg/d');
    $check($s, 'fix-forward 1.6.1 → 1.6.2 applied after the failure', $r['exception'] === null, json_encode($r['exception']));
    $check($s, 'corrected 002 ran and is recorded; run state cleared; maintenance off', (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version='002_items_unit.sql'")->fetchColumn() === 1
        && in_array('unit', $pdo->query('SHOW COLUMNS FROM items')->fetchAll(PDO::FETCH_COLUMN), true) && !file_exists($root . '/storage/updates/run-state.json') && !file_exists($root . '/storage/updates/maintenance.flag'));
    $hist = array_reverse(array_column((array)json_decode((string)file_get_contents($root . '/storage/updates/history/updates.json'), true), 'status'));
    $check($s, 'history keeps every attempt in order', $hist === ['started', 'applied', 'rolled back', 'started', 'migration_failed', 'started', 'applied'], implode(',', $hist));
} catch (Throwable $e) {
    $check('internal', 'test ran without an internal error', false, $e->getMessage());
} finally {
    if (is_resource($server)) {
        $pid = (int)@file_get_contents($base . '/mysql.pid');
        if ($pid > 0 && function_exists('posix_kill')) {
            posix_kill($pid, 15);
            for ($i = 0; $i < 50 && @posix_kill($pid, 0); $i++) {
                usleep(200000);
            }
        }
        proc_terminate($server, 9);
        proc_close($server);
    }
    uedb_rmtree($base);
}
echo "update engine mariadb: {$checks} checks, 0 skipped, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
