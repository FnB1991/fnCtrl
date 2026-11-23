<?php
declare(strict_types=1);
// Installer recovery (2026-11-23): MariaDB server check, partial-install detection, refusal of a configured site,
// and the clean / partial / repeated install flows of bin/fncontrol-install.php.
//
// Part 1 is pure (always runs). Part 2 needs a disposable MariaDB test server:
//   FN_TEST_MARIADB_DSN="mysql:host=127.0.0.1;port=3306;charset=utf8mb4" FN_TEST_MARIADB_USER=... FN_TEST_MARIADB_PASS=...
// Part 2 runs the CLI in a temporary copy of the repository, so no config.php is written into the working tree, and
// it refuses to run as root (the installer does the same). It creates and drops only fnctrl_test_inst_* databases.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) { $fail++; if ($detail !== '') echo "     detalhe: $detail\n"; } }

require_once $root . '/app/core/install.php';

// ---- 1. MariaDB server check ----
check('MariaDB 11.8 (tested target) is accepted', install_mariadb_error('11.8.2-MariaDB-0ubuntu0.24.04.1') === null);
check('MariaDB 10.6 (minimum) is accepted', install_mariadb_error('10.6.18-MariaDB') === null);
check('MariaDB 10.5 is refused as too old', install_mariadb_error('10.5.25-MariaDB') === 'install_err_db_version');
check('MariaDB 10.11 is accepted', install_mariadb_error('10.11.6-MariaDB') === null);
check('MySQL 8.0 is refused as another vendor', install_mariadb_error('8.0.36') === 'install_err_db_vendor');
check('an empty version string is refused', install_mariadb_error('') === 'install_err_db_vendor');
check('an unreadable MariaDB version is refused', install_mariadb_error('MariaDB') === 'install_err_db_version');

// ---- 1b. partial install detection ----
check('no tables and no config is a clean database', !install_is_partial([], false));
check('tables without config.php are partial', install_is_partial(['users', 'shipments'], false));
check('tables with config.php are not partial (already configured)', !install_is_partial(['users'], true));
check('config.php without tables is not partial', !install_is_partial([], true));

// ---- 1c. messages exist in all three languages and keep their placeholders ----
$T = ['en' => require $root . '/lang/en.php', 'pt' => require $root . '/lang/pt.php', 'nl' => require $root . '/lang/nl.php'];
foreach (['install_err_db_partial' => ['{db}', '{count}'], 'install_err_db_vendor' => ['{version}'], 'install_err_db_version' => ['{version}'], 'install_check_db_version' => ['{version}']] as $key => $placeholders) {
    foreach ($T as $lang => $strings) {
        $text = (string)($strings[$key] ?? '');
        $ok = $text !== '';
        foreach ($placeholders as $p) $ok = $ok && str_contains($text, $p);
        check("$lang: $key has its placeholders", $ok);
    }
}

// ---- 1d. the CLI refuses a configured site before any database work ----
$cli = (string)file_get_contents($root . '/bin/fncontrol-install.php');
$configPos = strpos($cli, "install_err_config_exists'");
$dbPos = strpos($cli, 'install_existing_tables(db())');
check('CLI checks config.php before it touches the database', $configPos !== false && $dbPos !== false && $configPos < $dbPos);
// Licence is decoupled from installation on purpose: the 3-day trial starts at the first licence check after install,
// and no licence file or key is written by the installer. A change here must be a decision, so this test flags it.
$installSources = (string)file_get_contents($root . '/app/core/install.php') . $cli;
check('installer does not call licence functions or write licence settings', !preg_match('/license_|license_trial_started/', $installSources));

// ---- 2. integration: clean, partial and repeated install (needs the disposable MariaDB test server) ----

/**
 * Entries never copied into the temporary repository. Any depth: VCS and assistant data, environment files and key
 * material. Root only: runtime storage and the site configuration (config.sample.php is kept).
 */
function inst_test_is_excluded(string $name, bool $atRoot): bool {
    if (in_array($name, ['.git', '.claude', '.env'], true) || str_starts_with($name, '.env.')) return true;
    $lower = strtolower($name);
    foreach (['.pem', '.key', '.p12', '.pfx'] as $ext) if (str_ends_with($lower, $ext)) return true;
    return $atRoot && in_array($name, ['storage', 'config.php', 'config.local.php'], true);
}

/**
 * Copies the tree under $src into $dst, which the caller has already created and checked; only subdirectories are
 * created here. Symbolic links are never followed or copied. Excluded entries, symbolic links and special files
 * (sockets, FIFOs, devices) are counted separately; an excluded entry is counted only as excluded, even when it is a link.
 * @param array{excluded:int,links:int,special:int} $stats
 */
