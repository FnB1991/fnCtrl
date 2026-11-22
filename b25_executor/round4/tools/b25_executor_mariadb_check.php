<?php
declare(strict_types=1);
/**
 * FNCTRL integration 2026-11-22 — B25 executor on a REAL, DISPOSABLE MariaDB (out-of-tree validation script).
 *
 * Usage (as root, because mariadb-install-db uses socket auth for root):
 *   sudo php8.3 b25_executor_mariadb_check.php /path/to/sim79
 *
 * What it does, all inside a temporary directory, nothing else touched:
 *   1. starts its own mariadbd (empty datadir, 127.0.0.1 + private socket), like tests/v170_update_engine_mariadb_test.php;
 *   2. splits sql/schema.sql with app/core/sql_statements.php (the executor) using the live session sql_mode and runs it;
 *   3. checks the CURRENT product behaviour: the single-statement append-only triggers reject the IP cleanup (expected today);
 *   4. splits and runs the B25 compound-trigger FIXTURE (B25_TECHNICAL_PROPOSAL.md §4.1, the same text as
 *      tests/b25_compound_trigger_splitter_test.php part 4). This is a TEST FIXTURE ONLY: migration 023 is NOT approved
 *      and is not part of the tree;
 *   5. checks Option A on real MariaDB: forbidden UPDATEs raise SQLSTATE 45000, DELETE raises 45000, the allowed
 *      90-day IP cleanup (the two UPDATE statements of history_ip_cleanup(), copied verbatim) succeeds;
 *   6. repeats steps 2-5 with sql_mode STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES and ANSI_QUOTES.
 * Prints PASS / FAIL / INFO lines and SKIP (never PASS) when mariadbd is not available. Exit code 1 on any FAIL.
 */

$repo = rtrim($argv[1] ?? '', '/');
if ($repo === '' || !is_file($repo . '/app/core/sql_statements.php')) {
    fwrite(STDERR, "usage: php b25_executor_mariadb_check.php /path/to/sim79\n");
    exit(2);
}
require $repo . '/app/core/sql_statements.php';

$failures = 0;
$checks = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failures, &$checks): void {
    $checks++;
    if ($ok) {
        echo "PASS {$label}\n";
        return;
    }
    $failures++;
    echo "FAIL {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
};

$mariadbd = is_executable('/usr/sbin/mariadbd') ? '/usr/sbin/mariadbd' : trim((string)shell_exec('command -v mariadbd 2>/dev/null'));
$installDb = trim((string)shell_exec('command -v mariadb-install-db 2>/dev/null'));
$tmp = sys_get_temp_dir();
if ($mariadbd === '' || $installDb === '' || !extension_loaded('pdo_mysql')) {
    echo "SKIP mariadbd / mariadb-install-db / pdo_mysql not available: nothing was validated\n";
    exit(0);
}

$base = $tmp . '/fnctrl-b25db-' . bin2hex(random_bytes(6));
$data = $base . '/data';
$sock = $base . '/mysql.sock';
$port = random_int(20000, 39999);
$server = null;

$rmtree = static function (string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
};

