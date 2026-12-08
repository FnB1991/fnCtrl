<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl3: runs the REAL mark_loaded() on SQLite: with unscanned pallets it refuses without confirm_incomplete=1,
// accepts with it and writes "Loaded with unscanned pallets" inside the same transaction.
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
foreach (['S1','S2'] as $sh) {
    $pdo->prepare("INSERT INTO shipments(sh,cmr_status,loading_status,printed_at) VALUES(?,'Printed','Pending',datetime('now','-1 hour'))")->execute([$sh]);
    $pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status,scanned_at) VALUES(?,1,?,'active',datetime('now')),(?,2,?,'active',NULL)")->execute([$sh,$sh.'-P01',$sh,$sh.'-P02']);
}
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
    return $GLOBALS['can_load'] ?? true;
} // ARC-01: domain_require() inside mark_loaded()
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
$now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\TH:i');
$base = ['loaded_carrier' => 'DSV','truck_plate' => '','load_notes' => '','loaded_at_local' => $now];
$e = 'none';
try {
    mark_loaded('S1', $base);
} catch (RuntimeException $x) {
    $e = $x->getMessage();
}
check('1 of 2 scanned, no confirmation: refused', $e === 'scan_confirm_required');
check('refused: shipment still Pending, nothing in history', $pdo->query("SELECT loading_status FROM shipments WHERE sh='S1'")->fetchColumn() === 'Pending' && (int)$pdo->query("SELECT COUNT(*) FROM history WHERE sh='S1'")->fetchColumn() === 0);
mark_loaded('S2', $base + ['confirm_incomplete' => '1']);
check('with confirm_incomplete=1: loaded', $pdo->query("SELECT loading_status FROM shipments WHERE sh='S2'")->fetchColumn() === 'Loaded');
check('"Loaded" and "Loaded with unscanned pallets" both recorded', $pdo->query("SELECT group_concat(event_type,'|') FROM history WHERE sh='S2'")->fetchColumn() === 'Loaded|Loaded with unscanned pallets');
$pdo->exec("UPDATE pallets SET scanned_at=datetime('now') WHERE sh='S1'");
mark_loaded('S1', $base);
check('all scanned: loads without the extra confirmation and without the extra history line', $pdo->query("SELECT group_concat(event_type,'|') FROM history WHERE sh='S1'")->fetchColumn() === 'Loaded');
// the extra history line is written in the same transaction as the loading itself: when it cannot be written,
// the loading is rolled back too (replaces the source-order check of tests/v130pl3_loading_flow_test.php)
$pdo->exec("INSERT INTO shipments(sh,cmr_status,loading_status,printed_at) VALUES('S3','Printed','Pending',datetime('now','-1 hour'))");
$pdo->exec("INSERT INTO pallets(sh,pallet_no,code,status,scanned_at) VALUES('S3',1,'S3-P01','active',NULL)");
$pdo->exec("CREATE TRIGGER fail_unscanned BEFORE INSERT ON history WHEN NEW.event_type='Loaded with unscanned pallets' BEGIN SELECT RAISE(ABORT,'forced'); END");
$e = 'none';
try {
    mark_loaded('S3', $base + ['confirm_incomplete' => '1']);
} catch (Throwable $x) {
    $e = $x->getMessage();
}
check('"Loaded with unscanned pallets" fails -> the whole loading is rolled back (same transaction)', src_has($e, 'forced') && $pdo->query("SELECT loading_status FROM shipments WHERE sh='S3'")->fetchColumn() === 'Pending' && (int)$pdo->query("SELECT COUNT(*) FROM history WHERE sh='S3'")->fetchColumn() === 0);
$pdo->exec('DROP TRIGGER fail_unscanned');
$GLOBALS['can_load'] = false;
$e = 'none';
try {
    mark_loaded('S3', $base + ['confirm_incomplete' => '1']);
} catch (RuntimeException $x) {
    $e = $x->getMessage();
}
check('ARC-01: without loading.confirm the domain function refuses by exception (no redirect, nothing written)', $e === 'permission_denied' && $pdo->query("SELECT loading_status FROM shipments WHERE sh='S3'")->fetchColumn() === 'Pending');
exit($fail === 0 ? 0 : 1);
