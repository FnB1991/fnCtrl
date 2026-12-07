<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl22: manual SH numbering inside the shipment transaction, 90-day IP removal and the admin 2FA policy,
// run against a real database (SQLite in memory) through the real helpers.php / auth.php functions.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
final class FnSqlitePdo extends PDO
{
    public static function tr(string $sql): string
    {
        $sql = str_replace(['INSERT IGNORE','UTC_TIMESTAMP()'], ['INSERT OR IGNORE',"datetime('now')"], $sql);
        $sql = preg_replace('/\s+FOR UPDATE/i', '', $sql);
        $sql = str_replace('ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)', 'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value', $sql);
        $sql = preg_replace("/datetime\('now'\) - INTERVAL (\d+) DAY/", "datetime('now','-$1 days')", $sql);
        return $sql;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::tr($query), $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        return parent::query(self::tr($query));
    }
    public function exec(string $statement): int|false
    {
        return parent::exec(self::tr($statement));
    }
}
$pdo = new FnSqlitePdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE settings(setting_key TEXT PRIMARY KEY,setting_value TEXT,description TEXT DEFAULT '')");
$pdo->exec("CREATE TABLE sh_counters(period TEXT PRIMARY KEY,last_no INTEGER NOT NULL)");
$pdo->exec("CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT,event_id TEXT,ts TEXT,user_login TEXT,sh TEXT,event_type TEXT,previous_value TEXT,new_value TEXT,revision INTEGER,source TEXT,details TEXT,ip_address TEXT)");
$pdo->exec("CREATE TABLE login_attempts(id INTEGER PRIMARY KEY,created_at TEXT)");
$pdo->exec("CREATE TABLE trusted_devices(id INTEGER PRIMARY KEY,expires_at TEXT)");
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,totp_enabled_at TEXT)");
function db(): PDO
{
    return $GLOBALS['pdo'];
}
$T = [];
require "$root/app/core/helpers.php";
require "$root/app/core/auth.php";

// --- manual SH numbering ---
$threw = false;
try {
    sh_manual_next($pdo);
} catch (LogicException $e) {
    $threw = true;
}
check('sh_manual_next refuses to run outside a transaction', $threw);
$pdo->beginTransaction();
$first = sh_manual_next($pdo);
$pdo->commit();
check('first manual SH ends with M0001', str_ends_with($first, 'M0001') && str_starts_with($first, 'NL'));
$pdo->beginTransaction();
$burned = sh_manual_next($pdo);
$pdo->rollBack();
$pdo->beginTransaction();
$next = sh_manual_next($pdo);
$pdo->commit();
check('a rolled-back save does not burn the number (M0002 reused)', str_ends_with($burned, 'M0002') && $next === $burned);
check('sh_manual_next does not commit by itself', (function () use ($pdo) {
    $pdo->beginTransaction();
    sh_manual_next($pdo);
    $in = $pdo->inTransaction();
    $pdo->rollBack();
    return $in;
})());
$ship = file_get_contents("$root/app/core/shipments.php");
$lockPos = src_pos($ship, 'shipment_write_locked(function (PDO $pdo)');
$callPos = src_pos($ship, 'sh_manual_next($pdo)');
check('save_shipment numbers the SH inside shipment_write_locked() (transaction + lock first; order checked by behaviour in tests/engineering_remediation_test.php)', $lockPos !== false && $callPos !== false && $lockPos < $callPos);
check('no other caller uses the old signature', !preg_match('/sh_manual_next\(\s*\)\s*;/', $ship.file_get_contents("$root/app/core/helpers.php")));

