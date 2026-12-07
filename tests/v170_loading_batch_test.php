<?php

declare(strict_types=1);
// 2026-11-24 (issue #3): confirms several pending, fully-scanned shipments at once. Runs the REAL
// mark_loaded_batch()/mark_loaded() against SQLite, same harness pattern as v130pl3_mark_loaded_rule_test.php.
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
        $sql = str_replace(['UTC_TIMESTAMP()'], ["datetime('now')"], $sql);
        $sql = preg_replace('/SELECT (GET|RELEASE)_LOCK\([^)]*\)/', 'SELECT 1', $sql);
        return preg_replace('/\s+FOR UPDATE/i', '', $sql);
    }
    public function prepare(string $q, array $o = []): PDOStatement|false
    {
        return parent::prepare(self::tr($q), $o);
    }
    public function query(string $q, ?int $m = null, mixed ...$a): PDOStatement|false
    {
        return parent::query(self::tr($q));
    }
}
$pdo = new FnSqlitePdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE shipments(sh TEXT PRIMARY KEY,rev INTEGER DEFAULT 1,cmr_status TEXT,loading_status TEXT,printed_at TEXT,planned_carrier TEXT,loaded_at TEXT,loaded_recorded_at TEXT,loaded_by TEXT,loaded_carrier TEXT,truck_plate TEXT,load_notes TEXT,loaded_source TEXT,loading_event_id TEXT)");
$pdo->exec("CREATE TABLE pallets(id INTEGER PRIMARY KEY,sh TEXT,pallet_no INTEGER,code TEXT,status TEXT,scanned_at TEXT)");
$pdo->exec("CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT,sh TEXT,event_type TEXT)");
function db(): PDO
{
    return $GLOBALS['pdo'];
}
function t(string $k, array $v = []): string
{
    return $k;
}
function require_perm(string $p): array
{
    return ['login' => 'joao'];
}
function can(string $p): bool
{
    return true;
} // ARC-01: domain_require()
function current_user(): array
{
    return ['login' => 'joao','role' => 'operator'];
}
function resolve_shipment_responsible(array $d, array $a): string
{
    return 'joao';
}
function uuidv4(): string
{
    return bin2hex(random_bytes(16));
}
function db_column_exists(string $t, string $c): bool
{
    return false;
}
function add_history(?string $sh, string $type, mixed ...$r): string
{
    db()->prepare('INSERT INTO history(sh,event_type) VALUES(?,?)')->execute([$sh,$type]);
    return 'x';
}
require "$root/app/core/shipments.php";
date_default_timezone_set('Europe/Amsterdam'); // 2.3.0: as bootstrap does with the default app.timezone

function seed(string $sh, string $status = 'Pending', string $cmrStatus = 'Printed', ?array $pallets = null): void
{
    $pdo = db();
    $pdo->prepare("INSERT INTO shipments(sh,cmr_status,loading_status,printed_at) VALUES(?,?,?,datetime('now','-1 hour'))")->execute([$sh,$cmrStatus,$status]);
    if ($pallets === null) {
        $pallets = [['P01',true],['P02',true]];
    } // default: fully scanned, 2 pallets
    foreach ($pallets as $i => [$code,$scanned]) {
        $pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status,scanned_at) VALUES(?,?,?,'active',?)")->execute([$sh,$i + 1,$sh.'-'.$code,$scanned ? date('Y-m-d H:i:s') : null]);
    }
}
$now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\TH:i');
$base = ['loaded_carrier' => 'DSV','truck_plate' => 'NL-123-AB','load_notes' => '','loaded_at_local' => $now];

