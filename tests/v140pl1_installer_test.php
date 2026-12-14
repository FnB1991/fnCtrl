<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.0-pl1: installer recipe (app/core/install.php) and command (bin/fncontrol-install.php).
// Part 1: pure functions (checks, validation, temporary password, config.php, SQL splitting, atomic config write).
// Part 2: install_run() order and refusals against a recording fake database (no MariaDB here; the real run is done
//         on the server in a throwaway folder and database, see the release notes).
// Part 3: the command refuses the password as an option and running as root; all texts exist in en/pt/nl.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
$T = require $root . '/lang/en.php';
function t(string $k, array $v = []): string
{
    global $T;
    $s = (string)($T[$k] ?? $k);
    foreach ($v as $a => $b) {
        $s = str_replace('{' . $a . '}', (string)$b, $s);
    } return $s;
}

// ---- stubs for the application functions install_run() calls (recorded in order) ----
$GLOBALS['LOG'] = [];
$GLOBALS['SETTINGS'] = [];
function rec(string $s): void
{
    $GLOBALS['LOG'][] = $s;
}
function migration_table_ready(): void
{
    rec('migration_table_ready');
}
function import_cmr_fields(): void
{
    rec('import_cmr_fields');
}
function run_pending_migrations(): array
{
    rec('run_pending_migrations');
    return ['010_drop_legacy_uq_crn.sql', '022_carrier_address.sql'];
}
function migration_files(): array
{
    return glob(dirname(__DIR__) . '/sql/migrations/*.sql') ?: [];
}
function save_setting(string $k, string $v): void
{
    rec("setting:$k=$v");
    $GLOBALS['SETTINGS'][$k] = $v;
}
function add_history(?string $sh, string $type, mixed $b = null, mixed $a = null, ?int $r = null, string $d = '', string $src = 'web'): string
{
    rec("history:$type");
    return 'x';
}
function totp_encryption_key(): string
{
    rec('totp_key');
    return str_repeat('k', 32);
}
function save_shipment(array $d, ?string $e = null): string
{
    rec('shipment:' . ($d['company'] ?? '') . ':' . ($d['sh_mode'] ?? '') . ':uid=' . ($_SESSION['uid'] ?? 'none'));
    return 'NL-M0001';
}
final class FakeStmt extends PDOStatement
{
    public function __construct(private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        rec('stmt:' . preg_replace('/\s+/', ' ', substr($this->sql, 0, 60)) . ' ' . json_encode($params));
        if (str_starts_with($this->sql, 'INSERT INTO users')) {
            $GLOBALS['ADMIN'] = $params;
        } return true;
    }
}
final class FakePdo extends PDO
{
    public array $tables = [];
    public function __construct()
    {
    }
    public function exec(string $statement): int|false
    {
        rec('exec:' . substr(preg_replace('/\s+/', ' ', $statement), 0, 40));
        return 0;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FakeStmt($query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query === 'SHOW TABLES') {
            $s = new class ($this->tables) extends PDOStatement {
                public function __construct(private array $t)
                {
                } public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                {
                    return $this->t;
                }
            };
            return $s;
        }
        // v1.6.1 (1C.3b): the installer reads the session sql_mode before splitting/executing any SQL
        if ($query === 'SELECT @@SESSION.sql_mode') {
            rec('sql_mode');
            return new class () extends PDOStatement {
                public function __construct()
                {
                } public function fetchColumn(int $column = 0): mixed
                {
                    return 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
                }
            };
        }
        throw new RuntimeException('unexpected query ' . $query);
    }
    public function lastInsertId(?string $name = null): string|false
    {
        return '1';
    }
}
$GLOBALS['FAKE'] = new FakePdo();
function db(): PDO
{
    return $GLOBALS['FAKE'];
}
$_SESSION = [];
require $root . '/app/core/install.php';

