<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * Engineering remediation (audit 2026-12-07), the parts that need the real auth.php / totp.php (no stubs for
 * current_user() or can()): one session insert, one pre-sign-in history insert, CSRF token rotation at 2FA, role cache.
 */
require __DIR__ . '/_harness.php';
ob_start(); // the session is started below; keep PASS lines out of the way of its headers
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
putenv('FN_TEST_ERROR_REPORT_FILE=' . ($errFile = tempnam(sys_get_temp_dir(), 'err')));
@unlink($errFile);
define('FNCONTROL_TEST_BOOTSTRAP', true);
require $root . '/app/core/helpers.php';
require_once $root . '/app/core/error_report.php';
require_once $root . '/app/core/locks.php';
require_once $root . '/app/core/authz.php';
$GLOBALS['T'] = require $root . '/lang/en.php';
date_default_timezone_set('Europe/Amsterdam');

require_once $root . '/app/core/auth.php';
// ---- DUP-03 / DUP-04 / SEC-02: one session insert, one pre-sign-in history insert, CSRF token rotated at 2FA ------------------
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, login TEXT, language TEXT, failed_logins INT, locked_until TEXT, last_login_at TEXT)');
$pdo->exec("INSERT INTO users(id,login,language) VALUES(5,'eve','en')");
session_id('remtestsession1');
@session_start();
$_SESSION['_csrf'] = 'before-sign-in';
history_insert_raw('eve', 'Login refused', 'test', '203.0.113.77');
$h = $pdo->query("SELECT user_login,event_type,ip_address,sh FROM history WHERE event_type='Login refused'")->fetch();
check('history_insert_raw: the given login, no SH, and the IP truncated before it is stored', $h['user_login'] === 'eve' && $h['sh'] === null && $h['ip_address'] === history_ip_for_storage('203.0.113.77') && $h['ip_address'] !== '203.0.113.77');
require_once $root . '/app/core/totp.php';
totp_complete_login(['id' => 5, 'login' => 'eve', 'language' => 'en'], '203.0.113.77');
check('SEC-02: completing the sign-in issues a new CSRF token (the pre-sign-in token is gone)', csrf_token() !== 'before-sign-in' && strlen(csrf_token()) === 64);
check('DUP-03: the signed-in session is registered once in user_sessions', (int)$pdo->query("SELECT COUNT(*) FROM user_sessions WHERE user_id=5 AND session_hash='" . hash('sha256', session_id()) . "'")->fetchColumn() === 1);
check('DUP-04: the successful sign-in is recorded through history_insert_raw', (int)$pdo->query("SELECT COUNT(*) FROM history WHERE event_type='Login' AND details='Successful login' AND user_login='eve'")->fetchColumn() === 1);
session_write_close();

// ---- RX-07: role permissions read once per role per request ----------------------------------------------------------------
$pdo->exec('CREATE TABLE role_permissions(role_key TEXT, perm TEXT, allowed INT)');
$pdo->exec("INSERT INTO role_permissions VALUES('operator','shipments.view',1),('operator','admin.users',0)");
role_permission_matrix_reset();
$pdo->log = [];
$a = role_permission_default('operator', 'shipments.view');
$b = role_permission_default('operator', 'admin.users');
$c = role_permission_default('operator', 'customers.view');
check('role_permission_default: saved rows win, other permissions use the built-in default', $a === true && $b === false && $c === permission_default('operator', 'customers.view'));
check('role_permission_default: one query for the role, however many permissions are checked', count(array_filter($pdo->log, fn ($q) => src_has($q, 'role_permissions'))) === 1);

fn_harness_finish('engineering_remediation_auth');
