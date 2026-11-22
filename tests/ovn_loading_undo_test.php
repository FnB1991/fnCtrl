<?php
declare(strict_types=1);
// overnight 2026-11-22 (Felipe 05:17 UTC): B22 CMR box 4 country from the settings, B23 option A admin-only "Undo loading"
// with a mandatory reason that resets the pallet scans. Runs the real revert_loaded() on SQLite in memory.
$root=dirname(__DIR__);$fail=0;
function ovn_check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
final class OvnUndoPdo extends PDO{
  public static function tr(string $sql):string{
    $sql=str_replace(['UTC_TIMESTAMP()','"Pending"'],["datetime('now')","'Pending'"],$sql);
    $sql=(string)preg_replace('/SELECT (GET_LOCK|RELEASE_LOCK)\("cmr_shipment_write"(,10)?\)/','SELECT 1',$sql);
    if(str_contains($sql,'information_schema.COLUMNS'))$sql='SELECT 1 FROM pragma_table_info(?) WHERE name=? LIMIT 1';
    return (string)preg_replace('/\s+FOR UPDATE/i','',$sql);
  }
  public function prepare(string $q,array $o=[]):PDOStatement|false{return parent::prepare(self::tr($q),$o);}
  public function query(string $q,?int $m=null,mixed ...$a):PDOStatement|false{return parent::query(self::tr($q));}
}
$GLOBALS['CONFIG']=['app'=>['app_secret'=>str_repeat('k',40)]];$T=[];
$GLOBALS['_settings_cache']=['trusted_proxies'=>''];
$pdo=new OvnUndoPdo('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$GLOBALS['OVN_PDO']=$pdo;$GLOBALS['OVN_USER']=['id'=>1,'login'=>'admin1','role'=>'admin'];
function db():PDO{return $GLOBALS['OVN_PDO'];}
function current_user():?array{return $GLOBALS['OVN_USER'];}
function require_perm(string $perm):array{return $GLOBALS['OVN_USER'];} // loading.confirm itself is not under test; the admin rule is
require "$root/app/core/helpers.php";require "$root/app/core/shipments.php";

$pdo->exec("CREATE TABLE shipments(sh TEXT PRIMARY KEY,rev INTEGER,cmr_status TEXT,loading_status TEXT,loaded_at TEXT,loaded_recorded_at TEXT,loaded_by TEXT,loaded_recorded_by TEXT,loaded_carrier TEXT,truck_plate TEXT,load_notes TEXT,loaded_source TEXT,loading_event_id TEXT)");
$pdo->exec("CREATE TABLE pallets(id INTEGER PRIMARY KEY,sh TEXT,pallet_no INTEGER,code TEXT UNIQUE,status TEXT,scanned_at TEXT,scanned_by TEXT,scan_seq INTEGER,scan_source TEXT)");
$pdo->exec("CREATE TABLE history(id INTEGER PRIMARY KEY,event_id TEXT,ts TEXT,user_login TEXT,sh TEXT,event_type TEXT,previous_value TEXT,new_value TEXT,revision INTEGER,source TEXT,details TEXT,ip_address TEXT)");
$load=function(string $sh,string $cmr='Printed')use($pdo):void{
  $pdo->prepare("INSERT INTO shipments VALUES(?,2,?,'Loaded','2026-11-22 08:00:00','2026-11-22 08:01:00','joao','maria','DHL','AB-12-CD','ok','web','ev1')")->execute([$sh,$cmr]);
  for($i=1;$i<=3;$i++)$pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status,scanned_at,scanned_by,scan_seq,scan_source) VALUES(?,?,?,'active',?,?,?,?)")->execute([$sh,$i,$sh.'-P0'.$i,$i<=2?'2026-11-22 07:50:00':null,$i<=2?'joao':null,$i<=2?$i:null,$i<=2?'camera':null]);
};
$undo=function(string $sh,string $reason):string{try{revert_loaded($sh,$reason);}catch(RuntimeException $e){return $e->getMessage();}return 'ok';};
$ship=fn(string $sh)=>$pdo->query("SELECT * FROM shipments WHERE sh='$sh'")->fetch();
$hist=fn(string $sh)=>$pdo->query("SELECT event_type,previous_value,new_value,revision,details FROM history WHERE sh='$sh' ORDER BY id")->fetchAll();

