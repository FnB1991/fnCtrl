<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
class SessionTestRedirect extends RuntimeException
{
}
class SessionFakeStatement extends PDOStatement
{
    private array $rows = [];
    private int $cursor = 0;
    public function __construct(private SessionFakePDO $db, private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->rows = $this->db->run($this->sql, $params ?? []);
        $this->cursor = 0;
        return true;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $orientation = PDO::FETCH_ORI_NEXT, int $offset = 0): mixed
    {
        return $this->rows[$this->cursor++] ?? false;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        $r = $this->rows[0] ?? null;
        return $r === null ? false : (array_values($r)[$column] ?? false);
    }
}
class SessionFakePDO extends PDO
{
    public array $user;
    public array $sessions = [];
    public ?array $throwOn = null;
    public function __construct(array $user, int $version)
    {
        $this->user = $user;
        $this->sessions[hash('sha256', session_id())] = ['user_id' => $user['id'],'session_version' => $version];
    }
    public function prepare(string $q, array $opts = []): PDOStatement|false
    {
        return new SessionFakeStatement($this, $q);
    }
    public function run(string $q, array $p): array
    {
        $q = preg_replace('/\s+/', ' ', trim($q));
        if ($this->throwOn !== null && str_starts_with($q, $this->throwOn['prefix'])) {
            $ex = new PDOException($this->throwOn['message']);
            $ex->errorInfo = [$this->throwOn['sqlstate'],$this->throwOn['driver_code'],$this->throwOn['message']];
            throw $ex;
        }if (str_starts_with($q, 'SELECT id,login,display_name,role,active,must_change_pw,language FROM users')) {
            return [$this->user];
        }if (str_starts_with($q, 'SELECT user_id,session_version FROM user_sessions')) {
            $r = $this->sessions[(string)$p[0]] ?? null;
            return $r ? [$r] : [];
        }if (str_starts_with($q, 'DELETE FROM user_sessions')) {
            unset($this->sessions[(string)$p[0]]);
            return [];
        }if (str_starts_with($q, 'UPDATE user_sessions')) {
            if (isset($this->sessions[(string)$p[0]])) {
                $this->sessions[(string)$p[0]]['last_seen_at'] = 'updated';
            }return [];
        }return [];
    }
}
function db(): PDO
{
    return $GLOBALS['session_db'];
}
function setting(string $k, string $d = ''): string
{
    return (string)($GLOBALS['session_settings'][$k] ?? $d);
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $id = null): string
{
    return 'history';
}
function client_ip(): ?string
{
    return '127.0.0.1';
}
function t(string $k, array $v = []): string
{
    return $k;
}
function redirect(string $url): never
{
    throw new SessionTestRedirect($url);
}
function h(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
$case = $argv[1] ?? 'all';
function test_session_case(string $case): void
{
    $id = in_array($case, ['admin_bypass','maintenance_gate_admin_bypass'], true) ? 1 : 2;
    $role = $id === 1 ? 'admin' : 'operator';
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION = ['uid' => $id,'login_at' => time(),'last_activity' => time(),'session_registered' => 1,'session_version' => 1,'lang' => 'en'];
    $GLOBALS['session_settings'] = ['maintenance_session_version' => '2','maintenance_mode' => '1'];
    $GLOBALS['session_db'] = new SessionFakePDO(['id' => $id,'login' => $role,'display_name' => $role,'role' => $role,'active' => 1,'must_change_pw' => 0,'language' => 'en'], 1);
    require dirname(__DIR__).'/app/core/auth.php';
    if ($case === 'missing_session_row') {
        $GLOBALS['session_db']->sessions = [];
    }
    // A-05: a genuine DB failure (not the user_sessions table being absent on a pre-1.1.1 install) must
    // never be swallowed into "the session is fine" — fn_unavailable_response() is not loaded in this
    // standalone test (only auth.php is required), so enforce_session_registration() re-throws instead.
    if ($case === 'db_outage_fail_closed') {
        $GLOBALS['session_db']->throwOn = ['prefix' => 'SELECT user_id,session_version FROM user_sessions','sqlstate' => 'HY000','driver_code' => 2006,'message' => 'MySQL server has gone away'];
    }
    if ($case === 'db_outage_migration_pending') {
        $GLOBALS['session_db']->throwOn = ['prefix' => 'SELECT user_id,session_version FROM user_sessions','sqlstate' => '42S02','driver_code' => 1146,'message' => "Table 'cmrweb.user_sessions' doesn't exist"];
    }
    if ($case === 'operator_epoch_revoked_ajax') {
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'fetch';
        register_shutdown_function(static function () {
            echo 'STATUS='.http_response_code();
        });
    }
    if (str_starts_with($case, 'maintenance_gate_')) {
        $_SERVER['SCRIPT_NAME'] = $case === 'maintenance_gate_direct_page' ? '/public/download-backup.php' : '/public/index.php';
        $_GET = ['p' => 'users'];
        if ($case === 'maintenance_gate_json_503') {
            $_SERVER['HTTP_X_REQUESTED_WITH'] = 'fetch';
            register_shutdown_function(static function () {
                echo 'STATUS='.http_response_code();
            });
        }
    }
    if ($case === 'db_outage_fail_closed') {
        $threw = false;
        try {
            enforce_session_registration();
        } catch (PDOException $e) {
            $threw = true;
        }if (!$threw) {
            throw new RuntimeException('A real DB failure during the session check must not be silently treated as "session is fine"');
        }if (empty($_SESSION['uid'])) {
            throw new RuntimeException('The session itself is left untouched (not destroyed): the global 503 handler in bootstrap.php is what blocks the request, not a session wipe');
        }echo 'PASS '.$case."\n";
        return;
    }
    if ($case === 'db_outage_migration_pending') {
        enforce_session_registration();
        if (empty($_SESSION['uid'])) {
            throw new RuntimeException('A pending 1.1.1 migration (table absent) must still let the request through, same as before A-05');
        }echo 'PASS '.$case."\n";
        return;
    }
    $redirected = '';
    if (str_starts_with($case, 'maintenance_gate_')) {
        try {
            enforce_maintenance_access();
        } catch (SessionTestRedirect $e) {
            $redirected = $e->getMessage();
        }
    } else {
        try {
            enforce_session_registration();
        } catch (SessionTestRedirect $e) {
            $redirected = $e->getMessage();
        }
    }
    if ($case === 'maintenance_gate_direct_page') {
        if ($redirected !== 'login.php?maintenance=1') {
            throw new RuntimeException('Non-Admin direct PHP pages must be gated during maintenance');
        }echo 'PASS '.$case."\n";
        return;
    }
    if ($case === 'maintenance_gate_redirect') {
        if ($redirected !== 'login.php?maintenance=1') {
            throw new RuntimeException('Non-Admin must be redirected to the maintenance login screen');
        }echo 'PASS '.$case."\n";
        return;
    }
    if ($case === 'maintenance_gate_admin_bypass') {
        if (empty($_SESSION['uid'])) {
            throw new RuntimeException('Admin must retain access during maintenance');
        }echo 'PASS '.$case."\n";
        return;
    }
    if ($case === 'admin_bypass') {
        if (empty($_SESSION['uid']) || !isset($GLOBALS['session_db']->sessions[hash('sha256', session_id())])) {
            throw new RuntimeException('Admin session should bypass global revocation');
        }
    } else {
        if ($_SESSION !== [] || $redirected === '') {
            throw new RuntimeException('Non-Admin session should be destroyed and redirected');
        }if (isset($GLOBALS['session_db']->sessions[hash('sha256', session_id())])) {
            throw new RuntimeException('Revoked session registry row should be deleted');
        }
    }
    echo 'PASS '.$case."\n";
}
if ($case === 'all') {
    $cases = ['operator_epoch_revoked','operator_epoch_revoked_ajax','missing_session_row','admin_bypass','maintenance_gate_redirect','maintenance_gate_direct_page','maintenance_gate_admin_bypass','maintenance_gate_json_503','db_outage_fail_closed','db_outage_migration_pending'];
    $fails = [];
    foreach ($cases as $c) {
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($c).' 2>&1', $lines, $code);
        $out = implode("\n", $lines);
        echo $out."\n";
        $lines = [];
        if ($code !== 0 || (in_array($c, ['maintenance_gate_json_503','operator_epoch_revoked_ajax'], true) && (!src_has($out, 'maintenance_unavailable') || !src_has($out, 'STATUS=503')))) {
            $fails[] = $c;
        }
    }echo (count($cases) - count($fails)).'/'.count($cases).' session revocation checks passed'."\n";
    exit($fails ? 1 : 0);
}
test_session_case($case);
