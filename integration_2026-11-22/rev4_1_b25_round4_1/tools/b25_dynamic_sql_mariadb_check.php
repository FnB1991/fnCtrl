<?php
declare(strict_types=1);
/**
 * B25 executor review fix — dynamic SQL on a REAL, DISPOSABLE MariaDB (out-of-tree validation script).
 * Usage (as root): php b25_dynamic_sql_mariadb_check.php /path/to/sim79
 * In its own temporary mariadbd, for three session sql_modes (server default, STRICT_TRANS_TABLES+NO_BACKSLASH_ESCAPES,
 * ANSI_QUOTES):
 *   1. string literal decoding of the splitter (sql_literal_value) equals what the server reads (SELECT 'literal');
 *   2. migration 013 split by the executor and run statement by statement (like run_pending_migrations): users.role
 *      becomes VARCHAR(40), deleted_at is added; a second run is a no-op without error (idempotency);
 *   3. every dynamic text the executor accepts in the positive cases can be PREPAREd by the server;
 *   4. the review bypasses are rejected by the executor BEFORE execution, and (INFO) the server itself would run them,
 *      which is why the executor gate is needed.
 * Prints PASS / FAIL / INFO; SKIP (never PASS) when mariadbd or pdo_mysql is missing. Exit 1 on any FAIL.
 */