// ---- Part 1: pure functions ----
$tmp = sys_get_temp_dir() . '/fninst_' . bin2hex(random_bytes(4));
mkdir($tmp, 0755);
mkdir($tmp . '/sql', 0755);
copy($root . '/sql/schema.sql', $tmp . '/sql/schema.sql');
mkdir($tmp . '/sql/migrations', 0755);
foreach (glob($root . '/sql/migrations/*.sql') ?: [] as $f) {
    copy($f, $tmp . '/sql/migrations/' . basename($f));
}
$allExt = array_fill_keys(FN_INSTALL_EXTENSIONS, true);
check('preflight passes on a clean folder', install_preflight_ok(install_preflight($tmp, '8.5.0', $allExt)));
check('preflight refuses old PHP', !install_preflight_ok(install_preflight($tmp, '8.2.9', $allExt)));
$noSodium = $allExt;
$noSodium['sodium'] = false;
check('preflight refuses a missing extension (sodium)', !install_preflight_ok(install_preflight($tmp, '8.5.0', $noSodium)));
file_put_contents($tmp . '/config.php', '<?php return [];');
check('preflight refuses when config.php exists', !install_preflight_ok(install_preflight($tmp, '8.5.0', $allExt)));
unlink($tmp . '/config.php');
symlink($tmp . '/does-not-exist.php', $tmp . '/config.php');
check('preflight refuses a dangling config.php symlink', !install_preflight_ok(install_preflight($tmp, '8.5.0', $allExt)));
$refusedLink = false;
try {
    install_write_config($tmp, '<?php return [];');
} catch (RuntimeException $e) {
    $refusedLink = true;
}
check('config.php symlink (even dangling) never replaced', $refusedLink && is_link($tmp . '/config.php') && !file_exists($tmp . '/does-not-exist.php'));
unlink($tmp . '/config.php');

$good = ['db_host' => '127.0.0.1', 'db_port' => '3306', 'db_name' => 'fn_test', 'db_user' => 'fn_user', 'base_url' => 'https://teste.example.com',
    'timezone' => 'Europe/Amsterdam', 'lang' => 'pt', 'admin_login' => 'felipe.b', 'admin_name' => 'Felipe', 'admin_email' => 'felipe@example.com'];
check('valid answers accepted', install_validate($good) === []);
check('http:// address refused', in_array('install_err_base_url', install_validate(['base_url' => 'http://x.com'] + $good), true));
check('database name with quote refused', in_array('install_err_db_name', install_validate(['db_name' => "x'; DROP"] + $good), true));
check('uppercase/space admin login refused', in_array('install_err_admin_login', install_validate(['admin_login' => 'Felipe B'] + $good), true));
check('unknown time zone refused', in_array('install_err_timezone', install_validate(['timezone' => 'Mars/Base'] + $good), true));
check('bad e-mail refused', in_array('install_err_admin_email', install_validate(['admin_email' => 'x@'] + $good), true));
check('2.13.0: empty e-mail refused (needed for the registration)', in_array('install_err_admin_email', install_validate(['admin_email' => ''] + $good), true));

$pw = install_temporary_password();
check('temporary password: 16 chars, upper+lower+digit, no look-alikes', strlen($pw) === 16 && preg_match('/[a-z]/', $pw) && preg_match('/[A-Z]/', $pw) && preg_match('/\d/', $pw) && !preg_match('/[0O1lI]/', $pw));
check('temporary passwords differ', install_temporary_password() !== install_temporary_password());

$cfg = install_config_php($good, "pa'ss\\word", str_repeat('a', 64));
file_put_contents($tmp . '/cfgtest.php', $cfg);
$loaded = require $tmp . '/cfgtest.php';
check('config.php round-trips (quotes in password kept, https base_url, timezone)', $loaded['db']['pass'] === "pa'ss\\word" && $loaded['app']['base_url'] === 'https://teste.example.com' && $loaded['app']['timezone'] === 'Europe/Amsterdam' && $loaded['db']['name'] === 'fn_test' && $loaded['csp_enforce'] === true);
unlink($tmp . '/cfgtest.php');

$st = install_sql_statements((string)src_file($root . '/sql/schema.sql'));
check('schema.sql splits into statements, none empty or comment-only', count($st) >= 15 && !array_filter($st, static fn ($s) => trim($s) === '' || str_starts_with(ltrim($s), '--')));
check('schema.sql statements include users and settings tables', (bool)array_filter($st, static fn ($s) => src_has($s, 'CREATE TABLE IF NOT EXISTS users')) && (bool)array_filter($st, static fn ($s) => src_has($s, 'CREATE TABLE IF NOT EXISTS settings')));