// B23: only an administrator can undo a loading.
$load('NL2611-0101');
$GLOBALS['OVN_USER']=['id'=>2,'login'=>'joao','role'=>'operator'];
ovn_check('operator with loading.confirm cannot undo a loading',$undo('NL2611-0101','Wrong truck')==='err_admin_undo_loading');
ovn_check('refused undo changes nothing',$ship('NL2611-0101')['loading_status']==='Loaded'&&$hist('NL2611-0101')===[]);
$GLOBALS['OVN_USER']=['id'=>1,'login'=>'admin1','role'=>'admin'];

// B23: the reason is mandatory, 3 to 500 characters.
ovn_check('empty reason refused',$undo('NL2611-0101','   ')==='err_undo_loading_reason');
ovn_check('reason shorter than 3 characters refused',$undo('NL2611-0101','ab')==='err_undo_loading_reason');
ovn_check('reason longer than 500 characters refused',$undo('NL2611-0101',str_repeat('r',501))==='err_undo_loading_reason');
ovn_check('refused reasons change nothing',$ship('NL2611-0101')['loading_status']==='Loaded'&&$hist('NL2611-0101')===[]);

// B23: a valid undo puts the shipment back to Pending, clears every loading field and resets the scans.
ovn_check('admin with a reason undoes the loading',$undo('NL2611-0101','  Loaded on the wrong truck  ')==='ok');
$s=$ship('NL2611-0101');
ovn_check('shipment back to Pending',$s['loading_status']==='Pending'&&$s['cmr_status']==='Printed');
ovn_check('all loading fields cleared, including loaded_recorded_by',$s['loaded_at']===null&&$s['loaded_recorded_at']===null&&$s['loaded_by']===null&&$s['loaded_recorded_by']===null&&$s['loaded_carrier']===null&&$s['truck_plate']===null&&$s['load_notes']===null&&$s['loaded_source']===null&&$s['loading_event_id']===null);
$scanned=(int)$pdo->query("SELECT COUNT(*) FROM pallets WHERE sh='NL2611-0101' AND (scanned_at IS NOT NULL OR scanned_by IS NOT NULL OR scan_seq IS NOT NULL OR scan_source IS NOT NULL)")->fetchColumn();
ovn_check('all pallet scans reset (the shipment can be scanned again)',$scanned===0&&(int)$pdo->query("SELECT COUNT(*) FROM pallets WHERE sh='NL2611-0101' AND status='active'")->fetchColumn()===3);
$h=$hist('NL2611-0101');
ovn_check('history: "Loading reverted" Loaded -> Pending with the trimmed reason',($h[0]['event_type']??'')==='Loading reverted'&&$h[0]['previous_value']==='Loaded'&&$h[0]['new_value']==='Pending'&&$h[0]['details']==='Loaded on the wrong truck'&&(int)$h[0]['revision']===2);
ovn_check('history: scan reset recorded with the number of pallets (2)',($h[1]['event_type']??'')==='Loading scan cancelled'&&json_decode((string)$h[1]['new_value'],true)===['pallets_reset'=>2]&&count($h)===2);
ovn_check('a second undo of the same shipment is refused (no longer Loaded)',$undo('NL2611-0101','Again please')==='err_not_loaded');

