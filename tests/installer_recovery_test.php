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
    $db = 'fnctrl_test_inst_' . bin2hex(random_bytes(4));
    $admin = new PDO($base, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    // temporary copy of the repository, without git data and without any storage or config
    $copy = sys_get_temp_dir() . '/fn-inst-' . bin2hex(random_bytes(4));
    mkdir($copy, 0700);
    exec('cp -a ' . escapeshellarg($root . '/.') . ' ' . escapeshellarg($copy) . ' 2>&1', $cpOut, $cpCode);
    foreach (['.git', 'storage', 'config.php'] as $p) { $t = $copy . '/' . $p; if (is_dir($t) && !is_link($t)) exec('rm -rf ' . escapeshellarg($t)); elseif (file_exists($t) || is_link($t)) @unlink($t); }
    mkdir($copy . '/storage', 0700);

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

    try {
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
        $admin->exec("CREATE DATABASE `$partialDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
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
        $admin->exec("DROP DATABASE `$partialDb`");
    } finally {
        $admin->exec("DROP DATABASE IF EXISTS `$db`");
        exec('rm -rf ' . escapeshellarg($copy));
    }
    check('integration: temporary database dropped', (int)$admin->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$db'")->fetchColumn() === 0);
}

echo $fail === 0 ? "ALL OK\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