install_write_config($tmp, "<?php return ['x'=>1];\n");
check('config.php written with mode 0640', is_file($tmp . '/config.php') && (fileperms($tmp . '/config.php') & 0777) === 0640);
$refused = false;
try {
    install_write_config($tmp, '<?php return [];');
} catch (RuntimeException $e) {
    $refused = true;
}
check('config.php never overwritten', $refused && (require $tmp . '/config.php') === ['x' => 1]);
check('no temporary config file left behind', glob($tmp . '/.config.php.*') === []);
unlink($tmp . '/config.php');

// race: 8 processes create config.php at the same moment -> exactly one wins and nobody replaces it
$race = $tmp . '/race';
mkdir($race, 0755);
$script = $tmp . '/race.php';
file_put_contents($script, '<?php function t($k,$v=[]){return $k;} require ' . var_export($root . '/app/core/install.php', true) . '; usleep(200000 - (int)(microtime(true)*1e6) % 200000); try { install_write_config($argv[1], "<?php return [\'w\'=>" . (int)$argv[2] . "];\n"); echo "OK"; } catch (Throwable $e) { echo "REFUSED"; }');
$procs = [];
for ($i = 1; $i <= 8; $i++) {
    $procs[$i] = popen(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($race) . ' ' . $i, 'r');
}
$res = [];
foreach ($procs as $i => $ph) {
    $res[$i] = trim((string)stream_get_contents($ph));
    pclose($ph);
}
$winners = array_keys(array_filter($res, static fn ($r) => $r === 'OK'));
$final = require $race . '/config.php';
check('concurrent writers: exactly one config.php written, never replaced (' . implode(',', $res) . ')', count($winners) === 1 && ($final['w'] ?? 0) === $winners[0] && glob($race . '/.config.php.*') === []);
check('no in-place fallback: without hard links the installer refuses instead of publishing a partial config.php', !str_contains((string)src_file($root . '/app/core/install.php'), 'fopen($path') && src_has((string)src_file($root . '/app/core/install.php'), "throw new RuntimeException(t('install_err_config_link'));"));
check('config.php written without rename() (rename silently replaces on Linux)', !preg_match('/\brename\s*\(/', preg_replace('#/\*.*?\*/#s', '', (string)src_file($root . '/app/core/install.php'))) && src_has((string)src_file($root . '/app/core/install.php'), '@link($tmp, $path)'));

$created = install_prepare_storage($tmp);
check('storage folders created, secrets 0700, others 0750', count($created) === count(FN_INSTALL_STORAGE) && (fileperms($tmp . '/storage/secrets') & 0777) === 0700 && (fileperms($tmp . '/storage/uploads') & 0777) === 0750);

// ---- Part 2: install_run order and refusals ----
$GLOBALS['FAKE']->tables = ['users'];
$refused = false;
try {
    install_run($tmp, $good, static fn ($k) => null);
} catch (RuntimeException $e) {
    $refused = src_has($e->getMessage(), 'not empty');
}
check('install_run refuses a database with tables, before doing anything', $refused && !array_filter($GLOBALS['LOG'], static fn ($l) => str_starts_with($l, 'exec:')));

