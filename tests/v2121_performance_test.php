<?php

declare(strict_types=1);
/*
 * 2.12.1 (PERF-01 to PERF-05): the per-installation cache files, the remembered "column exists" answers, the throttled
 * session write, the Shipments list query shape, the Dashboard rankings cache and the session timer in the browser.
 * The list's results were compared row by row with 2.12.0 on MariaDB 11.8 with 20,000 shipments (15 filter and page
 * combinations and 4 CSV exports, identical); this file pins the pieces so they do not drift back.
 */
require __DIR__ . '/_harness.php';
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);

/** Records every statement; information_schema answers "exists" for the columns in $exists. */
final class PerfRecordingPdo extends PDO
{
    /** @var list<string> */
    public array $sql = [];
    /** @var list<string> */
    public array $exists = ['shipments.planned_pickup_date'];
    public function __construct()
    {
    }
    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : null;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->sql[] = $query;
        return new PerfRecordingStatement($this);
    }
}
final class PerfRecordingStatement extends PDOStatement
{
    private bool $hit = false;
    public function __construct(private PerfRecordingPdo $pdo)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->hit = in_array(implode('.', $params ?? []), $this->pdo->exists, true);
        return true;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return $this->hit ? 1 : false;
    }
}
$GLOBALS['perf_pdo'] = new PerfRecordingPdo();
$GLOBALS['CONFIG'] = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'fn_a']];
function db(): PDO
{
    return $GLOBALS['perf_pdo'];
}
require_once $root . '/app/core/cache.php';
$GLOBALS['FN_CACHE_DIR'] = sys_get_temp_dir() . '/fn-cache-test-' . bin2hex(random_bytes(6));
$dir = $GLOBALS['FN_CACHE_DIR'];

// ---------------------------------------------------------------- cache files
check('a missing entry is a miss', fn_cache_get('dashboard_top', 300) === null);
fn_cache_put('dashboard_top', ['customers' => [['company' => 'A']], 'carriers' => []]);
check('an entry is read back while it is younger than its age limit', fn_cache_get('dashboard_top', 300) === ['customers' => [['company' => 'A']], 'carriers' => []]);
check('the folder is created with 0750 and the file with 0640', (fileperms($dir) & 0777) === 0750 && (fileperms($dir . '/dashboard_top.json') & 0777) === 0640);
touch($dir . '/dashboard_top.json', time() - 301);
clearstatcache();
check('an entry older than its age limit is a miss', fn_cache_get('dashboard_top', 300) === null);
fn_cache_put('a/../../x', 1);
fn_cache_put('UPPER', 1);
check('a key outside [a-z0-9_-] is never written or read', fn_cache_get('a/../../x', 300) === null && !file_exists($dir . '/UPPER.json') && glob($dir . '/*.tmp') === []);
file_put_contents($dir . '/broken.json', '{not json');
check('a damaged file is a miss, not an error', fn_cache_get('broken', 300) === null);
fn_cache_put('db_columns', ['x.y' => true]);
fn_cache_forget();
check('fn_cache_forget() removes every entry', glob($dir . '/*.json') === []);

// ---------------------------------------------------------------- PERF-04: remembered schema facts
require_once $root . '/app/core/helpers.php';
$pdo = $GLOBALS['perf_pdo'];
$countSchema = static fn (): int => count(array_filter($pdo->sql, static fn (string $q): bool => str_contains($q, 'information_schema')));
check('first request: an existing column is looked up once', db_column_exists('shipments', 'planned_pickup_date') && $countSchema() === 1);
$stored = (array)fn_cache_get('db_columns', FN_DB_COLUMNS_CACHE_SECONDS);
check('the answer "exists" is stored for the next requests, with the database it describes', ($stored['columns'] ?? null) === ['shipments.planned_pickup_date' => true] && $stored['scope'] === db_column_cache_scope());
check('a missing column is looked up and NOT stored', !db_column_exists('shipments', 'not_there') && $countSchema() === 2 && ((array)fn_cache_get('db_columns', 86400))['columns'] === ['shipments.planned_pickup_date' => true]);
$scopeA = db_column_cache_scope();
$GLOBALS['CONFIG']['db']['name'] = 'fn_b';
check('another database gets another scope, so the stored list does not apply to it', $scopeA !== null && db_column_cache_scope() !== $scopeA);
$GLOBALS['CONFIG']['db']['name'] = 'fn_a';
check('the migration runner and the restore clear the cache', src_has((string)src_function((string)file_get_contents($root . '/app/core/migrations.php'), 'run_pending_migrations'), 'fn_cache_forget();') && src_has((string)src_function((string)file_get_contents($root . '/app/core/restore.php'), 'restore_database'), 'fn_cache_forget();'));

