<?php
declare(strict_types=1);
// v1.3.0-pl3: one Start button, scan-page feedback/cancel/incomplete confirm, reference row layout, logo texts.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
final class FnSqlitePdo extends PDO{
  public static function tr(string $sql):string{$sql=str_replace(['UTC_TIMESTAMP()'],["datetime('now')"],$sql);return preg_replace('/\s+FOR UPDATE/i','',$sql);}
  public function prepare(string $q,array $o=[]):PDOStatement|false{return parent::prepare(self::tr($q),$o);}
}
$pdo=new FnSqlitePdo('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE shipments(sh TEXT PRIMARY KEY,cmr_status TEXT,loading_status TEXT)");
$pdo->exec("CREATE TABLE pallets(id INTEGER PRIMARY KEY,sh TEXT,pallet_no INTEGER,code TEXT UNIQUE,status TEXT,scanned_at TEXT,scanned_by TEXT,scan_seq INTEGER,scan_source TEXT)");
$pdo->exec("INSERT INTO shipments VALUES('A','Printed','Pending'),('B','Printed','Loaded')");
$pdo->exec("INSERT INTO pallets(sh,pallet_no,code,status,scanned_at,scanned_by,scan_seq,scan_source) VALUES('A',1,'A-P01','active','2026-11-19','j',1,'camera'),('A',2,'A-P02','active',NULL,NULL,NULL,NULL),('B',1,'B-P01','active','2026-11-19','j',1,'camera')");
$GLOBALS['hist']=[];function add_history(...$a):string{$GLOBALS['hist'][]=$a;return 'x';}
require "$root/app/core/scanning.php";
check('cancel resets the scanned pallets of a pending shipment',pallet_scan_reset($pdo,'A','joao')===1&&(int)$pdo->query("SELECT COUNT(*) FROM pallets WHERE sh='A' AND scanned_at IS NOT NULL")->fetchColumn()===0);
check('cancel is written to the history',($GLOBALS['hist'][0][1]??'')==='Loading scan cancelled');
$r='none';try{pallet_scan_reset($pdo,'B','joao');}catch(ScanRequestException $e){$r='refused';}
check('cancel refused for a shipment already loaded (nothing changed)',$r==='refused'&&$pdo->query("SELECT scanned_at FROM pallets WHERE sh='B'")->fetchColumn()!==null);
$read=fn(string $p)=>(string)file_get_contents("$root/$p");
$loading=$read('app/views/loading.php');$app=$read('public/assets/app.js');$view=$read('app/views/loading-scan.php');$js=$read('public/assets/loading-scan.js');$idx=$read('public/index.php');$css=$read('public/assets/app.css');
check('Loading list: one Start button (server and auto refresh)',str_contains($loading,"t('loading_start')")&&!str_contains($loading,'loading-open')&&!str_contains($loading,'loading-scan-link')&&str_contains($app,"start.className='btn small primary loading-start'")&&!str_contains($app,"button.className='small btn-secondary loading-open'"));
check('scan feedback: big overlay on the camera + status above it',str_contains($view,'id="scan-flash"')&&strpos($view,'id="scan-status"')<strpos($view,'id="scan-video"')&&str_contains($js,'flash(kind,fill(msg,v))'));
check('camera-on indicator',str_contains($view,'id="scan-live"')&&str_contains($js,'if(live)live.hidden=false;'));
check('iOS sound: AudioContext resumed after the tap',str_contains($js,"if(audio.state==='suspended')audio.resume();"));
check('cancel: button, own dialog (no browser confirm) and reset endpoint with POST/CSRF/permission',str_contains($view,'id="scan-cancel"')&&str_contains($view,'<dialog id="scan-cancel-dialog"')&&!str_contains($js,'confirm(')&&str_contains($idx,"require_post(); \$resetUser=require_perm('loading.confirm'); csrf_check();"));
$ship=$read('app/core/shipments.php');
check('confirm always available; "load anyway" tick sent to the server',str_contains($view,'name="confirm_incomplete"')&&!str_contains($view,'id="scan-confirm" <?=$state')&&str_contains($idx,"\$data['confirm_incomplete']=(string)(\$_POST['confirm_incomplete']??'');"));
$posRule=strpos($ship,"if(\$scanTotal>0&&\$scanDone<\$scanTotal&&(string)(\$d['confirm_incomplete']??'')!=='1')throw new RuntimeException(t('scan_confirm_required'");$posLock=strpos($ship,'GET_LOCK("cmr_shipment_write",10)',strpos($ship,'function mark_loaded'));$posUpdate=strpos($ship,"\$pdo->prepare('UPDATE shipments SET '.\$set.' WHERE sh=?')",strpos($ship,'function mark_loaded'));
check('server enforces the rule inside mark_loaded, after the lock and before the update (any caller, direct POST included)',$posRule!==false&&$posLock<$posRule&&$posRule<$posUpdate);
$posHist=strpos($ship,"add_history(\$sh,'Loaded with unscanned pallets'");$posCommit=strpos($ship,'$pdo->commit();',strpos($ship,'function mark_loaded'));
check('"Loaded with unscanned pallets" written in the same transaction (before commit)',$posHist!==false&&$posHist<$posCommit&&!str_contains($idx,"'Loaded with unscanned pallets'"));
check('cancel blocks new scans and waits for the request in flight before the reset',str_contains($js,'cancelling=true;stop();if(inflight){try{await inflight;}catch(e){}}')&&str_contains($js,'if(sending||cancelling)return;')&&str_contains($js,'function enqueue(code,source){if(cancelling)return;'));
// v1.3.0-pl7: Start lived only in Loading. 2.3.0: the shipment page links to the pallet scan (loading.confirm), but it
// still never confirms a loading by itself (no "loaded" action on the page)
check('shipment page never confirms a loading itself; the scan link needs loading.confirm',!str_contains($read('app/views/detail.php'),'name="action" value="loaded"')&&str_contains($read('app/views/detail.php'),"\$palletRows&&can('loading.confirm')"));
check('reference rows: input no longer squeezed into a 20 px column',str_contains($css,'.refrow{grid-template-columns:minmax(0,1fr) 34px!important}')&&str_contains($css,'.refrow:has(.po-field:not([style*="none"]))'));
// bugs found by PHPStan (level 1) on the server
$settings=$read('app/views/settings.php');
check('system logo upload: $root is defined inside the upload function (was /storage/uploads)',(bool)preg_match('/function store_system_brand_upload\(.*?\$root=dirname\(__DIR__,2\);.*?\$uploadDir=\$root\.\'\/storage\/uploads\';/s',$settings));
check('new customer: identity key uses the real postcode/city ($postcodeCity, not undefined $pc)',str_contains($read('app/views/customers.php'),"'postcode_city'=>\$postcodeCity,'country_iso'=>\$iso]);")&&!str_contains($read('app/views/customers.php'),"'postcode_city'=>\$pc,"));
check('PHPStan config keeps library classes discoverable and loads the QR constants',str_contains($read('phpstan.neon'),"analyse:")&&str_contains($read('phpstan-bootstrap.php'),"app/Lib/QR/qrconst.php"));
foreach(['en','pt','nl'] as $l){$L=require "$root/lang/$l.php";check("$l: logo help no longer mentions SVG",!str_contains($L['upload_logo_help'],'SVG')&&!str_contains($L['system_upload_help'],'SVG'));
 $miss=array_filter(['loading_start','scan_looking','scan_confirm_incomplete','scan_cancel','scan_cancel_title','scan_cancel_text','scan_cancel_keep','scan_cancel_confirm','scan_confirm_required'],fn($k)=>empty($L[$k]));check("$l has the pl3 texts",!$miss);}
exit($fail===0?0:1);