// --- happy path: two fully-scanned shipments, one carrier/plate/time for both, sharing one loading_event_id ---
seed('B1');
seed('B2');
$r = mark_loaded_batch(['B1','B2'], $base);
check('batch: both returned as loaded', $r['loaded'] === ['B1','B2']);
check('batch: both actually marked Loaded', $pdo->query("SELECT loading_status FROM shipments WHERE sh='B1'")->fetchColumn() === 'Loaded' && $pdo->query("SELECT loading_status FROM shipments WHERE sh='B2'")->fetchColumn() === 'Loaded');
check('batch: both carry the carrier/plate given once', $pdo->query("SELECT loaded_carrier FROM shipments WHERE sh='B1'")->fetchColumn() === 'DSV' && $pdo->query("SELECT truck_plate FROM shipments WHERE sh='B2'")->fetchColumn() === 'NL-123-AB');
$ev1 = (string)$pdo->query("SELECT loading_event_id FROM shipments WHERE sh='B1'")->fetchColumn();
$ev2 = (string)$pdo->query("SELECT loading_event_id FROM shipments WHERE sh='B2'")->fetchColumn();
check('batch: both share the same loading_event_id (findable as "loaded together")', $ev1 !== '' && $ev1 === $ev2 && $ev1 === $r['event_id']);
check('batch: each still gets its own history row', (int)$pdo->query("SELECT COUNT(*) FROM history WHERE sh='B1' AND event_type='Loaded'")->fetchColumn() === 1 && (int)$pdo->query("SELECT COUNT(*) FROM history WHERE sh='B2' AND event_type='Loaded'")->fetchColumn() === 1);

// --- a shipment with unscanned pallets in the selection refuses the WHOLE batch, nothing loaded (Felipe: "só se estiverem escaneadas") ---
seed('B3');
seed('B4', pallets:[['P01',true],['P02',false]]); // B4 has 1 of 2 scanned
$e = 'none';
try {
    mark_loaded_batch(['B3','B4'], $base);
} catch (RuntimeException $x) {
    $e = $x->getMessage();
}
check('batch: one incomplete shipment refuses the whole batch', $e === 'err_batch_incomplete');
check('batch: refused -- B3 (which was fully scanned) stays Pending too, nothing partially applied', $pdo->query("SELECT loading_status FROM shipments WHERE sh='B3'")->fetchColumn() === 'Pending' && $pdo->query("SELECT loading_status FROM shipments WHERE sh='B4'")->fetchColumn() === 'Pending');

// --- a shipment that is no longer pending (already loaded, or cancelled) also refuses the whole batch ---
seed('B5');
$e = 'none';
try {
    mark_loaded_batch(['B5','B1'], $base);
} catch (RuntimeException $x) {
    $e = $x->getMessage();
} // B1 already Loaded above
check('batch: a member that is no longer pending refuses the whole batch', $e === 'err_batch_not_pending');
check('batch: refused -- B5 stays Pending (not silently loaded alone)', $pdo->query("SELECT loading_status FROM shipments WHERE sh='B5'")->fetchColumn() === 'Pending');

// --- a shipment with zero pallets needs no scan at all, same rule as the single-shipment flow ---
seed('B6', pallets:[]);
$r2 = mark_loaded_batch(['B6'], $base);
check('batch: a shipment with no pallets at all is batchable without scanning anything', $r2['loaded'] === ['B6'] && $pdo->query("SELECT loading_status FROM shipments WHERE sh='B6'")->fetchColumn() === 'Loaded');

// --- validation ---
$e = 'none';
try {
    mark_loaded_batch([], $base);
} catch (RuntimeException $x) {
    $e = $x->getMessage();
}
check('batch: empty selection refused', $e === 'err_batch_empty');
$e = 'none';
try {
    mark_loaded_batch(['  ',''], $base);
} catch (RuntimeException $x) {
    $e = $x->getMessage();
}
check('batch: selection of only blanks refused the same as empty', $e === 'err_batch_empty');

// --- a duplicate SH in the posted list is not double-processed ---
seed('B7');
$r3 = mark_loaded_batch(['B7','B7'], $base);
check('batch: a duplicated SH in the list is only processed once', $r3['loaded'] === ['B7']);

exit($fail === 0 ? 0 : 1);
