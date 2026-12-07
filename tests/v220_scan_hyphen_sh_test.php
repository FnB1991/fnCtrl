<?php

declare(strict_types=1);
// 2.2.0: pallet codes whose shipment number contains a hyphen (sequential "NL2611-0001", typed manual SH) must scan.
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
$GLOBALS['CONFIG'] = ['app' => ['app_secret' => str_repeat('k', 40)]];
$T = [];
require "$root/app/core/helpers.php";
require "$root/app/core/scanning.php";
foreach ([['NL2611-0001','Printed','Pending',2],['NL2611-0002','Printed','Pending',1],['MAN-RET-7','Printed','Pending',1]] as [$sh,$c,$l,$n]) {
    $pdo->prepare('INSERT INTO shipments VALUES(?,?,?)')->execute([$sh,$c,$l]);
    for ($i = 1;$i <= $n;$i++) {
        $pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active')")->execute([$sh,$i,$sh.'-P0'.$i]);
    }
}
$qr = fn (string $code) => $code.'.'.pallet_token($code);
$id = fn () => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
$scan = fn (string $raw, string $src = 'camera', string $sh = 'NL2611-0001') => pallet_scan_record($pdo, $sh, $raw, $src, $id(), 'joao');

check('parse: hyphenated SH QR payload', pallet_scan_parse('nl2611-0001-p01.abcdef') === ['code' => 'NL2611-0001-P01','token' => 'ABCDEF']);
check('parse: hyphenated SH typed code', pallet_scan_parse('NL2611-0001-P02') === ['code' => 'NL2611-0001-P02','token' => null]);
check('parse: 3-digit pallet number', pallet_scan_parse('NL2611-0001-P100') === ['code' => 'NL2611-0001-P100','token' => null]);
check('parse: plain SH still accepted', pallet_scan_parse('NL2610370010-P01.ABCDEF') === ['code' => 'NL2610370010-P01','token' => 'ABCDEF']);
check('parse: leading hyphen rejected', pallet_scan_parse('-NL2611-P01') === null);
check('parse: rubbish rejected', pallet_scan_parse('https://evil.example/x') === null && pallet_scan_parse('NL2611-0001') === null);
$r = $scan($qr('NL2611-0001-P01'));
check('hyphenated SH label: ok, 1 of 2', $r['result'] === 'ok' && $r['scanned'] === 1 && $r['total'] === 2 && $r['pallet_no'] === 1);
$r = $scan('NL2611-0001-P02', 'manual');
check('hyphenated SH typed code: ok, 2 of 2', $r['result'] === 'ok' && $r['scanned'] === 2);
$r = $scan($qr('NL2611-0002-P01'));
check('hyphenated SH of another shipment: wrong_shipment', $r['result'] === 'wrong_shipment' && $r['sh_found'] === 'NL2611-0002');
$r = $scan('NL2611-0001-P01.AAAAAA');
check('hyphenated SH with forged token: invalid_token', $r['result'] === 'invalid_token');
$r = $scan($qr('MAN-RET-7-P01'), 'camera', 'MAN-RET-7');
check('typed manual SH with hyphens: ok', $r['result'] === 'ok' && $r['scanned'] === 1);
echo $fail ? "FAIL ($fail)\n" : "OK\n";
exit($fail ? 1 : 0);