$fixture = <<<'SQL'
CREATE OR REPLACE TRIGGER history_no_update BEFORE UPDATE ON history FOR EACH ROW
BEGIN
  IF NOT (
        NEW.id             <=> OLD.id
    AND NEW.event_id       <=> OLD.event_id
    AND NEW.ts             <=> OLD.ts
    AND NEW.user_login     <=> OLD.user_login
    AND NEW.sh             <=> OLD.sh
    AND NEW.event_type     <=> OLD.event_type
    AND NEW.previous_value <=> OLD.previous_value
    AND NEW.new_value      <=> OLD.new_value
    AND NEW.revision       <=> OLD.revision
    AND NEW.source         <=> OLD.source
    AND OLD.ts < UTC_TIMESTAMP() - INTERVAL 90 DAY
    AND (NEW.ip_address IS NULL OR NEW.ip_address <=> OLD.ip_address)
    AND (NEW.details <=> OLD.details
         OR (OLD.details LIKE '%IP=%'
             AND NEW.details <=> TRIM(REGEXP_REPLACE(OLD.details, '[;,]?[[:space:]]*IP=[0-9A-Fa-f:.]+', ''))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'history is append-only';
  END IF;
END;
SQL;

/** Same text as app/core/helpers.php history_strip_ip(). */
$stripIp = static fn (string $d): string => trim((string)preg_replace('/[;,]?\s*IP=[0-9A-Fa-f:.]+/', '', $d));

$expect45000 = static function (PDO $pdo, string $sql, array $params = []): string {
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return 'no error (rows=' . $st->rowCount() . ')';
    } catch (PDOException $e) {
        $info = $e->errorInfo ?? [];
        return (($info[0] ?? '') === '45000' && str_contains($e->getMessage(), 'history is append-only')) ? 'OK' : 'other error: ' . $e->getMessage();
    }
};

try {
    mkdir($base, 0700, true);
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
            $admin = new PDO('mysql:unix_socket=' . $sock, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        } catch (Throwable) {
            $admin = null;
        }
    }
    if ($admin === null) {
        throw new RuntimeException('disposable MariaDB did not start: ' . @file_get_contents($base . '/mysql.err'));
    }
    echo 'INFO disposable MariaDB ' . $admin->query('SELECT VERSION()')->fetchColumn() . ' / PHP ' . PHP_VERSION . "\n";
    echo 'INFO sql_statements.php sha256 ' . hash_file('sha256', $repo . '/app/core/sql_statements.php') . "\n";

    $schema = (string)file_get_contents($repo . '/sql/schema.sql');
    $modes = ['server default' => null, 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES' => 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES' => 'ANSI_QUOTES'];
    $n = 0;
    foreach ($modes as $label => $mode) {
        $n++;
        $db = 'fnctrl_b25_' . $n;
        $admin->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = new PDO('mysql:unix_socket=' . $sock . ';dbname=' . $db . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        if ($mode !== null) {
            $pdo->exec("SET SESSION sql_mode = '" . $mode . "'");
        }
        $sessionMode = sql_session_mode($pdo);
        $p = "[{$label}]";
        echo "INFO {$p} session sql_mode = {$sessionMode}\n";

        // 2. schema.sql through the executor
        try {
            $stmts = sql_split_statements($schema, $sessionMode, 'schema.sql');
            foreach ($stmts as $s) {
                $pdo->exec($s->sql);
            }
            $check("{$p} schema.sql split by the executor and executed (" . count($stmts) . ' statements)', true);
        } catch (Throwable $e) {
            $check("{$p} schema.sql split by the executor and executed", false, $e->getMessage());
            continue;
        }
        $trg = $pdo->query("SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'history' ORDER BY TRIGGER_NAME")->fetchAll(PDO::FETCH_NUM);
        $check("{$p} schema.sql created history_no_delete + history_no_update", $trg === [['history_no_delete', 'BEFORE', 'DELETE'], ['history_no_update', 'BEFORE', 'UPDATE']], json_encode($trg));

        $ins = $pdo->prepare('INSERT INTO history (event_id, ts, user_login, sh, event_type, previous_value, new_value, revision, source, details, ip_address) VALUES (?, ?, ?, ?, ?, NULL, NULL, 1, ?, ?, ?)');
        $old = gmdate('Y-m-d H:i:s', time() - 100 * 86400);
        $recent = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
        $ins->execute(['00000000-0000-0000-0000-000000000001', $old, 'op', 'SH1', 'login', 'web', 'browser=x; IP=10.0.0.1', '10.0.0.1']);
        $ins->execute(['00000000-0000-0000-0000-000000000002', $recent, 'op', 'SH2', 'login', 'web', 'browser=y; IP=10.0.0.2', '10.0.0.2']);
        $ins->execute(['00000000-0000-0000-0000-000000000003', $old, 'op', 'SH3', 'login', 'web', 'IP=2001:db8::1, browser=z', null]);
        $ins->execute(['00000000-0000-0000-0000-000000000004', $old, 'op', 'SH4', 'login', 'web', "browser=w;\tIP=10.0.0.4", null]);

        // 3. current product behaviour (no 023): the IP cleanup is rejected by the single-statement trigger
        $check("{$p} TODAY (schema triggers): ip cleanup UPDATE rejected with 45000", $expect45000($pdo, 'UPDATE history SET ip_address=NULL WHERE ip_address IS NOT NULL AND ts < UTC_TIMESTAMP() - INTERVAL 90 DAY') === 'OK');

        // 4. B25 fixture through the executor
        try {
            $f = sql_split_statements($fixture, $sessionMode, 'b25_fixture');
            $check("{$p} B25 fixture accepted by the executor as exactly 1 statement", count($f) === 1);
            $pdo->exec($f[0]->sql);
            $check("{$p} B25 fixture CREATE OR REPLACE TRIGGER executed on MariaDB", true);
        } catch (Throwable $e) {
            $check("{$p} B25 fixture split + executed", false, $e->getMessage());
            continue;
        }
        $body = (string)$pdo->query("SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'history_no_update'")->fetchColumn();
        $check("{$p} history_no_update now has the compound body", str_contains($body, 'SIGNAL SQLSTATE') && str_contains($body, 'REGEXP_REPLACE'));

        // 5. Option A
        $check("{$p} forbidden: recent row ip_address=NULL -> 45000", $expect45000($pdo, 'UPDATE history SET ip_address=NULL WHERE id=2') === 'OK');
        $check("{$p} forbidden: old row event_type change -> 45000", $expect45000($pdo, "UPDATE history SET event_type='x' WHERE id=1") === 'OK');
        $check("{$p} forbidden: old row ip_address changed to another IP -> 45000", $expect45000($pdo, "UPDATE history SET ip_address='10.9.9.9' WHERE id=1") === 'OK');
        $check("{$p} forbidden: old row details rewritten freely -> 45000", $expect45000($pdo, "UPDATE history SET details='forged' WHERE id=1") === 'OK');
        $check("{$p} forbidden: DELETE still -> 45000", $expect45000($pdo, 'DELETE FROM history WHERE id=1') === 'OK');
        $check("{$p} no-op UPDATE on a recent row also -> 45000 (fixture requires old ts)", $expect45000($pdo, 'UPDATE history SET user_login=user_login WHERE id=2') === 'OK');

        // allowed cleanup: exactly the statements of history_ip_cleanup()
        try {
            $pdo->exec('UPDATE history SET ip_address=NULL WHERE ip_address IS NOT NULL AND ts < UTC_TIMESTAMP() - INTERVAL 90 DAY');
            $check("{$p} allowed: 90-day ip_address cleanup succeeds", true);
        } catch (Throwable $e) {
            $check("{$p} allowed: 90-day ip_address cleanup succeeds", false, $e->getMessage());
        }
        $up = $pdo->prepare('UPDATE history SET details=? WHERE id=?');
        foreach ([1, 3] as $id) {
            $d = (string)$pdo->query('SELECT details FROM history WHERE id=' . $id)->fetchColumn();
            try {
                $up->execute([$stripIp($d), $id]);
                $check("{$p} allowed: details IP strip on old row {$id} succeeds (PHP history_strip_ip == SQL rule)", true);
            } catch (Throwable $e) {
                $check("{$p} allowed: details IP strip on old row {$id}", false, $e->getMessage());
            }
        }
        $d4 = (string)$pdo->query('SELECT details FROM history WHERE id=4')->fetchColumn();
        $r4 = $expect45000($pdo, 'UPDATE history SET details=? WHERE id=4', [$stripIp($d4)]);
        echo 'INFO ' . $p . ' tab before IP= (PHP \\s + trim() vs SQL [[:space:]] + TRIM()): ' . ($r4 === 'OK' ? 'REJECTED by trigger (divergence, cleanup would log an error for this row)' : 'accepted (' . $r4 . ')') . "\n";
        $rows = $pdo->query('SELECT id, ip_address, details FROM history ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $check("{$p} final rows: old IPs cleared, recent row untouched", $rows[0][1] === null && $rows[0][2] === 'browser=x' && $rows[1][1] === '10.0.0.2' && $rows[1][2] === 'browser=y; IP=10.0.0.2', json_encode($rows));
        $check("{$p} history row count unchanged (4)", (int)$pdo->query('SELECT COUNT(*) FROM history')->fetchColumn() === 4);
    }
} catch (Throwable $e) {
    $check('environment', false, $e->getMessage());
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        for ($i = 0; $i < 50 && (proc_get_status($server)['running'] ?? false); $i++) {
            usleep(100000);
        }
        proc_close($server);
    }
    $rmtree($base);
}
echo "b25 executor mariadb check: {$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