// B23: a loading without scans writes no scan-reset event; a cancelled shipment cannot be undone.
$load('NL2611-0102');$pdo->exec("UPDATE pallets SET scanned_at=NULL,scanned_by=NULL,scan_seq=NULL,scan_source=NULL WHERE sh='NL2611-0102'");
ovn_check('undo without scanned pallets: only the "Loading reverted" event',$undo('NL2611-0102','Typed by mistake')==='ok'&&array_column($hist('NL2611-0102'),'event_type')===['Loading reverted']);
$load('NL2611-0103','Cancelled');
ovn_check('cancelled shipment: undo refused',$undo('NL2611-0103','Cancelled one')==='err_cancelled_pending'&&$ship('NL2611-0103')['loading_status']==='Loaded');

// B23: the old schema without loaded_recorded_by (migration 019 not applied yet) still works.
$src=(string)file_get_contents("$root/app/core/shipments.php");
ovn_check('loaded_recorded_by only cleared when the column exists',str_contains($src,"db_column_exists('shipments','loaded_recorded_by')?',loaded_recorded_by=NULL':''"));
ovn_check('revert still clears loaded_recorded_at (loading_dashboard_v123_test contract)',str_contains($src,'loaded_recorded_at=NULL'));

// B23: screens. The detail page shows the form only to administrators, for Loaded and not Cancelled shipments.
$detail=(string)file_get_contents("$root/app/views/detail.php");
ovn_check('detail: POST action revert calls revert_loaded() after the CSRF check',str_contains($detail,"csrf_check();")&&str_contains($detail,"elseif((\$_POST['action']??'')==='revert'){require_perm('loading.confirm');revert_loaded(\$postSh,(string)(\$_POST['reason']??''));}"));
ovn_check('detail: undo form only for admins, Loaded, not Cancelled, with CSRF, reason and confirmation',preg_match('/<\?php if\(\$s\[\'loading_status\'\]===\'Loaded\'&&\$s\[\'cmr_status\'\]!==\'Cancelled\'&&\(\$u\[\'role\'\]\?\?\'\'\)===\'admin\'&&can\(\'loading\.confirm\'\)\):\?><form method="post".*?class="detail-action detail-cancel-form"><\?=csrf_field\(\)\?><input type="hidden" name="action" value="revert">.*?name="reason" required minlength="3" maxlength="500".*?data-confirm="<\?=h\(t\(\'confirm_undo_loading\'.*?<\/form><\?php endif;\?>/s',$detail)===1);
$list=(string)file_get_contents("$root/app/views/shipments.php");
ovn_check('shipments list: revert action goes through the same admin rule (no undefined reason index)',str_contains($list,"revert_loaded(\$sh,(string)(\$_POST['reason']??''));"));

// B22: CMR box 4 country comes from the settings (PDF and on-screen preview), never a fixed "The Netherlands".
foreach(['app/core/documents.php','app/views/new.php'] as $f){$c=(string)file_get_contents("$root/$f");ovn_check("$f: box 4 country = setting sender_country",str_contains($c,"'t_cty'=>setting('sender_country','')")&&!str_contains($c,"'t_cty'=>'The Netherlands'"));}

// Translations: the new keys exist in EN, PT and NL with the same placeholders.
$keys=['undo_loading','undo_loading_reason','confirm_undo_loading','err_admin_undo_loading','err_undo_loading_reason'];
$langs=[];foreach(['en','pt','nl'] as $l){$langs[$l]=require "$root/lang/$l.php";}
foreach($keys as $k){$ok=true;foreach($langs as $arr){if(!isset($arr[$k])||trim((string)$arr[$k])===''){$ok=false;}}
  if($ok){preg_match_all('/\{[a-z_]+\}/',(string)$langs['en'][$k],$p0);foreach($langs as $arr){preg_match_all('/\{[a-z_]+\}/',(string)$arr[$k],$p);if($p[0]!==$p0[0])$ok=false;}}
  ovn_check("lang key $k in en/pt/nl with the same placeholders",$ok);}

echo $fail===0?"ovn loading undo: all checks passed\n":"ovn loading undo: $fail failed checks\n";
exit($fail===0?0:1);