// ---------------------------------------------------------------- PERF-02: session write at most once a minute
$auth = (string)file_get_contents($root . '/app/core/auth.php');
$reg = (string)src_function($auth, 'enforce_session_registration');
check('last_seen_at is written only when FN_SESSION_SEEN_WRITE_SECONDS have passed', src_has($reg, 'if (time() - $seenAt >= FN_SESSION_SEEN_WRITE_SECONDS) {') && src_has($auth, 'const FN_SESSION_SEEN_WRITE_SECONDS = 60;'));
check('the revocation check still reads user_sessions on every request', src_pos($reg, 'SELECT user_id,session_version FROM user_sessions WHERE session_hash=?') !== false && src_pos($reg, 'SELECT user_id,session_version') < src_pos($reg, 'FN_SESSION_SEEN_WRITE_SECONDS'));

// ---------------------------------------------------------------- PERF-01: Shipments list
$list = (string)file_get_contents($root . '/app/views/shipments.php');
check('the list no longer groups the joined window before LIMIT', !src_has($list, 'GROUP BY s.sh') && !src_has($list, 'LEFT JOIN shipment_refs'));
check('references are read per returned row; a reference search is an EXISTS', src_has($list, 'FROM shipment_refs r WHERE r.sh=s.sh AND r.active=1) crns FROM shipments s') && src_has($list, 'OR EXISTS (SELECT 1 FROM shipment_refs r WHERE r.sh=s.sh AND r.active=1 AND (r.crn LIKE ?'));
check('the page count reads the shipments table only', src_has($list, "\$countSql = 'SELECT COUNT(*) FROM shipments s'.substr(\$sql, strlen(\$shipmentsSelect));"));

// ---------------------------------------------------------------- PERF-05: Dashboard rankings
$dash = (string)file_get_contents($root . '/app/views/dashboard.php');
check('the 90-day rankings come from the cache for FN_DASHBOARD_TOP_CACHE_SECONDS (300)', src_has($dash, "fn_cache_get('dashboard_top', FN_DASHBOARD_TOP_CACHE_SECONDS)") && FN_DASHBOARD_TOP_CACHE_SECONDS === 300);
check('the live counters are not cached', src_pos($dash, 'GROUP BY loading_status') < src_pos($dash, "fn_cache_get('dashboard_top'"));

// ---------------------------------------------------------------- PERF-03: session timer
$js = (string)file_get_contents($root . '/public/assets/app.js');
check('a visible tab asks once a minute, every 12 s only near the warning', src_has($js, 'const interval = estimate > warningLead + 60 ? 60000 : 12000;') && src_has($js, 'if (!document.hidden && now - lastStatus > interval) {'));
check('the answer is shared with the other tabs and a tab asks again when it becomes visible', src_has($js, "broadcast('status', { last_activity: last, remaining_seconds: serverRemaining });") && src_has($js, "m.type === 'status'") && src_has($js, "document.addEventListener('visibilitychange'"));
check('a hidden tab still checks when its own estimate runs out', src_has($js, "if (remaining <= 0) {\n      await checkServer();"));

// ---------------------------------------------------------------- PERF-06: licence cron spread over the minute
$cron = (string)file_get_contents($root . '/bin/fncontrol-license-check.php');
check('the licence cron waits a fixed per-installation offset before bootstrap', src_has($cron, 'sleep(crc32(dirname(__DIR__)) % FN_LICENSE_CRON_SPREAD_SECONDS);') && src_pos($cron, 'sleep(crc32(') < src_pos($cron, "require dirname(__DIR__).'/app/core/bootstrap.php';") && src_has($cron, 'const FN_LICENSE_CRON_SPREAD_SECONDS = 45;'));
check('--no-delay and a terminal skip the wait', src_has($cron, "!in_array('--no-delay', \$argvList, true) && !\$interactive"));
$t0 = microtime(true);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/fncontrol-license-check.php') . ' --no-delay </dev/null 2>/dev/null', $o, $c);
check('--no-delay returns at once', microtime(true) - $t0 < 10);

// ---------------------------------------------------------------- PERF-07: Argon2id cost
if (!function_exists('fn_password_hash')) {
    require_once $root . '/app/core/passwords.php';
}
if (defined('PASSWORD_ARGON2ID')) {
    $h = fn_password_hash('Correct-Horse-2026');
    check('new hashes use the OWASP minimum (m=19456, t=2, p=1)', str_starts_with($h, '$argon2id$v=19$m=19456,t=2,p=1$') && password_verify('Correct-Horse-2026', $h));
    check('a hash with PHP\'s default cost is re-hashed at the next sign-in', fn_password_needs_rehash(password_hash('x', PASSWORD_ARGON2ID)));
    check('a current hash is not', !fn_password_needs_rehash($h));
}

foreach (glob($dir . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($dir);
fn_harness_finish('v2121_performance');