$GLOBALS['FAKE']->tables = [];
$GLOBALS['LOG'] = [];
$steps = [];
$r = install_run($tmp, $good, static function ($k) use (&$steps) {
    $steps[] = $k;
}, false);
$L = $GLOBALS['LOG'];
$pos = static function (string $prefix) use ($L): int {
    foreach ($L as $i => $l) {
        if (str_starts_with($l, $prefix)) {
            return $i;
        }
    } return -1;
};
check(
    'order: tables -> CMR positions -> 009 data -> 001..009 recorded -> migrations -> settings -> admin -> 2FA key -> history',
    $pos('exec:CREATE TABLE IF NOT EXISTS users') >= 0
    && $pos('exec:CREATE TABLE') < $pos('import_cmr_fields')
    && $pos('import_cmr_fields') < $pos('exec:INSERT IGNORE INTO cmr_fields')
    && $pos('exec:INSERT IGNORE INTO cmr_fields') < $pos('exec:UPDATE cmr_fields')
    && $pos('exec:UPDATE cmr_fields') < $pos('migration_table_ready')
    && $pos('migration_table_ready') < $pos('stmt:INSERT IGNORE INTO schema_migrations')
    && $pos('stmt:INSERT IGNORE INTO schema_migrations') < $pos('run_pending_migrations')
    && $pos('run_pending_migrations') < $pos('setting:setup_wizard_pending=1')
    && $pos('setting:setup_wizard_pending=1') < $pos('stmt:INSERT INTO users')
    && $pos('stmt:INSERT INTO users') < $pos('totp_key')
    && $pos('totp_key') < $pos('history:Installed')
);
check('1C.3b: the session sql_mode is read before any SQL is executed', $pos('sql_mode') >= 0 && $pos('sql_mode') < $pos('exec:'));
$marked = array_values(array_filter($L, static fn ($l) => str_starts_with($l, 'stmt:INSERT IGNORE INTO schema_migrations')));
check('exactly the migrations 001..009 are recorded as part of schema.sql', count($marked) === count(glob($root . '/sql/migrations/00[1-9]_*.sql')) && !array_filter($marked, static fn ($l) => src_has($l, '"010_')));
$admin = $GLOBALS['ADMIN'] ?? [];
check('admin created with the chosen login, name and language', ($admin[0] ?? '') === 'felipe.b' && ($admin[1] ?? '') === 'Felipe' && ($admin[4] ?? '') === 'pt');
check('2.4.0: a generated temporary password must always be changed at first sign-in', ($admin[3] ?? null) === 1 && ($r['must_change'] ?? null) === true);
check('admin password stored as a hash of the shown temporary password', isset($admin[2]) && password_verify($r['admin_password'], $admin[2]) && $admin[2] !== $r['admin_password']);
$src = (string)src_file($root . '/app/core/install.php');
check('admin row: role admin, active, must-change flag bound (always 1 for a generated password)', src_has($src, 'VALUES(?,?,?,"admin",1,?,?,?)') && src_has($src, '$mustChange = $chosen ?'));
check('wizard pending, 2FA required, owner protected', ($GLOBALS['SETTINGS']['setup_wizard_pending'] ?? '') === '1' && ($GLOBALS['SETTINGS']['admin_2fa_required'] ?? '') === '1' && ($GLOBALS['SETTINGS']['protected_user_logins'] ?? '') === '["felipe.b"]');
check('new installation starts with free references and sequential shipment numbers (v1.4.0-pl4)', ($GLOBALS['SETTINGS']['ref_config'] ?? '') === '{"mode":"sequential","segments":[],"extra":true,"examples":[]}');
check('no demo data without --demo', !array_filter($L, static fn ($l) => str_starts_with($l, 'shipment:')) && !isset($GLOBALS['SETTINGS']['demo_mode']));
check('progress steps reported', $steps === ['install_step_storage', 'install_step_tables', 'install_step_cmr', 'install_step_migrations', 'install_step_settings', 'install_step_admin', 'install_step_2fa_key']);

$GLOBALS['LOG'] = [];
$GLOBALS['SETTINGS'] = [];
install_run($tmp, $good, static fn ($k) => null, true);
$L = $GLOBALS['LOG'];
$ships = array_values(array_filter($L, static fn ($l) => str_starts_with($l, 'shipment:')));
// v1.4.0-pl4: demo shipments use the normal (automatic) numbering of the demo's own reference format
check('demo: 4 shipments through save_shipment, automatic numbering, recorded by the admin', count($ships) === 4 && !array_filter($ships, static fn ($l) => !str_contains($l, ':auto:uid=1')));
check('demo: fictional sender and place, wizard not shown, demo flag', ($GLOBALS['SETTINGS']['sender_name'] ?? '') === 'Demo Warehouse B.V.' && ($GLOBALS['SETTINGS']['place_city'] ?? '') === 'Rotterdam' && ($GLOBALS['SETTINGS']['setup_wizard_pending'] ?? '') === '0' && ($GLOBALS['SETTINGS']['demo_mode'] ?? '') === '1');
check('demo: session cleared afterwards', !isset($_SESSION['uid']));
check('demo data happens before the "Installed" history entry', (static function () use ($L): bool {
    $d = -1;
    $h = -1;
    foreach ($L as $i => $l) {
        if ($d < 0 && str_starts_with($l, 'shipment:')) {
            $d = $i;
        } if (str_starts_with($l, 'history:Installed')) {
            $h = $i;
        }
    } return $d >= 0 && $d < $h;
})());

