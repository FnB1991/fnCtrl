<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * Behaviour of the changes made by the engineering remediation (audit 2026-12-07): each block names the finding.
 * Runs the real functions against SQLite (or recording connections); MariaDB-specific behaviour (named locks across
 * connections) is in tests/mariadb_integration_test.php.
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);

class RemPdo extends PDO
{
    /** @var list<string> */ public array $log = [];
    /** @var array<string,int> lock name => 1|0 answer */ public array $grant = [];
    public static function tr(string $sql): string
    {
        $sql = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql);
        $sql = (string)preg_replace('/\s+FOR UPDATE\b/i', '', $sql);
        $sql = (string)preg_replace('/UTC_TIMESTAMP\(\)\s*-\s*INTERVAL\s+(\d+)\s+(MINUTE|HOUR|DAY)/i', "datetime('now','-$1 $2s')", $sql);
        $sql = str_replace('UTC_TIMESTAMP()', "datetime('now')", $sql);
        if (preg_match('/^(INSERT INTO\s+(\w+)\s*\(.*?\)\s*VALUES\s*\(.*?\))\s*ON DUPLICATE KEY UPDATE\s+(.+)$/is', $sql, $m)) {
            $target = ['settings' => 'setting_key', 'carriers' => 'name', 'user_sessions' => 'session_hash'][$m[2]] ?? null;
            if ($target !== null) {
                $sql = $m[1] . " ON CONFLICT($target) DO UPDATE SET " . preg_replace('/VALUES\((\w+)\)/i', 'excluded.$1', $m[3]);
            }
        }
        if (preg_match('/^(DELETE FROM history WHERE .*) LIMIT (\d+)$/', $sql, $m)) {
            $sql = 'DELETE FROM history WHERE id IN (SELECT id FROM history WHERE ' . substr($m[1], strlen('DELETE FROM history WHERE ')) . ' LIMIT ' . $m[2] . ')';
        }
        return $sql;
    }
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false
    {
        $this->log[] = $q;
        if (preg_match("/GET_LOCK\('([^']+)'/", $q, $mm)) {
            return parent::query('SELECT ' . ($this->grant[$mm[1]] ?? 1));
        }
        if (src_has($q, 'RELEASE_LOCK(')) {
            return parent::query('SELECT 1');
        }
        if ($q === 'SELECT DATABASE()') {
            return parent::query("SELECT 'fnctrl_test'");
        }
        return parent::query(self::tr($q));
    }
    public function prepare(string $q, array $o = []): PDOStatement|false
    {
        $this->log[] = $q;
        return parent::prepare(self::tr($q), $o);
    }
    public function exec(string $q): int|false
    {
        $this->log[] = $q;
        return parent::exec(self::tr($q));
    }
    public function beginTransaction(): bool
    {
        $this->log[] = 'BEGIN';
        return parent::beginTransaction();
    }
    public function commit(): bool
    {
        $this->log[] = 'COMMIT';
        return parent::commit();
    }
    public function rollBack(): bool
    {
        $this->log[] = 'ROLLBACK';
        return parent::rollBack();
    }
}
$pdo = new RemPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT)');
$pdo->exec('CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT, ts TEXT, user_login TEXT, sh TEXT, event_type TEXT, previous_value TEXT, new_value TEXT, revision INT, source TEXT, details TEXT, ip_address TEXT)');
$pdo->exec('CREATE TABLE login_attempts(id INTEGER PRIMARY KEY, ip TEXT, login TEXT, success INT, created_at TEXT)');
$pdo->exec('CREATE TABLE trusted_devices(id INTEGER PRIMARY KEY, expires_at TEXT)');
$pdo->exec('CREATE TABLE user_sessions(session_hash TEXT PRIMARY KEY, user_id INT, session_version INT, created_at TEXT, last_seen_at TEXT)');
$pdo->exec('CREATE TABLE carriers(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT UNIQUE, contact TEXT, phone TEXT, email TEXT, notes TEXT, active INT DEFAULT 1)');
$GLOBALS['pdo'] = $pdo;
function db(): PDO
{
    return $GLOBALS['pdo'];
}
function current_user(): ?array
{
    return $GLOBALS['actor'] ?? ['id' => 1, 'login' => 'admin', 'role' => 'admin'];
}
function can(string $perm): bool
{
    return in_array($perm, $GLOBALS['perms'] ?? [], true);
}
putenv('FN_TEST_ERROR_REPORT_FILE=' . ($errFile = tempnam(sys_get_temp_dir(), 'err')));
@unlink($errFile);
define('FNCONTROL_TEST_BOOTSTRAP', true);
require $root . '/app/core/helpers.php';
require_once $root . '/app/core/error_report.php';
require_once $root . '/app/core/locks.php';
require_once $root . '/app/core/authz.php';
$GLOBALS['T'] = require $root . '/lang/en.php';
date_default_timezone_set('Europe/Amsterdam');

