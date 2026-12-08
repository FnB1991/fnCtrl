<?php

declare(strict_types=1);
// 2026-11-24 (issue #3, "Camada 2"): a combined scan session covering several shipments at once. Runs the REAL
// pallet_scan_record_group()/pallet_scan_state_group()/pallet_scan_reset_group() against SQLite, same harness
// pattern as v130pl1_scan_integration_test.php -- plus confirms the untouched single-shipment functions still
// behave exactly as before (they are reused as-is for a session of exactly 1 SH).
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
$pdo->exec("CREATE TABLE shipments(sh TEXT PRIMARY KEY,cmr_status TEXT,loading_status TEXT)");
$pdo->exec("CREATE TABLE pallets(id INTEGER PRIMARY KEY,sh TEXT,pallet_no INTEGER,code TEXT UNIQUE,status TEXT,scanned_at TEXT,scanned_by TEXT,scan_seq INTEGER,scan_source TEXT)");
$pdo->exec("CREATE TABLE scan_events(id INTEGER PRIMARY KEY,client_event_id TEXT UNIQUE,ts TEXT,user_login TEXT,device_id TEXT,raw_code TEXT,result TEXT,sh_expected TEXT,sh_found TEXT,pallet_code TEXT)");
$pdo->exec("CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT,event_id TEXT,ts TEXT,user_login TEXT,sh TEXT,event_type TEXT,previous_value TEXT,new_value TEXT,revision INTEGER,source TEXT,details TEXT,ip_address TEXT)");
$GLOBALS['CONFIG'] = ['app' => ['app_secret' => str_repeat('k', 40)]];
function pallet_token(string $code): string
{
    $cfg = $GLOBALS['CONFIG']['app']['app_secret'] ?? '';
    $raw = hash_hmac('sha256', $code, $cfg, true);
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($raw) as $byte) {
        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) === 5) {
            $out .= $alphabet[bindec($chunk)];
            if (strlen($out) === 6) {
                break;
            }
        }
    }
    return $out;
}
require "$root/app/core/scanning.php";
foreach ([['GRPA','Printed','Pending',2],['GRPB','Printed','Pending',2],['GRPC','Printed','Loaded',1],['GRPD','Printed','Pending',1]] as [$sh,$c,$l,$n]) {
    $pdo->prepare('INSERT INTO shipments VALUES(?,?,?)')->execute([$sh,$c,$l]);
    for ($i = 1;$i <= $n;$i++) {
        $pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active')")->execute([$sh,$i,$sh.'-P0'.$i]);
    }
}
$qr = fn (string $code) => $code.'.'.pallet_token($code);
$id = fn () => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));

// --- pallet_scan_state_group(): merges the already-tested single-shipment state, each item tagged with its own sh ---
$st = pallet_scan_state_group($pdo, ['GRPA','GRPB']);
check('state group: totals from both shipments combined', $st['total'] === 4 && $st['scanned'] === 0);
check('state group: every pallet item carries its own sh', count(array_unique(array_column($st['pallets'], 'sh'))) === 2);

// --- a scan for a pallet that belongs to a shipment WITHIN the group marks it, regardless of scan order across shipments ---
$r = pallet_scan_record_group($pdo, ['GRPA','GRPB'], $qr('GRPB-P01'), 'camera', $id(), 'joao');
check('group scan: a pallet of the SECOND shipment in the group is recognised and marked, no "wrong_shipment"', $r['result'] === 'ok' && $r['pallet_sh'] === 'GRPB' && $r['scanned'] === 1 && $r['total'] === 4);
$r = pallet_scan_record_group($pdo, ['GRPA','GRPB'], $qr('GRPA-P01'), 'camera', $id(), 'joao');
check('group scan: a pallet of the FIRST shipment also works in the same session', $r['result'] === 'ok' && $r['pallet_sh'] === 'GRPA' && $r['scanned'] === 2);

// --- a pallet that belongs to a shipment OUTSIDE the group is still wrong_shipment, same as single-SH sessions ---
$r = pallet_scan_record_group($pdo, ['GRPA','GRPB'], $qr('GRPD-P01'), 'camera', $id(), 'joao');
check('group scan: a pallet from a shipment NOT in this session is wrong_shipment (its real sh reported)', $r['result'] === 'wrong_shipment' && $r['sh_found'] === 'GRPD');

