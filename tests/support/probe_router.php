<?php

declare(strict_types=1);
/*
 * Test-only router for PHP's built-in web server (see tests/_harness.php, fn_probe()).
 * It runs the REAL public/index.php, app/core/routes.php, endpoints.php, helpers.php and render.php against an
 * in-memory SQLite database, with the signed-in user, permissions, session and licence state taken from the scenario
 * in the X-Fn-Probe request header. Sign-in, permission and domain functions are replaced by recorders, so a test can
 * check what the front controller did (status, headers, body, and which checks and domain calls ran, in order).
 * Never deployed: tests/ is not part of an installation package.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$scenario = json_decode((string)base64_decode((string)($_SERVER['HTTP_X_FN_PROBE'] ?? '')), true);
if (!is_array($scenario)) {
    http_response_code(400);
    exit('missing scenario');
}
$root = dirname(__DIR__, 2);
$GLOBALS['probe'] = $scenario + ['user' => null, 'perms' => [], 'session' => [], 'features' => [], 'writable' => true, 'returns' => []];
$GLOBALS['probe_trace'] = [];
$traceFile = (string)$scenario['trace_file'];
register_shutdown_function(static function () use ($traceFile): void {
    // 2.10.1: 'dump' => SQL whose first column is read after the request (what the request left in the database)
    if (is_string($GLOBALS['probe']['dump'] ?? null) && isset($GLOBALS['probe_pdo'])) {
        $_SESSION['probe_dump'] = (string)$GLOBALS['probe_pdo']->query($GLOBALS['probe']['dump'])->fetchColumn();
    }
    @file_put_contents($traceFile, json_encode(['calls' => $GLOBALS['probe_trace'], 'session' => $_SESSION ?? []], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
});
function probe_call(string $name, array $args = []): void
{
    $GLOBALS['probe_trace'][] = [$name, $args];
}
function probe_return(string $name, mixed $default): mixed
{
    $r = $GLOBALS['probe']['returns'][$name] ?? $default;
    if (is_array($r) && isset($r['throw'])) {
        $class = $r['throw'];
        throw new $class((string)($r['message'] ?? 'probe'));
    }
    return $r;
}

$_SESSION = $GLOBALS['probe']['session'];
$_SERVER['SCRIPT_NAME'] = '/index.php';
define('FNCONTROL_TEST_BOOTSTRAP', true);
const FN_OUTBOUND_LIMIT = 200;
const FN_ADMIN_ROLE_ONLY = '@admin-role';
final class ScanRequestException extends RuntimeException
{
}
final class BatchLoadException extends RuntimeException
{
    public function __construct(string $m, public readonly array $loaded = [])
    {
        parent::__construct($m);
    }
}

// database: the few tables the endpoints read directly
/** SQLite with the few MariaDB spellings the endpoints use translated (UTC_TIMESTAMP, INTERVAL, INSERT IGNORE, FOR UPDATE). */
final class ProbePdo extends PDO
{
    public static function tr(string $sql): string
    {
        $sql = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql);
        $sql = (string)preg_replace('/\s+FOR UPDATE\b/i', '', $sql);
        $sql = (string)preg_replace('/UTC_TIMESTAMP\(\)\s*-\s*INTERVAL\s+(\d+)\s+(MINUTE|HOUR|DAY)/i', "datetime('now','-$1 $2s')", $sql);
        return str_replace('UTC_TIMESTAMP()', "datetime('now')", $sql);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::tr($query), $options);
    }
    public function exec(string $statement): int|false
    {
        return parent::exec(self::tr($statement));
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return parent::query(self::tr($query));
    }
}
$pdo = new ProbePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT)');
$pdo->exec('CREATE TABLE carriers(id INTEGER PRIMARY KEY, name TEXT, active INT)');
$pdo->exec('CREATE TABLE customers(id INTEGER PRIMARY KEY, company TEXT, street TEXT, postcode_city TEXT, country TEXT, country_iso TEXT, active INT)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, password_hash TEXT)');
$pdo->exec('CREATE TABLE history(id INTEGER PRIMARY KEY, event_id TEXT, ts TEXT, user_login TEXT, sh TEXT, event_type TEXT, previous_value TEXT, new_value TEXT, revision INT, source TEXT, details TEXT, ip_address TEXT)');
foreach ((array)($scenario['db'] ?? []) as $sql) {
    $pdo->exec((string)$sql);
}
function db(): PDO
{
    return $GLOBALS['probe_pdo'];
}
$GLOBALS['probe_pdo'] = $pdo;
putenv('FN_TEST_ERROR_REPORT_FILE=' . $traceFile . '.err'); // the real error summary, written next to the trace

// sign-in and permissions
function current_user(): ?array
{
    return $GLOBALS['probe']['user'];
}
function can(string $perm): bool
{
    probe_call('can', [$perm]);
    return in_array($perm, (array)$GLOBALS['probe']['perms'], true);
}
function require_login(): array
{
    probe_call('require_login');
    $u = current_user();
    if (!$u) {
        header('Location: login.php');
        exit;
    }
    return $u;
}
function require_perm(string $perm): array
{
    probe_call('require_perm', [$perm]);
    $u = require_login();
    $ok = $perm === FN_ADMIN_ROLE_ONLY ? (($u['role'] ?? '') === 'admin' && in_array($perm, (array)$GLOBALS['probe']['perms'], true)) : in_array($perm, (array)$GLOBALS['probe']['perms'], true);
    if (!$ok) {
        http_response_code(403);
        echo 'forbidden:' . $perm;
        exit;
    }
    return $u;
}
function license_feature(string $f): bool
{
    return (bool)($GLOBALS['probe']['features'][$f] ?? true);
}
function license_writable(): bool
{
    return (bool)$GLOBALS['probe']['writable'];
}