$repo = rtrim($argv[1] ?? '', '/');
require $repo . '/app/core/sql_statements.php';
$failures = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
};
$mariadbd = is_executable('/usr/sbin/mariadbd') ? '/usr/sbin/mariadbd' : trim((string)shell_exec('command -v mariadbd 2>/dev/null'));
$installDb = trim((string)shell_exec('command -v mariadb-install-db 2>/dev/null'));
if ($mariadbd === '' || $installDb === '' || !extension_loaded('pdo_mysql')) {
    echo "SKIP mariadbd / mariadb-install-db / pdo_mysql not available: nothing was validated\n";
    exit(0);
}
$base = sys_get_temp_dir() . '/fnctrl-b25dyn-' . bin2hex(random_bytes(6));
$data = $base . '/data';
$sock = $base . '/mysql.sock';
$server = null;
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
try {
    mkdir($base, 0700, true);
    $user = function_exists('posix_geteuid') && posix_geteuid() === 0 ? ' --user=root' : '';
    exec(escapeshellarg($installDb) . ' --no-defaults --datadir=' . escapeshellarg($data) . $user . ' --auth-root-authentication-method=socket --skip-test-db > ' . escapeshellarg($base . '/install.log') . ' 2>&1', $o, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('mariadb-install-db failed');
    }
    $cmd = [$mariadbd, '--no-defaults', '--datadir=' . $data, '--socket=' . $sock, '--skip-networking', '--pid-file=' . $base . '/mysql.pid', '--log-error=' . $base . '/mysql.err', '--skip-log-bin'];
    if ($user !== '') {
        $cmd[] = '--user=root';
    }
    $server = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $admin = null;
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        usleep(200000);
        try {
            $admin = new PDO('mysql:unix_socket=' . $sock, 'root', '', $opts);
        } catch (Throwable) {
            $admin = null;
        }
    }
    if ($admin === null) {
        throw new RuntimeException('disposable MariaDB did not start');
    }
    echo 'INFO disposable MariaDB ' . $admin->query('SELECT VERSION()')->fetchColumn() . ' / PHP ' . PHP_VERSION . "\n";
    echo 'INFO sql_statements.php sha256 ' . hash_file('sha256', $repo . '/app/core/sql_statements.php') . "\n";
    $m013 = (string)file_get_contents($repo . '/sql/migrations/013_roles_user_admin.sql');
    $modes = ['server default' => null, 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES' => 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES' => 'ANSI_QUOTES'];
    $n = 0;
    foreach ($modes as $label => $mode) {
        $n++;
        $db = 'fnctrl_dyn_' . $n;
        $admin->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = new PDO('mysql:unix_socket=' . $sock . ';dbname=' . $db . ';charset=utf8mb4', 'root', '', $opts);
        if ($mode !== null) {
            $pdo->exec("SET SESSION sql_mode='{$mode}'");
        }
        $live = sql_session_mode($pdo);
        $flags = sql_mode_flags($live);
        echo "INFO [{$label}] session sql_mode = '{$live}'\n";

        // 1. literal decoding equals the server
        $literals = ["'a''b'", "'it\\'s'", "'x\\ny'", "'back\\\\slash'", "'p\\%q\\_r'", "'tab\\tz'", "'ctrl\\Zz'", "'unknown\\Aescape'", "'trail\\\\'", "'DEFAULT ''operator'''"];
        foreach ($literals as $raw) {
            if ($flags['no_backslash_escapes'] && str_ends_with($raw, "\\\\'")) {
                // fine in both modes: two backslashes then the quote
            }
            try {
                $server = $pdo->query('SELECT ' . $raw)->fetchColumn();
                $mine = sql_literal_value($raw, $flags['no_backslash_escapes']);
                $check("[{$label}] literal {$raw}: splitter decoding equals the server", $server === $mine, json_encode([$server, $mine]));
            } catch (PDOException $e) {
                echo "INFO [{$label}] literal {$raw} not valid for the server here: " . $e->getMessage() . "\n";
            }
        }

        // 2. migration 013 through the executor, twice
        $pdo->exec('CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, login VARCHAR(64) NOT NULL, role ENUM(\'admin\',\'operator\',\'viewer\') NOT NULL DEFAULT \'operator\', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        foreach ([1, 2] as $run) {
            $error = null;
            try {
                $statements = sql_split_statements($m013, $live, '013_roles_user_admin.sql');
                foreach ($statements as $st) {
                    $pdo->exec($st->sql);
                }
            } catch (Throwable $e) {
                $error = get_class($e) . ': ' . $e->getMessage();
            }
            $type = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role'")->fetchColumn();
            $deleted = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='deleted_at'")->fetchColumn();
            $check("[{$label}] 013 run {$run} through the executor: no error, role VARCHAR(40), deleted_at present",
                $error === null && $type === 'varchar(40)' && $deleted === 1, json_encode([$error, $type, $deleted]));
        }
        $check("[{$label}] 013 left the role default 'operator'", (string)$pdo->query("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role'")->fetchColumn() === "'operator'");

        // 3. accepted dynamic texts can be prepared by the server
        $pdo->exec('CREATE TABLE t (a INT, b INT)');
        foreach (["PREPARE s FROM 'DO 1';\nEXECUTE s;\nDEALLOCATE PREPARE s;",
            "SET @v = IF(1 = 1, 'UPDATE t SET a = 1', 'DO 1');\nPREPARE s FROM @v;\nEXECUTE s;\nDROP PREPARE s;",
            "PREPARE s FROM 'UPDATE t SET a = ? WHERE b = ?';\nSET @a = 1;\nSET @b = 2;\nEXECUTE s USING @a, @b;\nDEALLOCATE PREPARE s;"] as $k => $sql) {
            $error = null;
            try {
                foreach (sql_split_statements($sql, $live, 'case') as $st) {
                    $pdo->exec($st->sql);
                }
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
            $check("[{$label}] accepted dynamic SQL case " . ($k + 1) . ' runs on the server', $error === null, (string)$error);
        }
        // the server refuses what the executor refuses as "not exactly one statement"
        try {
            $pdo->exec("PREPARE s FROM 'DO 1; DO 2'");
            $check("[{$label}] server also refuses PREPARE of two statements", false);
        } catch (PDOException $e) {
            $check("[{$label}] server also refuses PREPARE of two statements", true);
        }

        // 4. bypasses: rejected by the executor before anything runs
        $admin->exec("CREATE USER IF NOT EXISTS 'probe'@'localhost'");
        $bypasses = [
            "PREPARE s FROM 'GRANT ALL PRIVILEGES ON *.* TO probe@localhost';\nEXECUTE s;\nDEALLOCATE PREPARE s;",
            "EXECUTE IMMEDIATE 'GRANT ALL PRIVILEGES ON *.* TO probe@localhost';",
            "SET @sql = 'GRANT ALL PRIVILEGES ON *.* TO probe@localhost';\nPREPARE s FROM @sql;\nEXECUTE s;",
        ];
        foreach ($bypasses as $k => $sql) {
            $rejected = false;
            try {
                sql_split_statements($sql, $live, 'bypass');
            } catch (MigrationSyntaxException $e) {
                $rejected = true;
            }
            $check("[{$label}] review bypass #" . ($k + 1) . ' rejected by the executor (nothing sent to the server)', $rejected);
        }
        $grants = static fn (): string => implode(' | ', $admin->query("SHOW GRANTS FOR 'probe'@'localhost'")->fetchAll(PDO::FETCH_COLUMN));
        $check("[{$label}] probe user still has no privileges", !str_contains($grants(), 'ALL PRIVILEGES'), $grants());
        if ($n === 1) {
            // shows the server WOULD run the bypass if the executor let it through (disposable server, dedicated user)
            $pdo->exec("EXECUTE IMMEDIATE 'GRANT SELECT ON {$db}.* TO probe@localhost'");
            echo "INFO the server itself executes EXECUTE IMMEDIATE 'GRANT ...' when sent directly: " . $grants() . "\n";
            $admin->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'probe'@'localhost'");
        }
    }
} catch (Throwable $e) {
    $check('disposable MariaDB run', false, $e->getMessage());
} finally {
    if (is_resource($server)) {
        @proc_terminate($server, 15);
        for ($i = 0; $i < 50 && (proc_get_status($server)['running'] ?? false); $i++) {
            usleep(100000);
        }
        @proc_terminate($server, 9);
    }
    exec('rm -rf ' . escapeshellarg($base));
}
echo 'dynamic SQL MariaDB check: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