// --- A-01: IP truncated at write time, not cleaned up later (history is append-only; a later UPDATE
// would hit the history_no_update trigger in production, so it can never actually happen) ---
check('IPv4 is truncated to its /24 network at write time', history_ip_for_storage('10.1.2.3') === '10.1.2.0');
check('IPv6 is truncated to its /64 network at write time', history_ip_for_storage('2001:db8::1') === '2001:db8::');
check('IPv6 already on a /64 boundary is unchanged', history_ip_for_storage('2001:db8::') === '2001:db8::');
check('no IP (null) stays null', history_ip_for_storage(null) === null);
check('empty string stays null', history_ip_for_storage('') === null);
check('a value that is not a parseable IP becomes null rather than being stored raw', history_ip_for_storage('not-an-ip') === null);
check('history_ip_cleanup no longer exists: there is nothing left to UPDATE after 90 days', !function_exists('history_ip_cleanup'));
login_security_history('h', 'Login blocked', 'IP/login threshold reached (5 failures in 15 minutes)', '10.1.2.3');
check('login_security_history stores the truncated IP, never the full one', $pdo->query("SELECT ip_address FROM history WHERE user_login='h'")->fetchColumn() === '10.1.2.0');
check('auth.php truncates the IP before writing it to history', src_has(file_get_contents("$root/app/core/auth.php"), 'history_ip_for_storage($ip)'));
// daily/manual housekeeping still cleans the ordinary (mutable) tables, but never touches history
$pdo->exec("INSERT INTO history(ts,user_login,event_type,ip_address) VALUES(datetime('now','-120 days'),'f','Login','10.9.9.0')");
$pdo->exec("INSERT INTO login_attempts(created_at) VALUES(datetime('now','-40 days'))");
$pdo->exec("INSERT INTO trusted_devices(id,expires_at) VALUES(99,datetime('now','-1 days'))");
$GLOBALS['_settings_cache']['privacy_housekeeping_at'] = (string)(time() - 90000);
privacy_housekeeping_daily();
check('privacy_housekeeping never issues an UPDATE/DELETE against history (old row untouched)', $pdo->query("SELECT ip_address FROM history WHERE user_login='f'")->fetchColumn() === '10.9.9.0');
check('privacy_housekeeping still deletes 30-day-old login attempts', (int)$pdo->query("SELECT COUNT(*) FROM login_attempts WHERE created_at < datetime('now','-30 days')")->fetchColumn() === 0);
check('privacy_housekeeping still deletes expired trusted devices', (int)$pdo->query("SELECT COUNT(*) FROM trusted_devices WHERE id=99")->fetchColumn() === 0);
check('require_login triggers the daily housekeeping', src_has(file_get_contents("$root/app/core/auth.php"), 'privacy_housekeeping_daily();'));
check('cron script exists for idle days and does not reference the removed cleanup', is_file("$root/bin/fncontrol-housekeeping.php") && src_has(file_get_contents("$root/bin/fncontrol-housekeeping.php"), 'privacy_housekeeping();') && !str_contains(file_get_contents("$root/bin/fncontrol-housekeeping.php"), 'history_ip_cleanup'));
check('nothing in the app still calls the removed history_ip_cleanup()', !str_contains(file_get_contents("$root/app/core/helpers.php"), 'history_ip_cleanup('));
// login path: attempts cleanup still runs every time
$pdo->exec("INSERT INTO login_attempts(created_at) VALUES(datetime('now','-40 days'))");
login_attempt_cleanup();
check('login path runs the daily housekeeping (RX-04: the 30-day clean-up no longer runs on every attempt)', (int)$pdo->query("SELECT COUNT(*) FROM login_attempts WHERE created_at < datetime('now','-30 days')")->fetchColumn() === 1);
$GLOBALS['_settings_cache']['privacy_housekeeping_at'] = (string)(time() - 90000);
login_attempt_cleanup();
check('... and once a day is due, the login path removes the 30-day-old attempts', (int)$pdo->query("SELECT COUNT(*) FROM login_attempts WHERE created_at < datetime('now','-30 days')")->fetchColumn() === 0);
$login = file_get_contents("$root/public/login.php");
check('2FA key unavailable at sign-in: recovery message instead of "wrong code"', src_has($login, "t('totp_key_unavailable_login')") && src_has($login, '$keyProblem'));
check('key-problem history line is rate limited (once per sign-in, once per 5 minutes per login)', src_has($login, 'empty($pending[\'key_problem_logged\'])') && src_has($login, "event_type='2FA key unavailable' AND ts>=UTC_TIMESTAMP()-INTERVAL 5 MINUTE"));
check('key-problem check and insert are atomic (per-login named lock) and fail closed', src_has($login, '$locked=db_named_lock(db(),$lockName,2)') && src_has($login, 'finally{if($locked)db_named_unlock(db(),$lockName);}') && src_has($login, 'if($locked){') && !str_contains($login, '$recent=false'));
check('cron script exists for idle days', is_file("$root/bin/fncontrol-housekeeping.php") && src_has(file_get_contents("$root/bin/fncontrol-housekeeping.php"), 'privacy_housekeeping();'));

// --- admin 2FA policy ---
$pdo->exec("INSERT INTO users(id,role,totp_enabled_at) VALUES(1,'admin',NULL),(2,'admin','2026-01-01 00:00:00'),(3,'operator',NULL)");
$sodium = true;
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'] = true; // key storage OK
check('policy on by default (when sodium exists)', admin_2fa_policy_active() === $sodium);
check('admin without 2FA must enroll', admin_2fa_enrollment_required(['id' => 1,'role' => 'admin']) === $sodium);
check('admin with 2FA passes', admin_2fa_enrollment_required(['id' => 2,'role' => 'admin']) === false);
check('operator without 2FA is not forced', admin_2fa_enrollment_required(['id' => 3,'role' => 'operator','totp_enabled_at' => null]) === false);
$GLOBALS['_settings_cache']['admin_2fa_required'] = '0';
$GLOBALS['_settings_cache']['admin_2fa_required'] = '1';
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'] = false;
check('key storage unusable: admin is not locked out', admin_2fa_policy_active() === false && admin_2fa_enrollment_required(['id' => 1,'role' => 'admin']) === false);
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'] = true;
$pdo->exec("ALTER TABLE users RENAME COLUMN totp_enabled_at TO totp_x");
check('2FA state unreadable: fail closed (admin must go to the password page)', admin_2fa_enrollment_required(['id' => 2,'role' => 'admin']) === true);
$pdo->exec("ALTER TABLE users RENAME COLUMN totp_x TO totp_enabled_at");
unset($GLOBALS['FN_TOTP_STORAGE_AVAILABLE']);
check('without totp.php loaded, storage counts as unavailable', totp_storage_available() === false);
$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'] = true;
$GLOBALS['_settings_cache']['admin_2fa_required'] = '0';
check('setting off disables the policy', admin_2fa_enrollment_required(['id' => 1,'role' => 'admin']) === false);
$GLOBALS['_settings_cache']['admin_2fa_required'] = '1';
$auth = file_get_contents("$root/app/core/auth.php");
check('require_login redirects to the password page but lets session pings through', src_has($auth,"['password','keepalive','session-status','update-database']") && src_has($auth,"t('admin_2fa_unavailable')") && src_has($auth,"t('admin_2fa_required_message')"));
check('admins cannot turn 2FA off while required',src_has(file_get_contents("$root/app/views/password.php"),"t('admin_2fa_cannot_disable')"));
check('settings page has the admin 2FA switch',src_has(file_get_contents("$root/app/views/settings.php"),'name="admin_2fa_required"'));
exit($fail === 0 ? 0 : 1);
