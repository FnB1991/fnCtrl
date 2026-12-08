<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// F-09: a single account hammered from many different IPs (so neither the 5-failures/IP+login pair block nor
// the 20-failures/IP block ever trips) used to get nothing stronger than a delay capped at 5 seconds, however
// many thousands of attempts came in. 50+ failures against one account in 15 minutes, regardless of source IP,
// must now hard-block that account's login the same way the IP-based cases are blocked.

class BfStatement extends PDOStatement
{
    private array $rows = [];
    private int $cursor = 0;
    public function __construct(private BfPDO $db, private string $sql)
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
class BfPDO extends PDO
{
    /** @var array<int, array{ip:string, login:string, success:int, ts:int}> */
    public array $attempts = [];
    public function __construct()
    {
    }
    public function prepare(string $q, array $opts = []): PDOStatement|false
    {
        return new BfStatement($this, $q);
    }
    public function exec(string $statement): int|false
    {
        return 0;
    } // login_attempt_cleanup()'s DELETE ... INTERVAL 30 DAY
    public function run(string $q, array $p): array
    {
        $q = preg_replace('/\s+/', ' ', trim($q));
        if (str_starts_with($q, 'DELETE FROM login_attempts') && !src_has($q, 'ip=')) {
            return [];
        } // cleanup
        if (str_starts_with($q, 'DELETE FROM login_attempts WHERE ip=? AND login=?')) {
            $this->attempts = array_values(array_filter($this->attempts, fn ($a) => !($a['ip'] === $p[0] && $a['login'] === $p[1])));
            return [];
        }
        if (str_starts_with($q, 'INSERT INTO login_attempts')) {
            $this->attempts[] = ['ip' => $p[0], 'login' => $p[1], 'success' => (int)$p[2], 'ts' => time()];
            return [];
        }
        if (str_starts_with($q, 'INSERT INTO history')) {
            return [];
        } // login_security_history
        if (str_starts_with($q, 'SELECT COUNT(*) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND ip=? AND login=?')) {
            $n = 0;
            foreach ($this->attempts as $a) {
                if ($a['success'] === 0 && $a['ip'] === $p[0] && $a['login'] === $p[1]) {
                    $n++;
                }
            }
            return [['COUNT(*)' => $n]];
        }
        if (str_starts_with($q, 'SELECT COUNT(*) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND ip=?')) {
            $n = 0;
            foreach ($this->attempts as $a) {
                if ($a['success'] === 0 && $a['ip'] === $p[0]) {
                    $n++;
                }
            }
            return [['COUNT(*)' => $n]];
        }
        if (str_starts_with($q, 'SELECT COUNT(*) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND login=?')) {
            $n = 0;
            foreach ($this->attempts as $a) {
                if ($a['success'] === 0 && $a['login'] === $p[0]) {
                    $n++;
                }
            }
            return [['COUNT(*)' => $n]];
        }
        if (str_starts_with($q, 'SELECT MAX(UNIX_TIMESTAMP(created_at)) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND login=?')) {
            $last = null;
            foreach ($this->attempts as $a) {
                if ($a['success'] === 0 && $a['login'] === $p[0]) {
                    $last = max($last ?? 0, $a['ts']);
                }
            }
            return [['x' => $last]];
        }
        if (str_starts_with($q, 'SELECT * FROM users WHERE login=?')) {
            return [];
        } // no such user either way
        return [];
    }
}
function db(): PDO
{
    return $GLOBALS['bf_db'];
}
function setting(string $k, string $d = ''): string
{
    return $d;
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $id = null): string
{
    return 'history';
}
function client_ip(): ?string
{
    return $GLOBALS['bf_ip'] ?? '127.0.0.1';
}
function t(string $k, array $v = []): string
{
    $m = $k;
    foreach ($v as $kk => $vv) {
        $m .= " [$kk=$vv]";
    } return $m;
}
function uuidv4(): string
{
    return 'test-uuid';
}
function history_ip_for_storage(?string $ip): ?string
{
    return $ip;
}

require dirname(__DIR__) . '/app/core/auth.php';

$GLOBALS['bf_db'] = new BfPDO();
$login = 'victim@example.com';
$fail = 0;
// Record 50 failures spread across 50 different IPs: never 5 on one IP+login pair, never 20 on one IP, so only
// the new account-wide check can be responsible for blocking. The block is checked against counts recorded
// BEFORE the current attempt (same as the existing IP/pair checks), so these 50 calls themselves must all go
// through as ordinary wrong-password responses -- the block only applies starting with the 51st.
for ($i = 0; $i < 50; $i++) {
    $GLOBALS['bf_ip'] = "10.0.0.$i";
    $msg = attempt_login($login, 'wrong-password-' . $i);
    if ($msg !== null && str_starts_with($msg, 'login_rate_blocked')) {
        $fail++;
    }
}
if ($fail > 0) {
    throw new RuntimeException("FAIL: got blocked before all 50 account-wide failures were even recorded ($fail early blocks)");
}

// The 51st attempt, from yet another brand-new IP, must now be hard-blocked -- the block is on the account,
// not on any one IP, which is exactly the gap F-09 identified (a distributed attack was only ever delayed by
// a few seconds, however many attempts it made, as long as no single IP crossed its own threshold).
$GLOBALS['bf_ip'] = '10.0.0.50';
$msg = attempt_login($login, 'wrong-password-50');
if ($msg === null || !str_starts_with($msg, 'login_rate_blocked')) {
    throw new RuntimeException('FAIL: 51st account-wide failure (spread across 51 different IPs) did not trigger a hard block, got: ' . var_export($msg, true));
}

// And a subsequent attempt, still from a brand-new IP, must also be blocked (the block is on the account).
$GLOBALS['bf_ip'] = '10.0.0.51';
$msg2 = attempt_login($login, 'wrong-password-51');
if ($msg2 === null || !str_starts_with($msg2, 'login_rate_blocked')) {
    throw new RuntimeException('FAIL: account-wide block did not hold for a subsequent attempt from yet another new IP');
}

echo "ok v170_login_bruteforce (account-wide 50-failure hard block across many IPs)\n";