function inst_test_copy_tree(string $src, string $dst, array &$stats, bool $atRoot = true): void {
    if (is_link($src) || !is_dir($src)) throw new RuntimeException("copy source is not a directory: $src");
    if (is_link($dst) || !is_dir($dst)) throw new RuntimeException("copy target is not a directory: $dst");
    $entries = scandir($src);
    if ($entries === false) throw new RuntimeException("cannot list $src");
    foreach ($entries as $name) {
        if ($name === '.' || $name === '..') continue;
        if (inst_test_is_excluded($name, $atRoot)) { $stats['excluded']++; continue; }
        $from = $src . '/' . $name;
        $to = $dst . '/' . $name;
        if (is_link($from)) { $stats['links']++; continue; }
        if (is_dir($from)) {
            if (!mkdir($to, 0700) || !is_dir($to)) throw new RuntimeException("cannot create directory $to");
            inst_test_copy_tree($from, $to, $stats, false);
        } elseif (is_file($from)) {
            if (!copy($from, $to)) throw new RuntimeException("cannot copy $from");
            if (!chmod($to, fileperms($from) & 0777)) throw new RuntimeException("cannot set permissions on $to");
        } else {
            $stats['special']++;
        }
    }
}

/** Removes a temporary tree without following symbolic links. Returns true only when nothing is left. */
function inst_test_remove_tree(string $path): bool {
    if (is_link($path) || is_file($path)) return @unlink($path) || (!file_exists($path) && !is_link($path));
    if (!is_dir($path)) return !file_exists($path);
    $entries = scandir($path);
    if ($entries === false) return false;
    $ok = true;
    foreach ($entries as $name) {
        if ($name === '.' || $name === '..') continue;
        $ok = inst_test_remove_tree($path . '/' . $name) && $ok;
    }
    $removed = @rmdir($path);
    return $removed && $ok && !file_exists($path);
}

/** The only database names this test may create or drop. */
function inst_test_db_name_ok(string $name): bool {
    return preg_match('/^fnctrl_test_inst_[0-9a-f]{8}$/', $name) === 1;
}