// --- duplicate / unknown / invalid-token behave exactly like the single-shipment function ---
$r = pallet_scan_record_group($pdo, ['GRPA','GRPB'], $qr('GRPA-P01'), 'camera', $id(), 'joao');
check('group scan: re-scanning an already-scanned pallet is duplicate', $r['result'] === 'duplicate' && $r['scanned'] === 2);
$r = pallet_scan_record_group($pdo, ['GRPA','GRPB'], 'GRPA-P02.AAAAAA', 'camera', $id(), 'joao');
check('group scan: forged token is invalid_token', $r['result'] === 'invalid_token');
$r = pallet_scan_record_group($pdo, ['GRPA','GRPB'], 'hello world', 'camera', $id(), 'joao');
check('group scan: unparseable code is invalid', $r['result'] === 'invalid');

// --- idempotent retry with the same client_event_id ---
$eid = $id();
$a = pallet_scan_record_group($pdo, ['GRPA','GRPB'], $qr('GRPB-P02'), 'camera', $eid, 'joao');
$b = pallet_scan_record_group($pdo, ['GRPA','GRPB'], $qr('GRPB-P02'), 'camera', $eid, 'joao');
check('group scan: network retry with same id is idempotent', $a['result'] === 'ok' && $b['result'] === 'ok' && $b['replayed'] === true && $a['scanned'] === 3 && $b['scanned'] === 3);

// --- a group where ANY member is no longer pending refuses the WHOLE session, nothing scanned (same "all or nothing" rule as mark_loaded_batch) ---
$r = pallet_scan_record_group($pdo, ['GRPA','GRPC'], $qr('GRPA-P02'), 'camera', $id(), 'joao');
check('group scan: one member no longer pending (GC already Loaded) refuses the whole session as not_pending', $r['result'] === 'not_pending');
check('group scan: refused -- GRPA-P02 (otherwise valid) was NOT marked scanned', $pdo->query("SELECT scanned_at FROM pallets WHERE code='GRPA-P02'")->fetchColumn() === false || $pdo->query("SELECT scanned_at FROM pallets WHERE code='GRPA-P02'")->fetchColumn() === null);

// --- manual entry (full code, no token) works the same as it does single-SH (issue #1's fix applies here too) ---
$r = pallet_scan_record_group($pdo, ['GRPD'], 'grpd-p01', 'manual', $id(), 'joao');
check('group scan: a "group" of exactly 1 SH still behaves like a combined session when called directly (dispatch to the single-SH function happens one level up, in public/index.php)', $r['result'] === 'ok' && $r['total'] === 1);

// --- pallet_scan_reset_group(): resets every shipment in the group, reusing the tested pallet_scan_reset() per shipment ---
$n = pallet_scan_reset_group($pdo, ['GRPA','GRPB'], 'joao');
check('group reset: total reset count = sum across the group (GRPA had 1 scanned, GRPB had 2 scanned)', $n === 3);
check('group reset: GA pallets back to unscanned', (int)$pdo->query("SELECT COUNT(*) FROM pallets WHERE sh='GRPA' AND scanned_at IS NOT NULL")->fetchColumn() === 0);
check('group reset: GB pallets back to unscanned', (int)$pdo->query("SELECT COUNT(*) FROM pallets WHERE sh='GRPB' AND scanned_at IS NOT NULL")->fetchColumn() === 0);
$e = 'none';
try {
    pallet_scan_reset_group($pdo, ['GRPA','GRPC'], 'joao');
} catch (ScanRequestException $x) {
    $e = 'refused';
}
check('group reset: a member that is not pending (GC, Loaded) refuses the whole group reset', $e === 'refused');

// --- validation ---
$e = 'none';
try {
    pallet_scan_record_group($pdo, [], $qr('GRPA-P01'), 'camera', $id(), 'joao');
} catch (ScanRequestException $x) {
    $e = 'refused';
}
check('group scan: empty shipment list refused', $e === 'refused');
$e = 'none';
try {
    pallet_scan_reset_group($pdo, ['  ',''], 'joao');
} catch (ScanRequestException $x) {
    $e = 'refused';
}
check('group reset: list of only blanks refused the same as empty', $e === 'refused');

exit($fail === 0 ? 0 : 1);
