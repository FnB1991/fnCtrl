<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl1: pallet scanning against a real database (SQLite in memory) through the real scanning.php + pallet_token().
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
foreach ([['NL2611M0001','Printed','Pending',3],['NL2611M0002','Printed','Pending',2],['NL2611M0003','Printed','Loaded',1]] as [$sh,$c,$l,$n]) {
    $pdo->prepare('INSERT INTO shipments VALUES(?,?,?)')->execute([$sh,$c,$l]);
    for ($i = 1;$i <= $n;$i++) {
        $pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active')")->execute([$sh,$i,$sh.'-P0'.$i]);
    }
}
$pdo->exec("INSERT INTO pallets(sh,pallet_no,code,status) VALUES('NL2611M0001',4,'NL2611M0001-P04','void')");
$qr = fn (string $code) => $code.'.'.pallet_token($code);
$id = fn () => sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
$scan = fn (string $raw, string $src = 'camera', ?string $eid = null, string $sh = 'NL2611M0001') => pallet_scan_record($pdo, $sh, $raw, $src, $eid ?? $id(), 'joao');

check('parse: QR payload', pallet_scan_parse('nl2611m0001-p01.abcdef') === ['code' => 'NL2611M0001-P01','token' => 'ABCDEF']);
check('parse: rubbish rejected', pallet_scan_parse('https://evil.example/x') === null && pallet_scan_parse('') === null);
$r = $scan($qr('NL2611M0001-P01'));
check('valid label: ok, 1 of 3', $r['result'] === 'ok' && $r['scanned'] === 1 && $r['total'] === 3 && $r['pallet_no'] === 1);
$r = $scan($qr('NL2611M0001-P01'));
check('same pallet again: duplicate, count unchanged', $r['result'] === 'duplicate' && $r['scanned'] === 1);
$r = $scan($qr('NL2611M0002-P01'));
check('pallet of another shipment: wrong_shipment with its SH', $r['result'] === 'wrong_shipment' && $r['sh_found'] === 'NL2611M0002' && $r['scanned'] === 1);
$r = $scan('NL2611M0001-P02.AAAAAA');
check('forged token: invalid_token', $r['result'] === 'invalid_token');
$r = $scan('NL2611M0001-P02');
check('camera scan without token: invalid_token', $r['result'] === 'invalid_token');
$r = $scan('hello world');
check('foreign QR: invalid', $r['result'] === 'invalid');
$r = $scan($qr('NL2611M0001-P04'));
check('voided pallet: void', $r['result'] === 'void');
$eid = $id();
$a = $scan($qr('NL2611M0001-P02'), 'camera', $eid);
$b = $scan($qr('NL2611M0001-P02'), 'camera', $eid);
check('network retry with same id is idempotent (no double count)', $a['result'] === 'ok' && $b['result'] === 'ok' && $b['replayed'] === true && $b['scanned'] === 2);
$reuse = function (callable $f) {
    try {
        $f();
        return 'accepted';
    } catch (ScanRequestException $e) {
        return 'rejected';
    }
};
check('same id reused for another shipment is rejected (no false "ok")', $reuse(fn () => pallet_scan_record($pdo, 'NL2611M0002', $qr('NL2611M0002-P01'), 'camera', $eid, 'joao')) === 'rejected');
check('same id reused with another code is rejected', $reuse(fn () => pallet_scan_record($pdo, 'NL2611M0001', $qr('NL2611M0001-P03'), 'camera', $eid, 'joao')) === 'rejected');
check('same id reused by another user is rejected', $reuse(fn () => pallet_scan_record($pdo, 'NL2611M0001', $qr('NL2611M0001-P02'), 'camera', $eid, 'maria')) === 'rejected');
// 2026-11-24 (issue #1, option A): the bare pallet-number shortcut was removed -- a manual entry must now be the
// full pallet code (no token required for 'manual', same as before), verified the same way a camera scan is.
$r = $scan('3', 'manual');
check('bare pallet number no longer accepted: invalid, nothing scanned', $r['result'] === 'invalid' && $r['scanned'] === 2);
$r = $scan('nl2611m0001-p03', 'manual');
check('full code typed manually (no token needed): ok, marked manual, 3 of 3', $r['result'] === 'ok' && $r['scanned'] === 3 && $pdo->query("SELECT scan_source FROM pallets WHERE code='NL2611M0001-P03'")->fetchColumn() === 'manual');
$r = $scan('9', 'manual');
check('typed garbage that is not a real code: invalid (no longer reaches a pallet_no lookup)', $r['result'] === 'invalid');
$seq = $pdo->query("SELECT group_concat(scan_seq) FROM (SELECT scan_seq FROM pallets WHERE sh='NL2611M0001' AND status='active' ORDER BY pallet_no)")->fetchColumn();
check('scan order recorded 1,2,3', $seq === '1,2,3');
check('scanned_by recorded', $pdo->query("SELECT COUNT(*) FROM pallets WHERE scanned_by='joao'")->fetchColumn() == 3);
$r = $scan($qr('NL2611M0003-P01'), 'camera', null, 'NL2611M0003');
check('already-loaded shipment: not_pending', $r['result'] === 'not_pending');
check('every attempt is logged once (12 attempts, the network retry not doubled)', (int)$pdo->query('SELECT COUNT(*) FROM scan_events')->fetchColumn() === 12);
$bad = false;
try {
    $scan($qr('NL2611M0001-P01'), 'camera', 'not-a-uuid');
} catch (ScanRequestException $e) {
    $bad = true;
}check('invalid client id rejected', $bad);