// domain functions: recorded, answer from the scenario
function get_shipment(string $sh): ?array
{
    probe_call('get_shipment', [$sh]);
    return probe_return('get_shipment', ['sh' => $sh]);
}
function loading_pending_rows(string $q): array
{
    probe_call('loading_pending_rows', [$q]);
    return probe_return('loading_pending_rows', []);
}
function loading_pending_count(string $q): int
{
    return (int)probe_return('loading_pending_count', 0);
}
function pallet_scan_record(PDO $pdo, string $sh, string $code, string $source, string $eventId, string $login): array
{
    probe_call('pallet_scan_record', [$sh, $code, $source, $eventId, $login]);
    return probe_return('pallet_scan_record', ['ok' => true]);
}
function pallet_scan_record_group(PDO $pdo, array $shs, string $code, string $source, string $eventId, string $login): array
{
    probe_call('pallet_scan_record_group', [$shs, $code, $source, $eventId, $login]);
    return probe_return('pallet_scan_record_group', ['ok' => true]);
}
function pallet_scan_reset(PDO $pdo, string $sh, string $login): int
{
    probe_call('pallet_scan_reset', [$sh, $login]);
    return (int)probe_return('pallet_scan_reset', 1);
}
function pallet_scan_reset_group(PDO $pdo, array $shs, string $login): int
{
    probe_call('pallet_scan_reset_group', [$shs, $login]);
    return (int)probe_return('pallet_scan_reset_group', 2);
}
function mark_loaded(string $sh, array $d, ?string $eventId = null, ?callable $inTransaction = null): void
{
    probe_call('mark_loaded', [$sh, $d]);
    probe_return('mark_loaded', null);
}
function mark_loaded_batch(array $shList, array $d, ?callable $inTransaction = null): array
{
    probe_call('mark_loaded_batch', [$shList, $d]);
    return probe_return('mark_loaded_batch', ['event_id' => 'e', 'loaded' => $shList]);
}
function customer_nominatim_pause_remaining(): int
{
    return (int)probe_return('customer_nominatim_pause_remaining', 0);
}
function customer_bulk_verify_batch(int $limit, int $after, bool $cli): array
{
    probe_call('customer_bulk_verify_batch', [$limit, $after]);
    return probe_return('customer_bulk_verify_batch', ['processed' => 0, 'done' => true]);
}
// 2.9.0: loading photos are off in these scenarios
const LOADING_PHOTOS_MAX = 5;
function loading_photos_enabled(): bool
{
    return false;
}
function shipment_file_uploads(array $files, string $field, string $kind, int $max): array
{
    return [];
}
function shipment_file_store(string $sh, string $kind, array $uploads, string $login): array
{
    return [];
}
// 2.10.0: staged loading photos (none in these scenarios)
function shipment_file_stage(string $sh, string $kind, array $uploads): array
{
    return [];
}
function shipment_file_commit(PDO $pdo, string $sh, string $kind, array $staged, string $login): array
{
    return [];
}
function shipment_file_discard(array $staged): void
{
}
function cmr_pdf(string $sh, int $onlyCopy = 0): never
{
    probe_call('cmr_pdf', [$sh]);
    echo 'pdf';
    exit;
}
// 2.10.1: the multi-CMR PDF (documents.php is not loaded here)
const CMR_MULTI_MAX = 50;
final class ProbePdf
{
    public function output(string $name): void
    {
        probe_call('pdf_output', [$name]);
        echo 'pdf';
    }
}
/** @param list<string> $shs @return array{pdf: ProbePdf, printed: list<string>}|null */
function cmr_pdf_multi(array $shs): ?array
{
    probe_call('cmr_pdf_multi', [$shs]);
    return $shs === [] ? null : ['pdf' => new ProbePdf(), 'printed' => $shs];
}
function labels_pdf(string $sh): never
{
    probe_call('labels_pdf', [$sh]);
    echo 'pdf';
    exit;
}
function calibration_pdf(): never
{
    probe_call('calibration_pdf');
    echo 'pdf';
    exit;
}
function label_test_pdf(): never
{
    probe_call('label_test_pdf');
    echo 'pdf';
    exit;
}
function customer_match_report(array $in): array
{
    probe_call('customer_match_report', [$in]);
    return probe_return('customer_match_report', ['matches' => []]);
}
function customer_verify_with_cache(array $in): array
{
    probe_call('customer_verify_with_cache', [$in, session_status()]);
    return probe_return('customer_verify_with_cache', ['available' => true]);
}

require $root . '/app/core/helpers.php';
require $root . '/app/core/render.php';
require_once $root . '/app/core/loading_group.php'; // 2.11.3: the real group-size guard (pure, no database), not a stub
$GLOBALS['T'] = require $root . '/lang/en.php';
require $root . '/public/index.php';
