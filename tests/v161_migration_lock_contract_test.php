<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * v1.6.1 / DB-01: the migration runner holds one named lock for the whole run and releases it in a finally block, so
 * two concurrent runs cannot apply the same DDL twice. TST-01: checked by behaviour (it used to be a source-text
 * check): run_pending_migrations() is driven against a recording connection. The real two-connection exclusion on
 * MariaDB is tests/mariadb_integration_test.php.
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
final class LockRecordingPdo extends PDO
{
    /** @var list<string> */ public array $log = [];
    public int $grant = 1;
    public bool $failBody = false;
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false
    {
        $this->log[] = $q;
        if (src_has($q, '@@SESSION.sql_mode')) {
            return parent::query("SELECT 'STRICT_TRANS_TABLES'");
        }
        if (src_has($q, 'DATABASE()')) {
            return parent::query("SELECT 'fn_test_db'");
        }
        if (src_has($q, 'GET_LOCK(')) {
            return parent::query('SELECT ' . $this->grant);
        }
        if (src_has($q, 'RELEASE_LOCK(')) {
            return parent::query('SELECT 1');
        }
        if ($this->failBody) {
            throw new RuntimeException('body failed');
        }
        return parent::query($q);
    }
}
$GLOBALS['pdo'] = new LockRecordingPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function db(): PDO
{
    return $GLOBALS['pdo'];
}
function t(string $k, array $v = []): string
{
    return $k;
}
function setting(string $k, string $d = ''): string
{
    return $d;
}
$GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE'] = time() - 3600; // files changed an hour ago: inside the rolling-update window
function save_setting(string $k, string $v): void
{
}
function migration_table_ready(): void
{
    db()->query('SELECT schema_migrations_probe');
}
require $root . '/app/core/sql_statements.php';
// load migrations.php without its own migration_table_ready() (replaced above by a probe that runs the body's first query)
$src = (string)file_get_contents($root . '/app/core/migrations.php');
$src = src_without_function($src, 'migration_table_ready');
$src = str_replace("__DIR__ . '/", "'" . $root . "/app/core/", (string)$src);
$tmp = tempnam(sys_get_temp_dir(), 'mig');
file_put_contents($tmp, $src);
require $tmp;
unlink($tmp);
$pdo = $GLOBALS['pdo'];
$locks = static fn (): array => array_values(array_filter($pdo->log, static fn (string $q): bool => src_has($q, '_LOCK(')));

// 1. another run holds the lock: refused at once (timeout 0), nothing else runs, nothing is released that was not taken
$pdo->grant = 0;
$pdo->log = [];
$err = '';
try {
    run_pending_migrations();
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('a second run is refused with err_db_update_running', $err === 'err_db_update_running');
check('... the lock is asked without waiting (timeout 0)', src_has($locks()[0] ?? '', ',0)'));
check('... no migration query runs and no lock is released (it was never obtained)', !in_array('SELECT schema_migrations_probe', $pdo->log, true) && !array_filter($locks(), static fn ($q) => src_has($q, 'RELEASE_LOCK')));

// 2. the lock is obtained and the body fails: the lock is still released (finally)
$pdo->grant = 1;
$pdo->failBody = true;
$pdo->log = [];
$err = '';
try {
    run_pending_migrations();
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
$l = $locks();
check('when the run fails, the lock is released anyway (finally)', $err === 'body failed' && src_has(end($l) ?: '', 'RELEASE_LOCK'));
check('the scoped name carries the schema (fn_test_db.fncontrol_migrations); during the update grace period the old unscoped name is taken first, released last', src_has($l[0] ?? '', "GET_LOCK('fncontrol_migrations',0)") && src_has($l[1] ?? '', "GET_LOCK('fn_test_db.fncontrol_migrations',0)") && src_has($l[2] ?? '', "RELEASE_LOCK('fn_test_db.fncontrol_migrations')") && src_has($l[3] ?? '', "RELEASE_LOCK('fncontrol_migrations')"));
check('the session sql_mode is read before the lock is taken', array_search('SELECT @@SESSION.sql_mode', $pdo->log, true) === 0);
fn_harness_finish('v161_migration_lock_contract');
