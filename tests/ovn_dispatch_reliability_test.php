<?php
declare(strict_types=1);
// overnight 2026-11-22: dispatch reliability fixes (scanner, printing, loading, consultation, user-facing errors).
// Runs the real core functions (SQLite in memory where a database is needed) and the real JS in Node.
$root=dirname(__DIR__);$fail=0;
function ovn_check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
final class OvnSqlitePdo extends PDO{
  public static function tr(string $sql):string{$sql=str_replace(['UTC_TIMESTAMP()'],["datetime('now')"],$sql);return preg_replace('/\s+FOR UPDATE/i','',$sql);}
  public function prepare(string $q,array $o=[]):PDOStatement|false{return parent::prepare(self::tr($q),$o);}
  public function query(string $q,?int $m=null,mixed ...$a):PDOStatement|false{return parent::query(self::tr($q));}
}
$GLOBALS['CONFIG']=['app'=>['app_secret'=>str_repeat('k',40)]];$T=[];
function require_perm(string $perm):array{return ['login'=>'joao','role'=>'operator'];} // mark_loaded() calls it; permissions are not under test here
require "$root/app/core/helpers.php";require "$root/app/core/scanning.php";require "$root/app/core/shipments.php";require "$root/app/core/lang_links.php";

// 1. LH-01/CL-01: labels of shipments whose SH contains "-" (sequential numbering, typed manual SH) scan by camera.
foreach(['NL2611-0001','AB-12-X','NL2611M0001'] as $sh)ovn_check("parse QR of SH $sh",pallet_scan_parse(strtolower($sh).'-p01.abcdef')===['code'=>$sh.'-P01','token'=>'ABCDEF']);
ovn_check('parse: SH may not start with "-" and keeps the 30-character code limit',pallet_scan_parse('-AB1-P01.ABCDEF')===null&&pallet_scan_parse(str_repeat('A',27).'-P01.ABCDEF')===null&&pallet_scan_parse(str_repeat('A',26).'-P01.ABCDEF')!==null);
ovn_check('parse: a 31-character code (26-character SH + -P001) is refused, never sent to the VARCHAR(30) columns',pallet_scan_parse(str_repeat('A',26).'-P001.ABCDEF')===null&&pallet_scan_parse(str_repeat('A',26).'-P001')===null&&pallet_scan_parse(str_repeat('A',25).'-P001.ABCDEF')!==null);
ovn_check('parse: rubbish still rejected',pallet_scan_parse('https://evil.example/x')===null&&pallet_scan_parse('NL2611-0001-P01.ABC')===null);
$pdo=new OvnSqlitePdo('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE shipments(sh TEXT PRIMARY KEY,cmr_status TEXT,loading_status TEXT)");
$pdo->exec("CREATE TABLE pallets(id INTEGER PRIMARY KEY,sh TEXT,pallet_no INTEGER,code TEXT UNIQUE,status TEXT,scanned_at TEXT,scanned_by TEXT,scan_seq INTEGER,scan_source TEXT,UNIQUE(sh,pallet_no))");
$pdo->exec("CREATE TABLE scan_events(id INTEGER PRIMARY KEY,client_event_id TEXT UNIQUE,ts TEXT,user_login TEXT,device_id TEXT,raw_code TEXT,result TEXT,sh_expected TEXT,sh_found TEXT,pallet_code TEXT)");
foreach([['NL2611-0001',2],['NL2611-0002',1]] as [$sh,$n]){$pdo->prepare("INSERT INTO shipments VALUES(?,'Printed','Pending')")->execute([$sh]);for($i=1;$i<=$n;$i++)$pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active')")->execute([$sh,$i,$sh.'-P0'.$i]);}
$qr=fn(string $code)=>$code.'.'.pallet_token($code);$eid=fn()=>sprintf('%08x-%04x-4%03x-8%03x-%012x',random_int(0,0xffffffff),random_int(0,0xffff),random_int(0,0xfff),random_int(0,0xfff),random_int(0,0xffffffffffff));
$r=pallet_scan_record($pdo,'NL2611-0001',$qr('NL2611-0001-P01'),'camera',$eid(),'joao');ovn_check('camera scan of a hyphenated SH label: ok, signature checked',$r['result']==='ok'&&$r['scanned']===1&&$r['pallet_no']===1);
$r=pallet_scan_record($pdo,'NL2611-0001',$qr('NL2611-0002-P01'),'camera',$eid(),'joao');ovn_check('hyphenated SH: wrong shipment detected by camera again',$r['result']==='wrong_shipment'&&$r['sh_found']==='NL2611-0002');
$r=pallet_scan_record($pdo,'NL2611-0001','NL2611-0001-P02.AAAAAA','camera',$eid(),'joao');ovn_check('hyphenated SH: forged token still rejected',$r['result']==='invalid_token');

// 2. CL-04: a correction that brings back a voided pallet does not bring back its old scan.
$ship=(string)file_get_contents("$root/app/core/shipments.php");
ovn_check('correction resets the scan of reactivated pallets before the upsert',preg_match('/\$pdo->prepare\("(UPDATE pallets SET scanned_at=NULL,scanned_by=NULL,scan_seq=NULL,scan_source=NULL WHERE sh=\? AND status=\'void\' AND pallet_no<=\?)"\)->execute\(\[\$sh,\(int\)\$d\[\'pallets\'\]\]\);\s*\$ins=\$pdo->prepare\("INSERT INTO pallets/',$ship,$m)===1);
$resetSql=$m[1]??"UPDATE pallets SET sh=sh WHERE sh=? AND pallet_no<=?"; // statement missing: run a no-op so the checks below report FAIL instead of crashing
$pdo->exec("INSERT INTO shipments VALUES('SH5','Printed','Pending')");
for($i=1;$i<=5;$i++)$pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status,scanned_at,scanned_by,scan_seq,scan_source) VALUES('SH5',?,?,?,?,?,?,?)")->execute([$i,'SH5-P0'.$i,$i>=4?'void':'active',$i>=2?'2026-11-21 10:00:00':null,$i>=2?'joao':null,$i>=2?$i:null,$i>=2?'camera':null]);
$pdo->prepare($resetSql)->execute(['SH5',4]); // correction from 3 back to 4 pallets
$pdo->exec("UPDATE pallets SET status='active' WHERE sh='SH5' AND pallet_no<=4"); // what the upsert does
$row=fn(int $n)=>$pdo->query("SELECT status,scanned_at,scan_source FROM pallets WHERE sh='SH5' AND pallet_no=$n")->fetch(PDO::FETCH_ASSOC);
ovn_check('reactivated pallet 4 starts unscanned',$row(4)['status']==='active'&&$row(4)['scanned_at']===null&&$row(4)['scan_source']===null);
ovn_check('still voided pallet 5 keeps its old scan (audit), active pallets 2-3 keep theirs',$row(5)['scanned_at']!==null&&$row(2)['scanned_at']!==null&&$row(3)['scanned_at']!==null);
$cnt=$pdo->query("SELECT COUNT(*) total,SUM(CASE WHEN scanned_at IS NOT NULL THEN 1 ELSE 0 END) done FROM pallets WHERE sh='SH5' AND status='active'")->fetch(PDO::FETCH_ASSOC);
ovn_check('loading control counts 2 of 4 scanned (not a false "complete")',(int)$cnt['total']===4&&(int)$cnt['done']===2);

// 3. LH-02/SEC-04: mark_loaded() limits apply to every entry point, before any database work.
$ml=function(array $extra):string{try{mark_loaded('NL2611-0001',array_merge(['loaded_carrier'=>'DHL','truck_plate'=>'','load_notes'=>'','loaded_at_local'=>'x'],$extra));}catch(RuntimeException $e){return $e->getMessage();}return 'accepted';};
ovn_check('truck plate over 40 characters refused with a translated text',$ml(['truck_plate'=>str_repeat('A',41)])==='err_truck_plate_too_long');
ovn_check('load notes over 500 characters refused with a translated text',$ml(['load_notes'=>str_repeat('n',501)])==='err_load_notes_too_long');
ovn_check('carrier over 150 characters refused on every entry point',$ml(['loaded_carrier'=>str_repeat('c',151)])==='err_carrier_too_long');
ovn_check('limits are inclusive (40 / 500 / 150 pass on to the date check)',$ml(['truck_plate'=>str_repeat('A',40),'load_notes'=>str_repeat('n',500),'loaded_carrier'=>str_repeat('c',150)])==='err_loaded_at_invalid');

// 4. LH-02/CL-07: database errors never reach the screen; business rule texts do.
$prevLog=ini_set('error_log',PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null');
$pdoMsg=user_error_message(new PDOException("SQLSTATE[22001]: Data too long for column 'truck_plate'"),'test');
ovn_check('PDO error replaced by the generic text with a reference',str_starts_with($pdoMsg,'err_internal_ref')&&!str_contains($pdoMsg,'SQLSTATE')&&!str_contains($pdoMsg,'truck_plate'));
$T=['err_internal_ref'=>'Problem, reference {ref}.'];$withRef=user_error_message(new PDOException('x'),'test');$T=[];
ovn_check('generic text carries an 8-character reference',preg_match('/^Problem, reference [0-9a-f]{8}\.$/',$withRef)===1);
ovn_check('internal PHP error (TypeError) replaced too',str_starts_with(user_error_message(new TypeError('Argument #1 ($x) must be of type string'),'test'),'err_internal_ref'));
ovn_check('business rule text shown as it is',user_error_message(new RuntimeException('The truck plate can have at most 40 characters.'),'test')==='The truck plate can have at most 40 characters.');
if($prevLog!==false)ini_set('error_log',(string)$prevLog);
$idx=(string)file_get_contents("$root/public/index.php");$views=['shipments','detail','new','settings'];
ovn_check('loading-save: no raw exception text in the JSON, 503 for internal failures',!str_contains($idx,"echo json_encode(['ok'=>false,'error'=>\$e->getMessage()]); }")&&str_contains($idx,"\$userError=user_error_message(\$e,'loading-save');"));
foreach($views as $v){$src=(string)file_get_contents("$root/app/views/$v.php");ovn_check("$v.php: flash/JSON errors go through user_error_message()",str_contains($src,'user_error_message($e,')&&!str_contains($src,"flash('error',\$e->getMessage())"));}

// 5. CL-02: a cancelled shipment can no longer be printed (PDF, print page, print event, reprint, detail buttons).
$child=<<<'CHILD'
function get_shipment(string $sh): ?array { return ['sh'=>'NL2611-0001','cmr_status'=>$GLOBALS['argv'][2],'printed_at'=>$GLOBALS['argv'][3],'pallets'=>1,'loading_status'=>'Pending']; }
function t(string $key,array $vars=[]): string { return 'T:'.$key; }
function setting(string $k,string $d=''): string { return $d; }
register_shutdown_function(static function(){echo "\nHTTP_STATUS=".http_response_code();});
require __ROOT__.'/app/core/documents.php';
if (($argv[1]??'')==='cmr') cmr_pdf('NL2611-0001'); else labels_pdf('NL2611-0001');
CHILD;
$child=str_replace('__ROOT__',var_export($root,true),$child);
$runPdf=function(string $kind,string $status,string $printedAt)use($child):string{$cmd=escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($child).' '.escapeshellarg($kind).' '.escapeshellarg($status).' '.escapeshellarg($printedAt);exec($cmd.' 2>&1',$lines);return implode("\n",$lines);};
$recent=gmdate('Y-m-d H:i:s');$old=gmdate('Y-m-d H:i:s',time()-400*86400);
foreach(['cmr','labels'] as $kind){
  $o=$runPdf($kind,'Cancelled',$recent);ovn_check("$kind PDF of a cancelled shipment: translated 409, no PDF",str_contains($o,'T:err_print_cancelled')&&str_contains($o,'HTTP_STATUS=409')&&!str_contains($o,'%PDF'));
  $o=$runPdf($kind,'Printed',$old);ovn_check("$kind PDF outside the reprint window: translated 409 instead of the generic 500 page",str_contains($o,'T:err_reprint_window')&&str_contains($o,'HTTP_STATUS=409'));
}
$pd=(string)file_get_contents("$root/app/views/print-docs.php");$dt=(string)file_get_contents("$root/app/views/detail.php");$sv=(string)file_get_contents("$root/app/views/shipments.php");
ovn_check('print page refuses a cancelled shipment',str_contains($pd,"if((\$s['cmr_status']??'')==='Cancelled'){flash('error',t('err_print_cancelled'));"));
ovn_check('print event refuses a cancelled shipment (409)',str_contains($idx,"if((\$printShipment['cmr_status']??'')==='Cancelled'){http_response_code(409);"));
ovn_check('reprint from the list refuses a cancelled shipment',str_contains($sv,"if((\$reprintShipment['cmr_status']??'')==='Cancelled')throw new RuntimeException(t('err_print_cancelled'));"));
ovn_check('detail page hides the print buttons of a cancelled shipment',str_contains($dt,"if(can('shipments.print')&&\$s['cmr_status']!=='Cancelled'):"));

ovn_check('scan page: the server stamps the loading time at confirmation (not page-open time, not the device clock)',str_contains($idx,"if((string)(\$_POST['from_scan']??'')==='1')\$data['loaded_at_local']=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\\TH:i');")&&!str_contains((string)file_get_contents("$root/public/assets/loading-scan.js"),'loaded_at_local'));

// 6. LH-09: the Pending / Loaded filters leave cancelled shipments out (list and CSV share the query).
ovn_check('status filter Pending/Loaded excludes cancelled shipments',str_contains($sv,"\$sql.=' AND s.cmr_status<>\\'Cancelled\\' AND s.loading_status=?';"));

// 7. LH-10: loading completeness visible in consultation and history.
foreach(['history','detail'] as $v){$src=(string)file_get_contents("$root/app/views/$v.php");ovn_check("$v.php names the unscanned-pallets and scan-cancelled events",str_contains($src,"'Loaded with unscanned pallets'=>'event_loaded_unscanned'")&&str_contains($src,"'Loading scan cancelled'=>'event_loading_scan_cancelled'"));}
ovn_check('detail pallet table shows how each pallet was scanned (camera / typed)',str_contains($dt,'scanned_at,scanned_by,scan_source FROM pallets')&&str_contains($dt,"t('scan_source_'.\$pr['scan_source'])"));

// 8. CL-09: SH prefix validated in Settings like in the setup wizard; reprint window at least 1 day.
$st=(string)file_get_contents("$root/app/views/settings.php");
ovn_check('settings: SH prefix upper-cased and checked (1-4 letters) before anything is saved',preg_match("/csrf_check\(\);try\{\s*\/\/[^\n]*\n\s*\/\/[^\n]*\n\s*if\(array_key_exists\('sh_prefix',\\\$_POST\)\)\{\\\$_POST\['sh_prefix'\]=strtoupper\(trim\(\(string\)\\\$_POST\['sh_prefix'\]\)\);if\(!preg_match\('\/\^\[A-Z\]\{1,4\}\\\$\/'/",$st)===1);
ovn_check('settings: a reprint window of 0 days (every PDF refused) is not saved',str_contains($st,"if(\$k==='reprint_search_days'&&(!ctype_digit(\$v)||(int)\$v<1))continue;"));

// 9. CL-10: Amazon detection (PO required, Amazon label) no longer matches "amz" inside other names.
foreach(['Amazon Logistics BV'=>true,'AmazonEU'=>true,'AMZN Logistics'=>true,'AMZ FR'=>true,'AMZN_EU'=>true,'AMZN-DE'=>true,'AMZ1'=>true,'AMZL Logistics'=>true,'Hamza Logistics'=>false,'Ramzi GmbH'=>false,'Kamza'=>false,'Amzerk'=>false] as $name=>$want)ovn_check("Amazon detection: $name => ".($want?'yes':'no'),is_amazon_name($name)===$want);
foreach(['public/assets/app.js','public/assets/shipment-form.js'] as $f)ovn_check("$f uses the same Amazon rule as the server",str_contains((string)file_get_contents("$root/$f"),'/amazon|(^|[^a-z])amz[nl]?(?![a-z])/i')&&!str_contains((string)file_get_contents("$root/$f"),'/amazon|amzn|amz/i'));

// 10. UX-01: switching language keeps the page and its parameters.
$_GET=['p'=>'detail','sh'=>'NL2611-0001','auto'=>'1','lang'=>'en','x'=>['a']];
ovn_check('language link keeps page and shipment, drops auto-print',lang_switch_url('pt')==='?p=detail&sh=NL2611-0001&lang=pt');
$_GET=['p'=>'new','edit'=>'NL 1&2'];ovn_check('language link keeps the correction form (encoded)',lang_switch_url('nl')==='?p=new&edit=NL%201%262&lang=nl');
$_GET=[];ovn_check('language link without page goes to the dashboard',lang_switch_url('en')==='?p=dashboard&lang=en');
$render=(string)file_get_contents("$root/app/core/render.php");
ovn_check('header and mobile sheet use lang_switch_url() (escaped)',substr_count($render,"href=\"'.h(lang_switch_url(\$code)).'\"")===2&&!str_contains($render,"&lang='.\$code"));

// 10b. CL-03 / CL-13 / SEC-03 (batch 2).
$docs=(string)file_get_contents("$root/app/core/documents.php");
ovn_check('CMR SH box leaves out only the pre-printed "NL"',str_contains($docs,"'sh'=>str_starts_with((string)\$s['sh'],'NL')?substr((string)\$s['sh'],2):(string)\$s['sh'],")&&!str_contains($docs,"preg_replace('/^[A-Z]{2}/','',\$s['sh'])"));
$cmrSh=fn(string $sh):string=>str_starts_with($sh,'NL')?substr($sh,2):$sh; // same expression as documents.php
ovn_check('CMR SH: NL2611-0001 -> 2611-0001, TEST01 stays TEST01, B2611-0001 stays complete',$cmrSh('NL2611-0001')==='2611-0001'&&$cmrSh('TEST01')==='TEST01'&&$cmrSh('B2611-0001')==='B2611-0001');
ovn_check('typed SH in the manual-sequence format (NL2612M0007) is refused',str_contains($ship,"preg_match('/^'.preg_quote(\$prefix,'/').'\\d{4}M\\d{4,}\$/',\$sh))\$errors[]=t('err_typed_auto');")&&preg_match('/^'.preg_quote('NL','/').'\d{4}M\d{4,}$/','NL2612M0007')===1);
$pw=(string)file_get_contents("$root/app/views/password.php");
ovn_check('password change ends the other sessions of the user, keeps this one',str_contains($pw,"DELETE FROM user_sessions WHERE user_id=? AND session_hash<>?")&&str_contains($pw,"hash('sha256',session_id())"));
ovn_check('password page messages are translated',!str_contains($pw,"'Passwords do not match.'")&&!str_contains($pw,"flash('ok','Password changed.')")&&str_contains($pw,"t('err_passwords_mismatch')"));

// 11. The new interface texts exist in EN, PT and NL.
$keys=['err_passwords_mismatch','password_changed_ok','err_print_cancelled','err_internal_ref','err_truck_plate_too_long','err_load_notes_too_long','event_loaded_unscanned','event_loading_scan_cancelled','field_pallets_scanned','field_pallets_total','field_pallets_reset','scan_source_camera','scan_source_keyboard','scan_source_manual','scan_sending_queue','scan_queue_not_sent'];
foreach(['en','pt','nl'] as $l){$L=require "$root/lang/$l.php";$miss=array_filter($keys,fn($k)=>!isset($L[$k])||trim((string)$L[$k])==='');ovn_check("$l has the new texts".($miss?' (missing: '.implode(',',$miss).')':''),!$miss);ovn_check("$l err_internal_ref has the {ref} placeholder",str_contains((string)($L['err_internal_ref']??''),'{ref}'));}

// 12. JS executed in Node: scan page (expired session, confirm after queued scans, double tap) and print page (refusal not printed).
$node=trim((string)shell_exec('command -v node'));
if($node===''){echo "SKIP node not installed (JS runtime checks not run)\n";}
else{
  foreach(['ovn_loading_scan_confirm.js'=>['expiredKeepsQueue'=>'expired session (401 JSON): scan stays queued','confirmAfterScan'=>'confirm waits for the queued scan','navigatedBack'=>'successful confirm returns to the list','singleConfirm'=>'double tap sends one confirmation','buttonDisabledWhileSaving'=>'confirm button disabled while saving, enabled after a refusal','refusalShown'=>'server refusal shown to the operator'],
           'ovn_shipment_form_once.js'=>['initialised'=>'shipment form script starts on the stub page','firstSubmitGoes'=>'Create CMR: first submission is sent','secondSubmitBlocked'=>'Create CMR: double click blocked','backButtonReenables'=>'Create CMR: usable again after the back button'],
           'ovn_print_docs_refusal.js'=>['refusedNotPrinted'=>'refused document is not printed','refusedNotRecorded'=>'refused document is not recorded as printed','refusedMessageShown'=>'refusal text shown, button usable again','htmlPageGeneric'=>'an HTML page (login, maintenance) is not printed and shows the generic message','pdfPrinted'=>'real PDF is printed','pdfRecorded'=>'real PDF is recorded','pdfDone'=>'real PDF shows "done"']] as $script=>$expect){
    $out=trim((string)shell_exec(escapeshellarg($node).' '.escapeshellarg("$root/tests/js/$script").' 2>&1'));$r=json_decode($out,true);
    foreach($expect as $k=>$label)ovn_check("JS: $label",is_array($r)&&($r[$k]??false)===true);
    if(!is_array($r)||in_array(false,$r,true))echo "  node output: $out\n";
  }
}
exit($fail===0?0:1);
