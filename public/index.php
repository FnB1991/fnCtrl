<?php
declare(strict_types=1);
if(!defined('FNCONTROL_TEST_BOOTSTRAP'))require dirname(__DIR__).'/app/core/bootstrap.php';
$lang=current_lang();$T=require dirname(__DIR__)."/lang/$lang.php";
// v1.2.7-pl22: the web server sends every unknown path to index.php; answer those with a real 404, not the app.
if(!fn_request_path_is_front_controller((string)($_SERVER['REQUEST_URI']??'/'),(string)($_SERVER['SCRIPT_NAME']??'/index.php'))){fn_send_plain_not_found((string)($_SERVER['SCRIPT_NAME']??'/index.php'));}
if (!empty($_SESSION['pending_2fa']) && empty($_SESSION['uid'])) { $pending=$_SESSION['pending_2fa']; if (time()-(int)($pending['started_at']??0)>300) unset($_SESSION['pending_2fa']); else redirect('login.php?step=2fa'); }
$p=(string)($_GET['p']??'dashboard');
if($p==='label-test'){require_login();redirect(app_url('page-setup',['tab'=>'label']));}
if($p==='user-dialog'){require_perm('admin.users');require dirname(__DIR__).'/app/views/user-dialog.php';return;}
if ($p==='print-event') { require_post();csrf_check();require_perm('shipments.print');$sh=(string)($_POST['sh']??'');$kind=(string)($_POST['kind']??'');if(!get_shipment($sh)||!in_array($kind,['cmr','labels'],true)||($kind==='labels'&&!license_feature('labels'))){http_response_code(400);exit(h(t('err_invalid_print_event')));}add_print_history_once($sh,$kind==='cmr'?'CMR PDF prepared':'Labels generated');if((string)($_POST['ajax']??'')==='1'){header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true]);exit;}header('Location: '.app_url($kind==='cmr'?'pdf-cmr':'pdf-labels',['sh'=>$sh]));exit; }
if ($p==='keepalive') {
    require_post(); csrf_check(); require_login();
    $_SESSION['last_activity']=time();
    header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>true,'last_activity'=>$_SESSION['last_activity']]); exit;
}
if ($p==='session-status') {
    require_login(); [$idle,$absolute]=session_limits(); $last=(int)($_SESSION['last_activity']??time()); $login=(int)($_SESSION['login_at']??time());
    $remaining=max(0,min($last+$idle,$login+$absolute)-time()); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>true,'remaining_seconds'=>$remaining,'last_activity'=>$last]); exit;
}
if ($p==='country-iso') {
    require_perm('customers.view');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['iso'=>country_iso((string)($_GET['country']??''))],JSON_UNESCAPED_UNICODE);
    exit;
}
if ($p==='loading-data') {
    require_perm('loading.view');
    $rows=db()->query("SELECT s.sh,s.company,s.country_iso,s.pallets,s.ctn,s.planned_carrier,GROUP_CONCAT(COALESCE(NULLIF(r.crn_display,''), r.ref_value) ORDER BY r.position SEPARATOR ', ') crns,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active') pallet_total,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active' AND p.scanned_at IS NOT NULL) pallet_scanned FROM shipments s LEFT JOIN shipment_refs r ON r.sh=s.sh WHERE s.cmr_status='Printed' AND s.loading_status='Pending' GROUP BY s.sh ORDER BY s.cmr_date,s.sh")->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){$row['qty_text']=qty_label((int)$row['ctn']);unset($row['ctn']);$row['pallet_total']=(int)$row['pallet_total'];$row['pallet_scanned']=(int)$row['pallet_scanned'];}unset($row);
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode(['ok'=>true,'rows'=>$rows],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
if ($p==='loading-scan' || $p==='lookup') {
    // v1.3.0-pl1 / 2026-11-26: the camera is allowed on these two pages only; every other page keeps camera=() from bootstrap.
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), payment=(), usb=()',true);
}
if ($p==='csrf-token') {
    // v1.3.0-pl1: lets a long-open scan page renew its CSRF token (same-origin JSON, never cached) and resend its queue.
    require_login(); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode(['ok'=>true,'token'=>csrf_token(),'login'=>(string)(current_user()['login']??'')]); exit;
}
if ($p==='loading-scan-api') {
    // v1.3.0-pl1: one pallet scan (camera or typed). JSON in/out, idempotent per client_event_id.
    require_post(); $scanUser=require_perm('loading.confirm'); csrf_check();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    // A queued scan belongs to the user who made it: never record it under a different signed-in user (409, kept queued).
    if((string)($_POST['expected_user']??'')!==(string)($scanUser['login']??'')){http_response_code(409);echo json_encode(['ok'=>false,'user_mismatch'=>true,'error'=>t('scan_other_user')]);exit;}
    // 2026-11-24 (issue #3): 'sh' may be a single SH (unchanged path, exactly as before) or a comma-separated list
    // from a combined scan session (Camada 2) -- only the >1 case uses the new group function.
    $scanShList=array_values(array_filter(array_map('trim',explode(',',trim((string)($_POST['sh']??'')))),static fn($v)=>$v!==''));
    try {
        $scanResult=count($scanShList)>1
            ?pallet_scan_record_group(db(),$scanShList,(string)($_POST['code']??''),(string)($_POST['source']??'camera'),(string)($_POST['client_event_id']??''),(string)($scanUser['login']??''))
            :pallet_scan_record(db(),trim((string)($_POST['sh']??'')),(string)($_POST['code']??''),(string)($_POST['source']??'camera'),(string)($_POST['client_event_id']??''),(string)($scanUser['login']??''));
        echo json_encode($scanResult,JSON_UNESCAPED_UNICODE);
    }
    // 422 only for a bad request (the client drops it); any other failure (deadlock, DB down…) is 503 so the
    // queued scan is retried with the same client_event_id and is never lost.
    catch(ScanRequestException $e) { error_log('[fnControl][scan] rejected: '.$e->getMessage()); http_response_code(422); echo json_encode(['ok'=>false,'error'=>t('scan_network_error')]); }
    catch(Throwable $e) { error_log('[fnControl][scan] transient: '.$e->getMessage()); http_response_code(503); header('Retry-After: 3'); echo json_encode(['ok'=>false,'retry'=>true,'error'=>t('scan_network_error')]); }
    exit;
}
if ($p==='lookup-scan-api') {
    // 2026-11-26: pure lookup -- parses a pallet code (with or without its HMAC token) or a bare shipment code and
    // returns which shipment to open. Never records anything (contrast with loading-scan-api) and never requires
    // the pallet's token to match: shipments.view already lets this user open any shipment via the Shipments list,
    // so there is nothing extra to protect by rejecting a typed code with a wrong/missing token here.
    require_post(); require_perm('shipments.view'); csrf_check();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $raw=trim((string)($_POST['code']??''));
    $foundSh=null;
    if($raw!==''){
        $parsed=pallet_scan_parse($raw);
        if($parsed!==null){
            $pq=db()->prepare('SELECT sh FROM pallets WHERE code=?');$pq->execute([$parsed['code']]);
            $foundSh=$pq->fetchColumn()?:null;
        }
        if($foundSh===null){
            $shCandidate=strtoupper($raw);
            if(preg_match('/^[A-Z0-9]{3,24}$/',$shCandidate)){
                $sq=db()->prepare('SELECT sh FROM shipments WHERE sh=?');$sq->execute([$shCandidate]);
                $foundSh=$sq->fetchColumn()?:null;
            }
        }
    }
    echo json_encode($foundSh!==null?['ok'=>true,'sh'=>$foundSh]:['ok'=>false,'error'=>'not_found'],JSON_UNESCAPED_UNICODE);
    exit;
}
if ($p==='loading-scan-reset') {
    // v1.3.0-pl3: cancel a scan session: the shipment's pallets go back to "not scanned" (scan_events keep the audit trail).
    require_post(); $resetUser=require_perm('loading.confirm'); csrf_check();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $resetShList=array_values(array_filter(array_map('trim',explode(',',trim((string)($_POST['sh']??'')))),static fn($v)=>$v!==''));
    try {
        $n=count($resetShList)>1?pallet_scan_reset_group(db(),$resetShList,(string)($resetUser['login']??'')):pallet_scan_reset(db(),trim((string)($_POST['sh']??'')),(string)($resetUser['login']??''));
        echo json_encode(['ok'=>true,'reset'=>$n]);
    }
    catch(ScanRequestException $e) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>t('err_unavailable_loading')]); }
    catch(Throwable $e) { error_log('[fnControl][scan-reset] '.$e->getMessage()); http_response_code(503); echo json_encode(['ok'=>false,'error'=>t('scan_network_error')]); }
    exit;
}
if ($p==='loading-save') {
    require_post(); require_perm('loading.confirm'); csrf_check();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    try {
        $choice=trim((string)($_POST['carrier_choice']??''));
        if($choice==='__other__') $carrier=trim((string)($_POST['other_carrier']??''));
        else {
            $q=db()->prepare('SELECT name FROM carriers WHERE active=1 AND name=? LIMIT 1'); $q->execute([$choice]);
            $carrier=(string)($q->fetchColumn()?:'');
        }
        if($carrier==='') throw new RuntimeException(t('err_actual_carrier'));
        if(mb_strlen($carrier)>150) throw new RuntimeException(t('err_carrier_too_long'));
        $sh=trim((string)($_POST['sh']??''));
        $data=['loaded_carrier'=>$carrier,'truck_plate'=>trim((string)($_POST['truck_plate']??'')),'load_notes'=>trim((string)($_POST['load_notes']??'')),'loaded_at_local'=>trim((string)($_POST['loaded_at_local']??'')),'responsible'=>(string)($_POST['responsible']??'')];
        $data['confirm_incomplete']=(string)($_POST['confirm_incomplete']??'');
        mark_loaded($sh,$data); flash('ok',t('shipment_marked_loaded'));
        echo json_encode(['ok'=>true]);
    } catch(Throwable $e) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); }
    exit;
}
if ($p==='loading-save-batch') {
    // 2026-11-24 (issue #3): confirms several pending, fully-scanned shipments at once with one carrier/plate/time --
    // same validation and the same mark_loaded() under the hood as the single-shipment loading-save above, just
    // looped by mark_loaded_batch() with a shared loading_event_id.
    require_post(); require_perm('loading.confirm'); csrf_check();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    try {
        $choice=trim((string)($_POST['carrier_choice']??''));
        if($choice==='__other__') $carrier=trim((string)($_POST['other_carrier']??''));
        else {
            $q=db()->prepare('SELECT name FROM carriers WHERE active=1 AND name=? LIMIT 1'); $q->execute([$choice]);
            $carrier=(string)($q->fetchColumn()?:'');
        }
        if($carrier==='') throw new RuntimeException(t('err_actual_carrier'));
        if(mb_strlen($carrier)>150) throw new RuntimeException(t('err_carrier_too_long'));
        $shList=(array)($_POST['sh']??[]);
        $data=['loaded_carrier'=>$carrier,'truck_plate'=>trim((string)($_POST['truck_plate']??'')),'load_notes'=>trim((string)($_POST['load_notes']??'')),'loaded_at_local'=>trim((string)($_POST['loaded_at_local']??'')),'responsible'=>(string)($_POST['responsible']??'')];
        $result=mark_loaded_batch($shList,$data);
        flash('ok',t('shipments_marked_loaded',['n'=>(string)count($result['loaded'])]));
        echo json_encode(['ok'=>true,'loaded'=>$result['loaded']]);
    } catch(BatchLoadException $e) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'loaded'=>$e->loaded]); }
    catch(Throwable $e) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); }
    exit;
}
if($p==='customers-verify-batch'){
    require_post();require_perm('customers.review');csrf_check();
    if(((current_user()['role']??'')!=='admin')){http_response_code(403);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>'Admins only']);exit;} // v1.3.0-pl7
    if(!license_feature('verification')){require_login();license_module_denied('verification');} // v1.4.0-pl6
    if(!license_writable()){require_login();http_response_code(403);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>t('license_readonly_action')]);exit;} // v1.4.0-pl6: read-only = no writes
    if(setting('customer_bulk_verify','1')!=='1'){http_response_code(403);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>'Bulk verification is disabled']);exit;}
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    $dir=dirname(__DIR__).'/storage/verification';if(!is_dir($dir)&&!mkdir($dir,0750,true)&&!is_dir($dir)){http_response_code(500);echo json_encode(['ok'=>false,'error'=>'Verification storage unavailable']);exit;}
    $fp=fopen($dir.'/bulk.lock','c');if(!$fp||!flock($fp,LOCK_EX|LOCK_NB)){http_response_code(409);echo json_encode(['ok'=>false,'error'=>'Another verification process is running']);exit;}
    try{
        if(customer_nominatim_pause_remaining()>0){echo json_encode(['ok'=>true,'processed'=>0,'done'=>true,'paused'=>true]);exit;}
        $after=max(0,(int)($_POST['after_id']??0));$limit=max(1,min(5,(int)($_POST['limit']??5)));
        $r=customer_bulk_verify_batch($limit,$after,false);$r['paused']=customer_nominatim_pause_remaining()>0;$r['ok']=true;
        echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    }catch(Throwable $e){http_response_code(500);echo json_encode(['ok'=>false,'error'=>'Verification batch failed']);error_log('[fnControl][customer-bulk-verify] '.$e->getMessage());}
    finally{flock($fp,LOCK_UN);fclose($fp);}
    exit;
}
try {
 // v1.3.0-pl2: the old preview pages now go to the single print page (bookmarks keep working).
 if(in_array($p,['print-cmr','print-labels','both'],true)){require_perm('shipments.print');redirect(app_url('print-docs',['sh'=>(string)($_GET['sh']??''),'only'=>$p==='print-cmr'?'cmr':($p==='print-labels'?'labels':''),'first'=>(string)($_GET['first']??''),'auto'=>'1']));}
 if($p==='print-cmr'){require_perm('shipments.print');$sh=(string)($_GET['sh']??'');page_header(t('cmr_print_preview'));echo '<div class="alert warn">'.h(t('print_instructions')).'</div><form method="post" action="'.h(app_url('print-event')).'">'.csrf_field().'<input type="hidden" name="sh" value="'.h($sh).'"><input type="hidden" name="kind" value="cmr"><button class="btn primary" data-pdf-generate data-generating-label="'.h(t('generating')).'">'.h(t('print_cmr_action')).'</button></form><iframe title="CMR PDF" style="width:100%;height:78vh;border:1px solid #ccd2d8;background:white" src="'.h(app_url('pdf-cmr',['sh'=>$sh,'first'=>($_GET['first']??'')])).'"></iframe>';page_footer();exit;}
 if($p==='print-labels'){require_perm('shipments.print');$sh=(string)($_GET['sh']??'');page_header(t('label_print_preview'));echo '<div class="alert warn">'.h(t('label_print_instructions')).'</div><form method="post" action="'.h(app_url('print-event')).'">'.csrf_field().'<input type="hidden" name="sh" value="'.h($sh).'"><input type="hidden" name="kind" value="labels"><button class="btn primary" data-pdf-generate data-generating-label="'.h(t('generating')).'">'.h(t('print_labels_action')).'</button></form><iframe title="Pallet labels PDF" style="width:100%;height:78vh;border:1px solid #ccd2d8;background:white" src="'.h(app_url('pdf-labels',['sh'=>$sh])).'"></iframe>';page_footer();exit;}
 if($p==='pdf-cmr'){require_perm('shipments.print');$sh=(string)($_GET['sh']??'');cmr_pdf($sh);}
 if(in_array($p,['pdf-labels','print-labels','pdf-label-test','label-test-pdf'],true)&&!license_feature('labels')){require_login();license_module_denied('labels');} // v1.4.0-pl6
 if($p==='pdf-labels'){require_perm('shipments.print');$sh=(string)($_GET['sh']??'');labels_pdf($sh);}
 if($p==='both'){require_perm('shipments.print');$sh=(string)($_GET['sh']??'');page_header(t('documents_ready'));echo '<div class="card"><p>'.h(t('documents_ready_text')).'</p><div class="actions"><a class="btn primary" target="_blank" rel="noopener" href="'.h(app_url('print-cmr',['sh'=>$sh,'first'=>1])).'">'.h(t('open_cmr_pdf')).'</a><a class="btn" target="_blank" rel="noopener" href="'.h(app_url('print-labels',['sh'=>$sh])).'">'.h(t('open_labels_pdf')).'</a></div></div>';page_footer();exit;}
 if($p==='calibration'){require_perm('admin.page_setup');calibration_pdf();}
 if($p==='pdf-label-test'){require_perm('admin.page_setup');label_test_pdf();}
 if($p==='label-test-pdf'){require_perm('admin.page_setup');label_test_pdf();}
 if($p==='download-backup'){require_perm('admin.database');$f=basename((string)($_GET['file']??''));$path=dirname(__DIR__).'/storage/backups/'.$f;if(!str_ends_with($f,'.sql.gz')||!is_file($path)){http_response_code(404);exit('Not found');}header('Content-Type: application/gzip');header('Content-Disposition: attachment; filename="'.$f.'"');header('Content-Length: '.filesize($path));readfile($path);exit;}
 $routes=['dashboard','setup','references','license','new','shipments','loading','loading-scan','lookup','print-docs','customers','customers-review','customers-verify-batch','carriers','users','settings','history','password','update-database','system-update','integrity','label-test','page-setup','changelog','search','pdf-label-test','download-backup','view','api-customers','loading-data','loading-save','loading-save-batch','session-status','both','detail','print-cmr','print-labels','print-event'];
 if(!in_array($p,$routes,true)){http_response_code(404);$p='not-found';}
 if($p==='api-customers'){
   require_perm('customers.view');header('Content-Type: application/json');$q='%'.trim((string)($_GET['q']??'')).'%';
   $st=db()->prepare('SELECT id,company,street,postcode_city,country,country_iso FROM customers WHERE active=1 AND (company LIKE ? OR postcode_city LIKE ?) ORDER BY company LIMIT 20');$st->execute([$q,$q]);echo json_encode($st->fetchAll());exit;
 }
 if($p==='view')$p='shipments';
 $routePerms=['license'=>'admin.settings','dashboard'=>'dashboard.view','new'=>'shipments.create','shipments'=>'shipments.view','loading'=>'loading.view','loading-scan'=>'loading.confirm','lookup'=>'shipments.view','print-docs'=>'shipments.print','customers'=>'customers.view','customers-review'=>'customers.view','carriers'=>'carriers.view','users'=>'admin.users','settings'=>'admin.settings','history'=>'history.view','update-database'=>'admin.database','system-update'=>'admin.updates','integrity'=>'admin.integrity','label-test'=>'admin.page_setup','page-setup'=>'admin.page_setup','detail'=>'shipments.view'];
 if(isset($routePerms[$p])) { $perm=$routePerms[$p]; if($p==='new' && isset($_GET['edit']))$perm='shipments.correct'; require_perm($perm); }
 $file=dirname(__DIR__).'/app/views/'.$p.'.php';
 if(!is_file($file))$file=dirname(__DIR__).'/app/views/not-found.php';
 require $file;
} catch(Throwable $e){$requestId=bin2hex(random_bytes(8));error_log('[fnControl]['.$requestId.'] '.$e);http_response_code(500);$assetDir=__DIR__.'/assets';$cssVersion=(string)(@filemtime($assetDir.'/app.css')?:1);echo '<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="assets/app.css?v='.rawurlencode($cssVersion).'"><title>fnControl error</title></head><body><main><h1>fnControl</h1><div class="alert error">An unexpected error occurred. Reference: '.h($requestId).'</div><a class="btn" href="index.php">Back</a></main></body></html>';}