$idx = src_file("$root/public/index.php");
$boot = src_file("$root/app/core/bootstrap.php");
$view = src_file("$root/app/views/loading-scan.php");
$js = src_file("$root/public/assets/loading-scan.js");
// TST-01: checked by request in tests/front_controller_behaviour_test.php (scan API: GET refused / without loading.confirm 403 / wrong CSRF 419)
// TST-01: checked by request in tests/front_controller_behaviour_test.php (scan API: 422 for a bad request, 503 + Retry-After otherwise)
// 2.11.3: 5xx is a server error, retried a few times and then kept queued (tests/v2113_scan_errors_test.php)
check('JS keeps the scan queued on 5xx and retries', src_has($js, 'if(res.status>=500)returnserverError(r.error);') && src_has($js, 'setTimeout(pump,3000*2**(serverFailures-1));'));
// a transient DB error must surface as an exception that is NOT a ScanRequestException
$broken = new FnSqlitePdo('sqlite::memory:');
$broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$kind = 'none';
try {
    pallet_scan_record($broken, 'NL2611M0001', $qr('NL2611M0001-P01'), 'camera', $id(), 'joao');
} catch (ScanRequestException $e) {
    $kind = 'request';
} catch (Throwable $e) {
    $kind = 'transient';
}
check('database failure is transient (retried), not a bad request', $kind === 'transient');
check('expired CSRF: token renewed and the same item resent (not dropped)', src_has($js, "if(res.status===419){if(await renewToken()){setTimeout(pump,200);}")); // csrf-token endpoint itself: tests/front_controller_behaviour_test.php
check('ended session (sign-in page instead of JSON): queue kept and retried', src_has($js, "if(!r){say(d.msgSession,'error');beep(false);setTimeout(async()=>{await renewToken();pump();},5000);return false;}"));
check('queue survives a page reload (sessionStorage) and is resent', src_has($js, "sessionStorage.setItem(qKey,JSON.stringify(foreign.concat(queue)))") && src_has($js, 'if(queue.length)pump();'));
check('queue is stored per user and every item carries its user', src_has($js, "const qKey='fnc-scan-queue-'+encodeURIComponent(JSON.stringify([d.sh,d.user]));") && src_has($js, 'foreign.concat(queue)') && !str_contains($js, 'item.user!==d.user)return true') && src_has($js, 'queue.push({code,source,id:uuid(),user:d.user})') && src_has($js, 'expected_user:d.user'));
// TST-01: checked by request in tests/front_controller_behaviour_test.php (scan API: a queued scan of another user gets 409, nothing recorded)
check('409 keeps the item queued; token renewal checks the login', src_has($js, "if(res.status===409){say(d.msgOtherUser,'error');") && src_has($js, "if(j.login!==d.user){say(d.msgOtherUser,'error');return false;}"));
// TST-01: checked by request in tests/front_controller_behaviour_test.php (page loading-scan refused without loading.confirm)
check('camera blocked by default (bootstrap header)', src_has($boot, 'Permissions-Policy: camera=(), microphone=()')); // camera=(self) on the scan page only: tests/front_controller_behaviour_test.php
check('JS: queued sends (typed value never dropped while busy)', src_has($js, 'queue.push({code,source,id:uuid(),user:d.user})') && !str_contains($js, 'if(busy)return'));
check('JS: camera stops when complete, whatever the last result', src_has($js, 'if(r.total>0&&r.scanned>=r.total&&!complete){complete=true;stop();'));
check('JS: no double start; stream discarded if hidden/complete after the permission prompt', src_has($js, 'if(starting||stream||complete)return;') && src_has($js, 'if(document.hidden||complete){s.getTracks().forEach(t=>t.stop());return;}'));
check('scripts are external (CSP script-src self)', src_has($view, "asset_url('assets/vendor/jsQR.js')") && !preg_match('/<script>(?!<)/', $view));
check('jsQR vendored unchanged (v1.4.0 build)', hash_file('sha256', "$root/public/assets/vendor/jsQR.js") === 'bc40c8a15196236b2314db0856f72ca0b49980cd5413b8c852a7349f5fee0859');
check('camera stops when the page is hidden', src_has($js, "visibilitychange") && src_has($js, 'getTracks().forEach(t=>t.stop())'));
// 2026-11-24 (issue #3, "Camada 2"): a single-shipment session still posts to loading-save, exactly as before -- only
// a combined (2+ shipments) session now posts to loading-save-batch instead (see v170_scan_group_wiring_test.php).
check('confirmation reuses loading-save for a single shipment (same rules as the dialog), loading-save-batch for a group', src_has($view, "app_url(\$group?'loading-save-batch':'loading-save')"));
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['scan_pallets','scan_title','scan_start_camera','scan_stop_camera','scan_ready','scan_manual_label','scan_manual_add','scan_ok','scan_duplicate','scan_wrong_shipment','scan_invalid','scan_invalid_token','scan_unknown','scan_void','scan_not_pending','scan_network_error','scan_camera_denied','scan_camera_unavailable','scan_complete','scan_state_done','scan_state_missing','scan_back_to_list','pallet_n'], fn ($k) => empty($L[$k]));
    check("$l has the scan texts", !$miss);
}
exit($fail === 0 ? 0 : 1);