// ---- DUP-05: one CSV formula guard, reversed by the import ----------------------------------------------------------
foreach (['=SUM(A1)', '+31 6', '@cmd', '-5', "  =x", 'Normal', '', 'a=b'] as $v) {
    $safe = csv_safe_cell($v);
    $guarded = (bool)preg_match('/^[\x00-\x20]*[=+@\-]/u', $v);
    check('csv_safe_cell(' . json_encode($v) . '): ' . ($guarded ? 'guarded with an apostrophe' : 'unchanged') . ', and the import gives the original back', ($guarded ? $safe === "'" . $v : $safe === $v) && csv_unescape_cell($safe) === $v);
}
check('csv_safe_cell accepts numbers and null', csv_safe_cell(12) === '12' && csv_safe_cell(null) === '');

// ---- SEC-04: literal LIKE matching -----------------------------------------------------------------------------------
$pdo->exec("CREATE TABLE names(n TEXT)");
$pdo->exec("INSERT INTO names VALUES('100% Fresh'),('1000 Fresh'),('A_B'),('AXB'),('x!y'),('xzy')");
$like = static function (string $q) use ($pdo): array {
    $st = $pdo->prepare("SELECT n FROM names WHERE n LIKE ? ESCAPE '!' ORDER BY n");
    $st->execute([sql_like_contains($q)]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};
check('sql_like_contains: % is literal', $like('100%') === ['100% Fresh']);
check('sql_like_contains: _ is literal', $like('A_B') === ['A_B']);
check('sql_like_contains: the escape character itself is literal', $like('x!y') === ['x!y']);
check('sql_like_contains: plain text still matches anywhere', $like('Fresh') === ['100% Fresh', '1000 Fresh']);

// ---- BUG-02 / G-4: History day filter in the installation time zone, DST included --------------------------------------
check('local_day_range_utc: a winter day in Amsterdam is 23:00 UTC the day before to 23:00 UTC', local_day_range_utc('2026-01-15', '2026-01-15') === ['2026-01-14 23:00:00', '2026-01-15 23:00:00']);
check('local_day_range_utc: a summer day starts 22:00 UTC', local_day_range_utc('2026-07-01', '2026-07-01') === ['2026-06-30 22:00:00', '2026-07-01 22:00:00']);
check('local_day_range_utc: the spring DST day (23 h) ends at 22:00 UTC', local_day_range_utc('2026-03-29', '2026-03-29') === ['2026-03-28 23:00:00', '2026-03-29 22:00:00']);
check('local_day_range_utc: the autumn DST day (25 h) runs 22:00 UTC to 23:00 UTC', local_day_range_utc('2026-10-25', '2026-10-25') === ['2026-10-24 22:00:00', '2026-10-25 23:00:00']);
check('local_day_range_utc: invalid or impossible dates give no bound', local_day_range_utc('2026-02-30', 'yesterday') === [null, null] && local_date_or_null('2026-13-01') === null);
check('local_day_range_utc: open ends are allowed', local_day_range_utc('', '2026-01-15') === [null, '2026-01-15 23:00:00']);

// ---- CQ-05 / DUP-10: one default goods text ----------------------------------------------------------------------------
check('shipment_default_goods(): "Computer Parts" by default (unchanged for current installations)', shipment_default_goods() === 'Computer Parts');
save_setting('cmr_default_goods', '  Spare parts ');
check('shipment_default_goods(): the Page setup value when set (trimmed)', shipment_default_goods() === 'Spare parts' && shipment_goods(['goods' => '']) === 'Spare parts' && shipment_goods(['goods' => ' Tyres ']) === 'Tyres');
save_setting('cmr_default_goods', '');
check('shipment_default_goods(): an empty setting falls back to the built-in text', shipment_default_goods() === FN_DEFAULT_GOODS);

// ---- DUP-08: one place for the session limits ---------------------------------------------------------------------------
save_setting('session_idle_minutes', '1');
save_setting('session_max_hours', '99');
check('session_limits() clamps idle to at least 5 minutes and absolute to at most 24 hours', session_limits() === [300, 86400]);
save_setting('session_idle_minutes', '30');
save_setting('session_max_hours', '8');
check('session_limits() uses the saved values in range', session_limits() === [1800, 28800]);

// ---- SEC-03: Page setup values -----------------------------------------------------------------------------------------
require_once $root . '/app/core/documents.php';
$ok = ['cmr_copies' => '2', 'cmr_offset_x_mm' => '-1,5', 'cmr_offset_y_mm' => '3', 'cmr_scale_x' => '1.01', 'cmr_scale_y' => '0.99', 'place_city' => ' Venlo '];
check('page_setup_cmr_values: valid values are accepted (decimal comma allowed, city trimmed)', page_setup_cmr_values($ok) === ['cmr_copies' => '2', 'cmr_offset_x_mm' => '-1.5', 'cmr_offset_y_mm' => '3', 'cmr_scale_x' => '1.01', 'cmr_scale_y' => '0.99', 'place_city' => 'Venlo']);
foreach (['cmr_copies' => '5', 'cmr_offset_x_mm' => '80', 'cmr_offset_y_mm' => 'abc', 'cmr_scale_x' => '0', 'cmr_scale_y' => '3', 'place_city' => str_repeat('a', 81)] as $k => $bad) {
    $err = '';
    try {
        page_setup_cmr_values([$k => $bad] + $ok);
    } catch (RuntimeException $e) {
        $err = $e->getMessage();
    }
    check("page_setup_cmr_values: {$k}=" . substr($bad, 0, 10) . ' is refused with a clear message', $err === t('err_page_setup_invalid'));
}
$err = '';
try {
    page_setup_cmr_values(['cmr_default_goods' => str_repeat('g', 201)] + $ok);
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('page_setup_cmr_values: a default goods text over 200 characters is refused', $err === t('err_page_setup_invalid'));

// ---- BUG-03: carriers import reports and skips malformed rows ------------------------------------------------------------
$skipped = null;
$n = carrier_csv_import($pdo, ['name', 'contact', 'phone', 'email', 'notes'], [['A Co', 'a', '1', 'a@x', ''], ['short row'], ['B Co', 'b', '2', 'b@x', ''], ['C', 'c', '3', 'c@x', '', 'extra']], false, null, $skipped);
check('carrier_csv_import: rows after a malformed row are still imported', $n === 2 && (int)$pdo->query("SELECT COUNT(*) FROM carriers WHERE name IN ('A Co','B Co')")->fetchColumn() === 2);
check('carrier_csv_import: the malformed rows are reported by file line (header = line 1)', $skipped === [3, 5]);

// ---- DB-02: history is append-only; the daily housekeeping never deletes it ----------------------------------------------
$old = gmdate('Y-m-d H:i:s', time() - 4000 * 86400);
foreach (['Login', 'Logout', 'Session expired', 'CMR created'] as $type) {
    $pdo->prepare('INSERT INTO history(ts,event_type,user_login) VALUES(?,?,?)')->execute([$old, $type, 'u']);
}
$historyBefore = (int)$pdo->query('SELECT COUNT(*) FROM history')->fetchColumn();
privacy_housekeeping();
check('DB-02: housekeeping keeps every history row, however old', (int)$pdo->query('SELECT COUNT(*) FROM history')->fetchColumn() === $historyBefore && $historyBefore >= 4);
check('DB-02: no retention function exists', !function_exists('history_retention_prune') && !function_exists('history_retention_days'));

// ---- RX-04 / DUP-06: housekeeping keeps the retention rules in one place ---------------------------------------------------
$pdo->exec("INSERT INTO login_attempts(created_at) VALUES(datetime('now','-40 days')),(datetime('now','-1 days'))");
$pdo->exec("INSERT INTO trusted_devices(expires_at) VALUES(datetime('now','-1 days')),(datetime('now','+5 days'))");
privacy_housekeeping();
check('privacy_housekeeping removes login attempts older than 30 days and expired trusted devices only', (int)$pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn() === 1 && (int)$pdo->query('SELECT COUNT(*) FROM trusted_devices')->fetchColumn() === 1);

// ---- OBS-01: internal errors are counted for fnAdmin ------------------------------------------------------------------------
$msg = user_error_message(new PDOException('SQLSTATE[42S22] secret column'), 'test');
$summary = json_decode((string)@file_get_contents($errFile), true);
check('user_error_message: an internal error is hidden behind a reference and counted in the error summary', !str_contains($msg, 'secret') && ($summary['total'] ?? 0) === 1);
user_error_message(new RuntimeException('Shown to the user'), 'test');
check('user_error_message: a domain message is shown and not counted as an error', (json_decode((string)@file_get_contents($errFile), true)['total'] ?? 0) === 1);
@unlink($errFile);

// ---- DB-01: schema-scoped named locks -----------------------------------------------------------------------------------------
$GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE'] = time() - 2 * FN_LOCK_LEGACY_GRACE; // files unchanged for 2 days: scoped name only
check('db_lock_name: "<schema>.<name>"', db_lock_name($pdo, 'cmr_shipment_write') === 'fnctrl_test.cmr_shipment_write');
final class LongSchemaPdo extends RemPdo
{
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false
    {
        if ($q === 'SELECT DATABASE()') {
            return PDO::query("SELECT '" . str_repeat('s', 50) . "'");
        } return parent::query($q, $m, ...$a);
    }
}
$lp = new LongSchemaPdo('sqlite::memory:');
$name = db_lock_name($lp, 'cmr_shipment_write');
$longSchema = str_repeat('s', 50);
check('db_lock_name: never longer than 64 characters (a long schema name becomes a 16-character hash)', strlen($name) <= 64 && $name === substr(hash('sha256', $longSchema), 0, 16) . '.cmr_shipment_write');
$err = '';
try {
    db_lock_name($pdo, "bad'name");
} catch (InvalidArgumentException $e) {
    $err = 'refused';
}
check('db_lock_name: a name with characters outside [A-Za-z0-9_.:-] is refused (it is placed in the SQL text)', $err === 'refused');
$err = '';
try {
    db_lock_name($pdo, str_repeat('n', 48));
} catch (InvalidArgumentException $e) {
    $err = 'refused';
}
check('db_lock_name: a name over 47 characters is refused', $err === 'refused');
$pdo->log = [];
check('db_named_lock: obtained -> true; unlock releases exactly that name', db_named_lock($pdo, 'x_lock', 5, 'x_lock') === true && (db_named_unlock($pdo, 'x_lock') || true) && array_values(array_filter($pdo->log, fn ($q) => src_has($q, '_LOCK('))) === ["SELECT GET_LOCK('fnctrl_test.x_lock',5)", "SELECT RELEASE_LOCK('fnctrl_test.x_lock')"]);
$pdo->log = [];
$pdo->grant = ['fnctrl_test.y_lock' => 0];
$got = db_named_lock($pdo, 'y_lock', 1);
db_named_unlock($pdo, 'y_lock');
check('db_named_lock: not obtained -> false, and the unlock that follows releases nothing', $got === false && !array_filter($pdo->log, fn ($q) => src_has($q, 'RELEASE_LOCK')));
$GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE'] = time() - 60; // files changed a minute ago (update, rollback, re-upgrade)
$pdo->log = [];
$pdo->grant = ['fnctrl_test.z_lock' => 0];
$got = db_named_lock($pdo, 'z_lock', 1, 'z_legacy');
check('rolling update: the old unscoped name is taken first; when the scoped one fails, the old one is released again', $got === false && array_values(array_filter($pdo->log, fn ($q) => src_has($q, '_LOCK('))) === ["SELECT GET_LOCK('z_legacy',1)", "SELECT GET_LOCK('fnctrl_test.z_lock',1)", "SELECT RELEASE_LOCK('z_legacy')"]);
$pdo->grant = [];
$pdo->log = [];
db_named_lock($pdo, 'w_lock', 1, 'w_legacy');
db_named_lock($pdo, 'w_lock', 1, 'w_legacy');
db_named_unlock($pdo, 'w_lock');
check('nested locks of the same name are counted: one unlock releases one level', count(array_filter($pdo->log, fn ($q) => src_has($q, 'RELEASE_LOCK'))) === 2);
db_named_unlock($pdo, 'w_lock');
db_named_unlock($pdo, 'w_lock');
check('... the second unlock releases the rest; a third releases nothing', count(array_filter($pdo->log, fn ($q) => src_has($q, 'RELEASE_LOCK'))) === 4);
// D-1: the window depends only on when the application files last changed, never on stored database state
check('D-1: files changed 1 minute ago -> legacy names included', db_lock_legacy_window(1_000_000, 1_000_000 - 60) === true);
check('D-1: files unchanged for 2 days -> scoped names only', db_lock_legacy_window(1_000_000, 1_000_000 - 2 * FN_LOCK_LEGACY_GRACE) === false);
check('D-1: unknown change time -> legacy names included (fail safe)', db_lock_legacy_window(1_000_000, 0) === true);
// rollback, then a re-upgrade long after the first install: the re-upgrade rewrites the files, so the window opens again
$firstInstall = 1_000_000;
$reUpgrade = $firstInstall + 30 * 86400;
check('D-1: re-upgrade 30 days after the first install opens the window again', db_lock_legacy_window($reUpgrade + 120, $reUpgrade) === true);
unset($GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE']);
check('D-1: real files: the newest ctime of VERSION and app/core/*.php is used', fn_code_changed_at() >= (int)@filectime($root . '/VERSION') && fn_code_changed_at() > 0);
check('D-1: no settings row is written by the lock code', !in_array('named_lock_scope_since', $pdo->query('SELECT setting_key FROM settings')->fetchAll(PDO::FETCH_COLUMN), true));
$GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE'] = time() - 2 * FN_LOCK_LEGACY_GRACE;

// ---- G-1 / DUP-01: shipment_write_locked() ------------------------------------------------------------------------------------
require_once $root . '/app/core/shipments.php';
$GLOBALS['FN_CODE_CHANGED_AT_OVERRIDE'] = time() - 2 * FN_LOCK_LEGACY_GRACE;
$pdo->log = [];
$r = shipment_write_locked(static function (PDO $p): string {
    $p->query('SELECT 42');
    return 'done';
});
$seq = array_values(array_filter($pdo->log, fn ($q) => in_array($q, ['BEGIN', 'COMMIT', 'ROLLBACK', 'SELECT 42'], true) || src_has($q, '_LOCK(')));
check('shipment_write_locked: transaction, then the lock, then the work, then release, then commit', $r === 'done' && $seq === ['BEGIN', "SELECT GET_LOCK('fnctrl_test.cmr_shipment_write',10)", 'SELECT 42', "SELECT RELEASE_LOCK('fnctrl_test.cmr_shipment_write')", 'COMMIT']);
$pdo->log = [];
$err = '';
try {
    shipment_write_locked(static function (PDO $p): void {
        throw new RuntimeException('boom');
    });
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
$seq = array_values(array_filter($pdo->log, fn ($q) => in_array($q, ['BEGIN', 'COMMIT', 'ROLLBACK'], true) || src_has($q, '_LOCK(')));
check('shipment_write_locked: a failure rolls back and releases the lock it holds', $err === 'boom' && $seq === ['BEGIN', "SELECT GET_LOCK('fnctrl_test.cmr_shipment_write',10)", 'ROLLBACK', "SELECT RELEASE_LOCK('fnctrl_test.cmr_shipment_write')"]);
$pdo->log = [];
$pdo->grant = ['fnctrl_test.cmr_shipment_write' => 0];
$err = '';
$ran = false;
try {
    shipment_write_locked(static function (PDO $p) use (&$ran): void {
        $ran = true;
    });
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('shipment_write_locked: lock timeout -> the write is refused (err_shipment_lock), the work never runs, nothing is released', $err === t('err_shipment_lock') && !$ran && !array_filter($pdo->log, fn ($q) => src_has($q, 'RELEASE_LOCK')) && in_array('ROLLBACK', $pdo->log, true));
$pdo->grant = [];

// ---- ARC-01: domain permission checks throw, never redirect -----------------------------------------------------------------
$GLOBALS['perms'] = [];
$err = '';
try {
    domain_require('shipments.cancel');
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('domain_require: missing permission -> exception with the translated message', $err === t('permission_denied'));
$GLOBALS['perms'] = ['shipments.cancel'];
$err = 'none';
try {
    domain_require('shipments.cancel');
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('domain_require: held permission -> no exception', $err === 'none');

// ---- BUG-01: avatar initial -------------------------------------------------------------------------------------------------
require_once $root . '/app/core/render.php';
check('avatar_initial: an accented first letter stays one valid character ("érica" -> "É")', avatar_initial('érica') === 'É' && mb_check_encoding(avatar_initial('Øyvind'), 'UTF-8') && avatar_initial('Øyvind') === 'Ø');
check('avatar_initial: plain and empty names', avatar_initial(' anna') === 'A' && avatar_initial('') === '');

fn_harness_finish('engineering_remediation');