$dsn = (string)getenv('FN_TEST_MARIADB_DSN');
if ($dsn === '') {
    echo "SKIP installer integration (FN_TEST_MARIADB_DSN not set; run on the disposable test server)\n";
} elseif (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    echo "SKIP installer integration (running as root; the installer refuses root by design)\n";
} else {
    $user = (string)getenv('FN_TEST_MARIADB_USER');
    $pass = (string)getenv('FN_TEST_MARIADB_PASS');
    $base = rtrim($dsn, ';');
    preg_match('/host=([^;]+)/', $base, $hm); preg_match('/port=(\d+)/', $base, $pm);
    $host = $hm[1] ?? '127.0.0.1'; $port = $pm[1] ?? '3306';
    $admin = new PDO($base, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    // Every database is registered right after CREATE DATABASE succeeds. $dbRegistry holds the ones still to drop;
    // $dbCreated keeps every name for the final check.
    $dbRegistry = []; $dbCreated = [];
    $createDb = static function (string $name) use ($admin, &$dbRegistry, &$dbCreated): void {
        if (!inst_test_db_name_ok($name)) throw new LogicException('refusing to create ' . $name);
        $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $dbRegistry[$name] = true; $dbCreated[] = $name;
    };
    $copy = null;
    $partialPdo = null;
    $cleanupFailures = 0;

    try {
        $db = 'fnctrl_test_inst_' . bin2hex(random_bytes(4));
        $createDb($db);

        // temporary copy of the repository, without git data, secrets, storage or config. The root is created and
        // checked here; inst_test_copy_tree() creates only the subdirectories.
        $tmpBase = realpath(sys_get_temp_dir());
        if ($tmpBase === false || !is_dir($tmpBase)) throw new RuntimeException('temporary directory unavailable');
        $copyRoot = $tmpBase . '/fn-inst-' . bin2hex(random_bytes(4));
        if (!mkdir($copyRoot, 0700)) throw new RuntimeException("cannot create $copyRoot");
        $copy = $copyRoot; // set before the checks below, so the finally block removes it even if a check fails
        if (is_link($copyRoot) || !is_dir($copyRoot) || realpath($copyRoot) !== $copyRoot) throw new RuntimeException("$copyRoot is not a real directory");

        $stats = ['excluded' => 0, 'links' => 0, 'special' => 0];
        inst_test_copy_tree($root, $copy, $stats);
        echo "INFO temporary copy: {$stats['excluded']} excluded, {$stats['links']} symbolic links skipped, {$stats['special']} special files skipped\n";

        if (!mkdir($copy . '/storage', 0700) || !is_dir($copy . '/storage')) throw new RuntimeException('cannot create storage/ in the copy');
        $storageEntries = scandir($copy . '/storage');
        check('copy: storage/ exists and is empty', $storageEntries !== false && array_values(array_diff($storageEntries, ['.', '..'])) === []);
        check('copy: no .git', !file_exists($copy . '/.git') && !is_link($copy . '/.git'));
        check('copy: no config.php', !file_exists($copy . '/config.php') && !is_link($copy . '/config.php'));
        check('copy: no original storage data (no secrets/ or updates/ in storage/)', !file_exists($copy . '/storage/secrets') && !file_exists($copy . '/storage/updates'));
        check('copy: config.sample.php kept', is_file($copy . '/config.sample.php'));
        check('copy: installer present', is_file($copy . '/bin/fncontrol-install.php'));

        // runs the CLI against one database; the password travels only in the environment, never in argv
        $run = static function (string $dbName) use ($copy, $host, $port, $user, $pass): array {
            $cmd = ['php', $copy . '/bin/fncontrol-install.php', '--yes', '--lang=en', '--db-host=' . $host, '--db-port=' . $port,
                '--db-name=' . $dbName, '--db-user=' . $user, '--base-url=http://127.0.0.1', '--timezone=Europe/Amsterdam',
                '--admin-login=testadmin', '--admin-name=Test Admin'];
            $escaped = implode(' ', array_map('escapeshellarg', $cmd));
            $proc = proc_open($escaped, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['FNCONTROL_DB_PASS' => $pass, 'PATH' => (string)getenv('PATH')]);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            return [proc_close($proc), $stdout . $stderr];
        };

        // A. clean install
        [$codeA, $outA] = $run($db);
        check('A clean install exits 0', $codeA === 0, substr($outA, -400));
        $configCopy = $copy . '/config.php';
        check('A clean install writes config.php in the copy', is_file($configCopy));
        check('A config.php never contains the database password', $pass === '' || (is_file($configCopy) && !str_contains((string)file_get_contents($configCopy), $pass)));
        check('A working tree has no config.php (nothing written to the repository)', !file_exists($root . '/config.php'));

        // B. repeated install over a configured site is refused before database work
        [$codeB, $outB] = $run($db);
        check('B repeated install exits 1', $codeB === 1, substr($outB, -300));
        check('B repeated install says the site is already installed', str_contains($outB, 'config.php already exists'));

        // C. partial install: tables exist, no config.php
        $partialDb = 'fnctrl_test_inst_' . bin2hex(random_bytes(4));
        $createDb($partialDb);
        $partialPdo = new PDO($base . ';dbname=' . $partialDb, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $partialPdo->exec('CREATE TABLE interrupted_probe (id INT PRIMARY KEY)');
        unlink($configCopy);
        [$codeC, $outC] = $run($partialDb);
        check('C partial install exits 1', $codeC === 1, substr($outC, -300));
        check('C partial install explains the leftover tables', str_contains($outC, 'already has 1 table') && str_contains($outC, 'config.php'));
        check('C partial install drops nothing (probe table kept)', (int)$partialPdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$partialDb' AND table_name = 'interrupted_probe'")->fetchColumn() === 1);
        // D. recovery: the operator empties the interrupted database by hand, then the installer runs to the end
        $partialPdo->exec("DROP TABLE interrupted_probe");
        [$codeD, $outD] = $run($partialDb);
        check("D after manual cleanup the installer completes (exit 0)", $codeD === 0, substr($outD, -300));
        check("D recovery writes config.php in the copy", is_file($configCopy));
    } catch (Throwable $e) {
        check('installer integration ran without an unexpected error', false, $e->getMessage());
    } finally {
        $partialPdo = null; // close the connection to the partial database before it is dropped
        // databases and the temporary copy are cleaned independently: a failure in one never skips the other
        foreach (array_keys($dbRegistry) as $name) {
            try {
                if (!inst_test_db_name_ok($name)) throw new LogicException('refusing to drop ' . $name);
                $admin->exec("DROP DATABASE IF EXISTS `$name`");
                unset($dbRegistry[$name]);
            } catch (Throwable $e) {
                $cleanupFailures++;
                echo "FAIL cleanup of database $name: " . $e->getMessage() . "\n";
            }
        }
        if ($copy !== null) {
            try {
                if (!preg_match('#/fn-inst-[0-9a-f]{8}$#', $copy)) throw new LogicException('refusing to remove ' . $copy);
                if (!inst_test_remove_tree($copy)) throw new RuntimeException('entries left behind');
            } catch (Throwable $e) {
                $cleanupFailures++;
                echo "FAIL cleanup of temporary copy $copy: " . $e->getMessage() . "\n";
            }
        }
    }
    $fail += $cleanupFailures;

    $leftDbs = [];
    try {
        $exists = $admin->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
        foreach ($dbCreated as $name) { $exists->execute([$name]); if ((int)$exists->fetchColumn() !== 0) $leftDbs[] = $name; }
        check('integration: every temporary database was dropped (' . count($dbCreated) . ' created)', $leftDbs === [], implode(', ', $leftDbs));
    } catch (Throwable $e) {
        check('integration: every temporary database was dropped', false, $e->getMessage());
    }
    check('integration: temporary copy removed', $copy === null || (!file_exists($copy) && !is_link($copy)));
}

echo $fail === 0 ? "ALL OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