// ---- Part 2a (v1.6.1, 1C.3b review): installer pre-analysis on the disposable installation in $tmp ----
// Every SQL source is read and split before the first SQL statement runs: unsupported SQL in a data migration, or a
// missing / non-regular data migration file, means no schema statement and no data statement is executed.
$dataFile = $tmp . '/sql/migrations/' . FN_INSTALL_DATA_MIGRATIONS[0];
$dataOriginal = (string)src_file($dataFile);
$noSqlRun = static fn (): bool => !array_filter($GLOBALS['LOG'], static fn ($l) => str_starts_with($l, 'exec:') || str_starts_with($l, 'stmt:'));
$tryInstall = static function () use ($tmp, $good): ?Throwable {
    $GLOBALS['FAKE']->tables = [];
    $GLOBALS['LOG'] = [];
    try {
        install_run($tmp, $good, static fn ($k) => null);
    } catch (Throwable $e) {
        return $e;
    }
    return null;
};
file_put_contents($dataFile, $dataOriginal . "\nSHOW TABLES;\n");
$e = $tryInstall();
check('pre-analysis: unsupported SQL in a data migration stops the installer (MigrationSyntaxException naming the statement line)', $e instanceof MigrationSyntaxException && src_has($e->getMessage(), 'line ') && src_has($e->getMessage(), 'result set'));
check('pre-analysis: no schema statement and no data migration statement executed', $noSqlRun());
unlink($dataFile);
$e = $tryInstall();
check('missing data migration file: refused with the file name', $e instanceof RuntimeException && src_has($e->getMessage(), 'sql/migrations/' . FN_INSTALL_DATA_MIGRATIONS[0]));
check('missing data migration file: no SQL statement executed', $noSqlRun());
mkdir($dataFile);
$e = $tryInstall();
check('data migration path that is not a regular file (a folder, file_get_contents would return ""): refused', $e instanceof RuntimeException && src_has($e->getMessage(), FN_INSTALL_DATA_MIGRATIONS[0]));
check('folder instead of the data migration file: no SQL statement executed', $noSqlRun());
rmdir($dataFile);
file_put_contents($tmp . '/linked-target.sql', $dataOriginal); // a valid SQL file elsewhere, reached through a link
symlink($tmp . '/linked-target.sql', $dataFile);
$e = $tryInstall();
check('data migration path that is a symbolic link (to a valid SQL file): refused, no SQL statement executed', $e instanceof RuntimeException && src_has($e->getMessage(), FN_INSTALL_DATA_MIGRATIONS[0]) && $noSqlRun());
unlink($dataFile);
unlink($tmp . '/linked-target.sql');
file_put_contents($dataFile, $dataOriginal);
rename($tmp . '/sql/schema.sql', $tmp . '/sql/schema.sql.away');
$e = $tryInstall();
check('missing schema.sql: refused with the file name, no SQL statement executed', $e instanceof RuntimeException && src_has($e->getMessage(), 'sql/schema.sql') && $noSqlRun());
rename($tmp . '/sql/schema.sql.away', $tmp . '/sql/schema.sql');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    chmod($dataFile, 0000);
    $e = $tryInstall();
    check('unreadable data migration file: refused, no SQL statement executed', $e instanceof RuntimeException && src_has($e->getMessage(), FN_INSTALL_DATA_MIGRATIONS[0]) && $noSqlRun());
    chmod($dataFile, 0644);
} else {
    echo "SKIP unreadable data migration file (running as root: read permission cannot be removed)\n";
}
check('disposable data migration file restored', (string)src_file($dataFile) === $dataOriginal);

