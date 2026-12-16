<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
class TotpFlowStatement extends PDOStatement
{
    private mixed $result = false;
    private int $affected = 0;
    public function __construct(private TotpFlowPDO $db, private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $r = $this->db->run($this->sql, $params ?? []);
        $this->result = $r['result'] ?? false;
        $this->affected = $r['affected'] ?? 0;
        return true;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->result;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return is_array($this->result) ? (array_values($this->result)[$column] ?? false) : $this->result;
    }
    public function rowCount(): int
    {
        return $this->affected;
    }
}
class TotpFlowPDO extends PDO
{
    public array $user;
    public array $failures = [];
    public array $devices = [];
    public bool $transaction = false;
    public function __construct()
    {
        $this->user = ['id' => 1,'login' => 'totp-user','display_name' => 'TOTP User','password_hash' => password_hash('CorrectPassword123', PASSWORD_DEFAULT),'role' => 'admin','active' => 1,'must_change_pw' => 0,'language' => 'en','deleted_at' => null,'locked_until' => null,'totp_enabled_at' => '2026-11-18 00:00:00','totp_secret_enc' => null,'totp_last_step' => null];
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new TotpFlowStatement($this, $query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $s = new TotpFlowStatement($this, $query);
        $s->execute();
        return $s;
    }
    public function exec(string $statement): int|false
    {
        return 0;
    }
    public function beginTransaction(): bool
    {
        $this->transaction = true;
        return true;
    }
    public function commit(): bool
    {
        $this->transaction = false;
        return true;
    }
    public function rollBack(): bool
    {
        $this->transaction = false;
        return true;
    }
    public function inTransaction(): bool
    {
        return $this->transaction;
    }
    public function run(string $sql, array $p): array
    {
        if (str_starts_with($sql, 'SELECT * FROM users WHERE login=?')) {
            return ['result' => ($this->user['login'] === $p[0] ? $this->user : false)];
        }
        // 2.13.1 (login_attempt_key): does a user have this login?
        if (str_starts_with($sql, 'SELECT 1 FROM users WHERE login=?')) {
            return ['result' => ($this->user['login'] === $p[0] ? [1] : false)];
        }
        if (src_has($sql, 'SELECT id,login,display_name,role,active,must_change_pw,language,totp_secret_enc,totp_last_step FROM users')) {
            return ['result' => ((int)$this->user['id'] === (int)$p[0] ? $this->user : false)];
        }
        if (str_starts_with($sql, 'SELECT id FROM trusted_devices')) {
            foreach ($this->devices as $d) {
                if ($d['user_id'] === (int)$p[0] && hash_equals($d['token_hash'], (string)$p[1]) && $d['expires'] > time()) {
                    return ['result' => $d['id']];
                }
            }return ['result' => false];
        }
        if (str_starts_with($sql, 'SELECT COUNT(*) FROM login_attempts')) {
            $count = 0;
            foreach ($this->failures as $f) {
                $match = true;
                if (src_has($sql, 'ip=? AND login=?')) {
                    $match = $f['ip'] === $p[0] && $f['login'] === $p[1];
                } elseif (src_has($sql, 'ip=?')) {
                    $match = $f['ip'] === $p[0];
                } elseif (src_has($sql, 'login=?')) {
                    $match = $f['login'] === $p[0];
                }if ($match) {
                    $count++;
                }
            }return ['result' => $count];
        }
        if (str_starts_with($sql, 'SELECT MAX(UNIX_TIMESTAMP(created_at))')) {
            return ['result' => time()];
        }
        if (str_starts_with($sql, 'INSERT INTO login_attempts')) {
            $this->failures[] = ['ip' => $p[0],'login' => $p[1],'success' => (int)$p[2]];
            return ['affected' => 1];
        }
        if (str_starts_with($sql, 'DELETE FROM login_attempts WHERE ip=?')) {
            $this->failures = array_values(array_filter($this->failures, fn ($f) => !($f['ip'] === $p[0] && $f['login'] === $p[1] && $f['success'] === 0)));
            return ['affected' => 1];
        }
        if (str_starts_with($sql, 'UPDATE users SET totp_last_step=?')) {
            if ($this->user['totp_last_step'] === null || (int)$this->user['totp_last_step'] < (int)$p[0]) {
                $this->user['totp_last_step'] = (int)$p[0];
                return ['affected' => 1];
            }return ['affected' => 0];
        }
        if (str_starts_with($sql, 'INSERT INTO trusted_devices')) {
            $this->devices[] = ['id' => count($this->devices) + 1,'user_id' => (int)$p[0],'token_hash' => (string)$p[1],'expires' => (int)$p[2]];
            return ['affected' => 1];
        }
        if (str_starts_with($sql, 'UPDATE trusted_devices SET last_used_at')) {
            return ['affected' => 1];
        }
        if (str_starts_with($sql, 'UPDATE users SET failed_logins=0')) {
            return ['affected' => 1];
        }
        if (str_starts_with($sql, 'UPDATE users SET language=')) {
            return ['affected' => 1];
        }
        if (str_starts_with($sql, 'INSERT INTO user_sessions') || str_starts_with($sql, 'INSERT INTO history')) {
            return ['affected' => 1];
        }
        return ['affected' => 1];
    }
}
$GLOBALS['totp_flow_db'] = new TotpFlowPDO();
function db(): PDO
{
    return $GLOBALS['totp_flow_db'];
}
function t(string $key, array $vars = []): string
{
    $a = require dirname(__DIR__).'/lang/en.php';
    $v = (string)($a[$key] ?? $key);
    foreach ($vars as $k => $x) {
        $v = str_replace('{'.$k.'}', (string)$x, $v);
    }return $v;
}
function client_ip(): ?string
{
    return '192.0.2.44';
}
function uuidv4(): string
{
    return bin2hex(random_bytes(16));
}
// Mirrors app/core/helpers.php::history_ip_for_storage() (not required here: this test stubs db()
// on purpose, so helpers.php is not loaded). Kept in sync by v127pl22_security_integration_test.php,
// which does load the real helpers.php and exercises the real function.
function history_ip_for_storage(?string $ip): ?string
{
    if ($ip === null || $ip === '') {
        return null;
    }
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return null;
    }
    if (strlen($bin) === 4) {
        $bin[3] = "\0";
    } else {
        for ($i = 8;$i < 16;$i++) {
            $bin[$i] = "\0";
        }
    }
    $t = @inet_ntop($bin);
    return $t === false ? null : $t;
}
function setting(string $key, string $default = ''): string
{
    return $default;
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $s): string
    {
        return strtolower($s);
    }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s): int
    {
        return strlen($s);
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $length = null): string
    {
        return $length === null ? substr($s, $start) : substr($s, $start, $length);
    }
}
// v1.4.1: a temporary key, never the installation's storage/secrets/totp.key
$fnTotpTmp = sys_get_temp_dir().'/fnc-totp-login-'.getmypid().'-'.bin2hex(random_bytes(4));
define('FN_TEST_TOTP_KEY_PATH', $fnTotpTmp.'/secrets/totp.key');
require dirname(__DIR__).'/app/core/totp.php';
require dirname(__DIR__).'/app/core/auth.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/130 Windows';
$db = $GLOBALS['totp_flow_db'];
$secret = totp_generate_secret();
$db->user['totp_secret_enc'] = totp_encrypt_secret($secret);
$_SESSION = [];
$_COOKIE = [];
$error = attempt_login('totp-user', 'CorrectPassword123');
if ($error !== null || empty($_SESSION['pending_2fa']) || !empty($_SESSION['uid'])) {
    throw new RuntimeException('Password step did not create an unauthenticated pending 2FA session.');
}
$code = totp_code($secret, (int)floor(time() / 30));
if (!totp_verify_pending_login($code, true)) {
    throw new RuntimeException('Valid TOTP code did not complete login.');
}
if ((int)($_SESSION['uid'] ?? 0) !== 1 || count($db->devices) !== 1 || empty($_COOKIE[totp_trusted_cookie_name()])) {
    throw new RuntimeException('Successful 2FA did not authenticate and trust the device.');
}
if (abs($db->devices[0]['expires'] - time() - 2592000) > 2) {
    throw new RuntimeException('Trusted device expiry is not 30 days.');
}
// The same user and valid cookie bypass the second-factor prompt.
$_SESSION = [];
$error = attempt_login('totp-user', 'CorrectPassword123');
if ($error !== null || (int)($_SESSION['uid'] ?? 0) !== 1 || isset($_SESSION['pending_2fa'])) {
    throw new RuntimeException('A valid trusted-device cookie did not bypass the code prompt.');
}
$last = (int)$db->user['totp_last_step'];
if (totp_verify_pending_login($code, false)) {
    throw new RuntimeException('Replay of an already accepted TOTP step was accepted.');
}
// The stored token is bound to its user and expiry.
$token = (string)$_COOKIE[totp_trusted_cookie_name()];
$_SESSION = [];
$db->user['id'] = 2;
$db->user['login'] = 'other-user';
$error = attempt_login('other-user', 'CorrectPassword123');
if ($error !== null || empty($_SESSION['pending_2fa']) || !empty($_SESSION['uid'])) {
    throw new RuntimeException('A trusted-device cookie belonging to another user bypassed 2FA.');
}
$db->user['id'] = 1;
$db->user['login'] = 'totp-user';
$db->devices[0]['expires'] = time() - 1;
$_SESSION = [];
$error = attempt_login('totp-user', 'CorrectPassword123');
if ($error !== null || empty($_SESSION['pending_2fa'])) {
    throw new RuntimeException('An expired trusted device bypassed 2FA.');
}
$_SESSION['pending_2fa'] = ['user_id' => 1,'started_at' => time() - 301,'attempts' => 0,'login' => 'totp-user'];
if (totp_verify_pending_login($code, false) !== false || isset($_SESSION['pending_2fa'])) {
    throw new RuntimeException('Expired pending 2FA session was accepted.');
}
// Five failed TOTP submissions use the existing login_attempts throttle.
$_SESSION = [];
$db->failures = [];
for ($i = 0;$i < 5;$i++) {
    login_attempt_record('192.0.2.44', 'totp-user', false);
}
$error = attempt_login('totp-user', 'CorrectPassword123');
if (!is_string($error) || $error === '') {
    throw new RuntimeException('Five failed second-factor attempts did not trigger login throttling.');
}
// SEC-01: re-entering the correct password while 2FA is still pending must not clear the login_attempts failure
// counter used to throttle TOTP brute-forcing. The counter is cleared only on a COMPLETE sign-in (password AND,
// when enabled, the second factor) -- otherwise an attacker who knows the password can "reset" the 2FA throttle
// indefinitely by re-submitting it between short bursts of guessed codes.
$_SESSION = [];
$db->failures = [['ip' => '192.0.2.44','login' => 'totp-user','success' => 0],['ip' => '192.0.2.44','login' => 'totp-user','success' => 0],['ip' => '192.0.2.44','login' => 'totp-user','success' => 0]];
$error = attempt_login('totp-user', 'CorrectPassword123');
if ($error !== null || empty($_SESSION['pending_2fa'])) {
    throw new RuntimeException('SEC-01 setup: password step did not create a pending 2FA session.');
}
if (count(array_filter($db->failures, fn ($f) => $f['success'] === 0)) !== 3) {
    throw new RuntimeException('SEC-01 regression: re-entering the correct password cleared the pending-2FA failure counter.');
}
$nextStep = (int)$db->user['totp_last_step'] + 1;
$code2 = totp_code($secret, $nextStep);
if (!totp_verify_pending_login($code2, false)) {
    throw new RuntimeException('SEC-01 setup: a valid TOTP code did not complete the sign-in.');
}
if (count(array_filter($db->failures, fn ($f) => $f['success'] === 0)) !== 0) {
    throw new RuntimeException('SEC-01: failures were not cleared after a COMPLETE sign-in (password + 2FA).');
}
// A user without TOTP still logs in exactly through the password path.
$db->user['totp_enabled_at'] = null;
$db->user['totp_secret_enc'] = null;
$db->failures = [];
$_SESSION = [];
$_COOKIE = [];
$error = attempt_login('totp-user', 'CorrectPassword123');
if ($error !== null || (int)($_SESSION['uid'] ?? 0) !== 1) {
    throw new RuntimeException('Login without TOTP changed behavior.');
}
$path = totp_secret_key_path();
if (!str_starts_with($path, sys_get_temp_dir())) {
    throw new RuntimeException('test key path is not temporary');
}if (is_file($path)) {
    unlink($path);
}if (is_dir(dirname($path))) {
    rmdir(dirname($path));
}@rmdir(dirname(dirname($path)));
echo "PASS login flow: password gate, TOTP success, trusted cookie, cross-user/expired cookie rejection, replay, expiry, 5-failure throttle, SEC-01 failure-counter timing, no-2FA compatibility\n";