// ---- Part 2b: CMR fields of a new installation = those of an updated one (real SQL on SQLite) ----
if (extension_loaded('pdo_sqlite')) {
    $lite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lite->exec('CREATE TABLE cmr_fields(field_key TEXT PRIMARY KEY,x_mm REAL,y_mm REAL,w_mm REAL,h_mm REAL,font TEXT,size_pt REAL,align TEXT,visible INT)');
    $fh = fopen($root . '/data/cmr_field_positions_mm.csv', 'rb');
    $head = array_map('trim', fgetcsv($fh));
    $ins = $lite->prepare('INSERT OR IGNORE INTO cmr_fields VALUES(?,?,?,?,?,?,9,"left",1)');
    while (($row = fgetcsv($fh)) !== false) {
        if (count($row) !== count($head)) {
            continue;
        } $a = array_combine($head, $row);
        $ins->execute([$a['field_key'] ?? $a['field'], $a['x_mm'] ?? $a['x'], $a['y_mm'] ?? $a['y'], $a['w_mm'] ?? 0, $a['h_mm'] ?? 0, $a['font'] ?? '']);
    }
    fclose($fh);
    $hadBefore = (int)$lite->query("SELECT COUNT(*) FROM cmr_fields WHERE field_key='g_u2'")->fetchColumn();
    foreach (FN_INSTALL_DATA_MIGRATIONS as $name) {
        foreach (install_sql_statements((string)src_file($root . '/sql/migrations/' . $name)) as $q) {
            $lite->exec(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $q));
        }
    }
    $u2 = $lite->query("SELECT x_mm,y_mm FROM cmr_fields WHERE field_key='g_u2'")->fetch(PDO::FETCH_NUM);
    check('CSV alone lacks g_u2 (why 009 data must run)', $hadBefore === 0);
    check('after the 009 data: g_u2 ("Carton(s)") present at 72.3/126.6 like an updated installation', is_array($u2) && abs((float)$u2[0] - 72.3) < 0.01 && abs((float)$u2[1] - 126.6) < 0.01);
    check('documents.php prints g_u2, so the field must exist', src_has((string)src_file($root . '/app/core/documents.php'), "'g_u2'=>"));
} else {
    echo "SKIP CMR fields SQLite check (pdo_sqlite not available)\n";
}

// ---- Part 3: command line and texts ----
$cli = $root . '/bin/fncontrol-install.php';
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --db-pass=secret 2>&1', $o1, $c1);
check('command refuses --db-pass (exit 1, explains why)', $c1 === 1 && src_has(implode("\n", $o1), 'shell history'));
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' --help 2>&1', $o2, $c2);
check('command --help works without config.php', $c2 === 0 && src_has(implode("\n", $o2), 'FNCONTROL_DB_PASS'));
$cliSrc = (string)src_file($cli);
check('command refuses when it cannot confirm the user (no posix)', src_has($cliSrc, "if (!function_exists('posix_geteuid')) \$fail(t('install_err_posix'));") && in_array('posix', FN_INSTALL_EXTENSIONS, true));
check('command always refuses root (no override option)', src_has($cliSrc, 'if (posix_geteuid() === 0) {') && src_has($cliSrc, "\$fail(t('install_err_root')); }") && !str_contains($cliSrc, 'allow-root'));
check('command writes config.php only after install_run succeeded', src_pos($cliSrc, 'install_run(') < src_pos($cliSrc, 'install_write_config('));
check('command is CLI only', src_has($cliSrc, "if (PHP_SAPI !== 'cli') { http_response_code(404);"));

$keys = [];
foreach (['app/core/install.php', 'bin/fncontrol-install.php', 'app/views/setup.php'] as $f) {
    preg_match_all("/t\\('([a-z0-9_]+)'/", (string)src_file($root . '/' . $f), $m);
    $keys = array_merge($keys, $m[1]);
}
preg_match_all("/'(install_(?:err|step|check|verify)_[a-z0-9_]+)'/", $src . $cliSrc, $m2);
$keys = array_merge($keys, $m2[1]);
foreach (install_preflight($tmp) as $c) {
    $keys[] = 'install_check_' . $c['key'];
}
foreach (['verify_migrations', 'verify_admin', 'verify_cmr', 'verify_roles', 'verify_2fa_key', 'verify_config'] as $k) {
    $keys[] = 'install_' . $k;
}
$keys = array_values(array_filter(array_unique($keys), static fn ($k) => !str_ends_with($k, '_')));
$missing = [];
foreach (['en', 'pt', 'nl'] as $lang) {
    $Lg = require $root . "/lang/$lang.php";
    foreach ($keys as $k) {
        if (($Lg[$k] ?? '') === '') {
            $missing[] = "$lang:$k";
        }
    }
}
check('all installer and wizard texts exist in en/pt/nl (' . count($keys) . ' keys)', $missing === []);
if ($missing) {
    echo '  missing: ' . implode(', ', array_slice($missing, 0, 12)) . "\n";
}

exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
