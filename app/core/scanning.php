<?php
declare(strict_types=1);
/*
 * v1.3.0-pl1: loading by pallet scan. The label QR carries "<pallet code>.<6-char HMAC token>" (see pallet_token()).
 * Every scan is recorded in scan_events; the first valid scan of a pallet fills pallets.scanned_*.
 */

/** A bad request (invalid id, id reused with other data): permanent, the client must not retry. Anything else is transient. */
final class ScanRequestException extends RuntimeException {}

/** Parses a scanned or typed value. Returns ['code'=>..., 'token'=>?string] or null. */
function pallet_scan_parse(string $raw): ?array {
    $raw=strtoupper(trim($raw));
    if($raw===''||strlen($raw)>120)return null;
    // The SH part may contain "-" (sequential numbering "NL2611-0001", typed manual SH); the anchored "-Pnn" suffix keeps it unambiguous.
    // Length: pallets.code and scan_events.pallet_code are VARCHAR(30); a longer code is not ours (and would fail the insert).
    if(preg_match('/^([A-Z0-9][A-Z0-9-]{2,25}-P\d{2,3})\.([A-Z2-7]{6})$/',$raw,$m))return strlen($m[1])<=30?['code'=>$m[1],'token'=>$m[2]]:null;
    if(preg_match('/^([A-Z0-9][A-Z0-9-]{2,25}-P\d{2,3})$/',$raw,$m))return strlen($m[1])<=30?['code'=>$m[1],'token'=>null]:null;
    return null;
}

/** Pallets of a shipment with their scan state. */
function pallet_scan_state(PDO $pdo,string $sh): array {
    $q=$pdo->prepare("SELECT pallet_no,code,scanned_at,scanned_by,scan_source FROM pallets WHERE sh=? AND status='active' ORDER BY pallet_no");
    $q->execute([$sh]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $scanned=0;foreach($rows as $r)if($r['scanned_at']!==null)$scanned++;
    return ['pallets'=>$rows,'scanned'=>$scanned,'total'=>count($rows)];
}

/**
 * Records one scan for shipment $sh. $source: camera | manual. $clientEventId makes retries idempotent.
 * Manual entries may be the full code or just the pallet number ("3"); they carry no token and are marked manual.
 * Results: ok, duplicate, wrong_shipment, invalid, invalid_token, unknown, void, not_pending.
 */
function pallet_scan_record(PDO $pdo,string $sh,string $raw,string $source,string $clientEventId,string $user): array {
    if(!in_array($source,['camera','manual'],true))$source='camera';
    if(!preg_match('/^[0-9a-f-]{36}$/i',$clientEventId))throw new ScanRequestException('Invalid scan id');
    $raw=trim($raw);
    $pdo->beginTransaction();
    try{
        // Idempotent retry: the same client_event_id must carry exactly the same request (shipment, user, source, raw code).
        $seen=$pdo->prepare('SELECT result,pallet_code,sh_found,sh_expected,user_login,raw_code,device_id FROM scan_events WHERE client_event_id=?');$seen->execute([$clientEventId]);
        if($prev=$seen->fetch(PDO::FETCH_ASSOC)){
            $same=(string)$prev['sh_expected']===$sh&&(string)$prev['user_login']===$user&&(string)$prev['device_id']===$source&&(string)$prev['raw_code']===mb_substr($raw,0,120);
            if(!$same){$pdo->rollBack();throw new ScanRequestException('Scan id reused with different data');}
            $pdo->commit();return pallet_scan_response($pdo,$sh,(string)$prev['result'],$prev['pallet_code'],$prev['sh_found'],true);
        }

        $s=$pdo->prepare('SELECT sh,cmr_status,loading_status FROM shipments WHERE sh=? FOR UPDATE');$s->execute([$sh]);$ship=$s->fetch(PDO::FETCH_ASSOC);
        $result='invalid';$palletCode=null;$shFound=null;
        if(!$ship||$ship['cmr_status']==='Cancelled'||$ship['loading_status']!=='Pending'){$result='not_pending';}
        else{
            $parsed=null;
            if($source==='manual'&&preg_match('/^\d{1,3}$/',$raw)){
                $n=$pdo->prepare("SELECT code FROM pallets WHERE sh=? AND pallet_no=? AND status='active'");$n->execute([$sh,(int)$raw]);
                $c=$n->fetchColumn();if($c!==false)$parsed=['code'=>(string)$c,'token'=>null];else $result='unknown';
            } else $parsed=pallet_scan_parse($raw);
            if($parsed!==null){
                $palletCode=$parsed['code'];
                if($parsed['token']===null&&$source!=='manual')$result='invalid_token';
                elseif($parsed['token']!==null&&!hash_equals(pallet_token($parsed['code']),$parsed['token']))$result='invalid_token';
                else{
                    $p=$pdo->prepare('SELECT sh,pallet_no,status,scanned_at FROM pallets WHERE code=? FOR UPDATE');$p->execute([$parsed['code']]);$pal=$p->fetch(PDO::FETCH_ASSOC);
                    if(!$pal)$result='unknown';
                    elseif((string)$pal['sh']!==$sh){$result='wrong_shipment';$shFound=(string)$pal['sh'];}
                    elseif($pal['status']!=='active')$result='void';
                    elseif($pal['scanned_at']!==null)$result='duplicate';
                    else{
                        $seqQ=$pdo->prepare('SELECT COALESCE(MAX(scan_seq),0)+1 FROM pallets WHERE sh=?');$seqQ->execute([$sh]);$seq=(int)$seqQ->fetchColumn();
                        $pdo->prepare('UPDATE pallets SET scanned_at=UTC_TIMESTAMP(),scanned_by=?,scan_seq=?,scan_source=? WHERE code=? AND scanned_at IS NULL')->execute([$user,$seq,$source,$parsed['code']]);
                        $result='ok';
                    }
                }
            }
        }
        $pdo->prepare('INSERT INTO scan_events(client_event_id,ts,user_login,device_id,raw_code,result,sh_expected,sh_found,pallet_code) VALUES(?,UTC_TIMESTAMP(),?,?,?,?,?,?,?)')
            ->execute([$clientEventId,$user,$source,mb_substr($raw,0,120),$result,$sh,$shFound,$palletCode]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    return pallet_scan_response($pdo,$sh,$result,$palletCode,$shFound,false);
}

function pallet_scan_response(PDO $pdo,string $sh,string $result,?string $palletCode,?string $shFound,bool $replayed): array {
    $state=pallet_scan_state($pdo,$sh);$no=null;
    if($palletCode!==null&&preg_match('/-P(\d{2,3})$/',$palletCode,$m))$no=(int)$m[1];
    return ['ok'=>true,'result'=>$result,'pallet_no'=>$no,'pallet_code'=>$palletCode,'sh_found'=>$shFound,'replayed'=>$replayed,'scanned'=>$state['scanned'],'total'=>$state['total'],
        'pallets'=>array_map(static fn($r)=>['no'=>(int)$r['pallet_no'],'scanned'=>$r['scanned_at']!==null,'source'=>$r['scan_source']],$state['pallets'])];
}

/** v1.3.0-pl3: cancel a scan session for a shipment that is still waiting for loading. Returns how many pallets were reset. */
function pallet_scan_reset(PDO $pdo,string $sh,string $user): int {
    $pdo->beginTransaction();
    try{
        $s=$pdo->prepare('SELECT cmr_status,loading_status FROM shipments WHERE sh=? FOR UPDATE');$s->execute([$sh]);$ship=$s->fetch(PDO::FETCH_ASSOC);
        if(!$ship||$ship['cmr_status']==='Cancelled'||$ship['loading_status']!=='Pending'){$pdo->rollBack();throw new ScanRequestException('Shipment not pending');}
        $u=$pdo->prepare("UPDATE pallets SET scanned_at=NULL,scanned_by=NULL,scan_seq=NULL,scan_source=NULL WHERE sh=? AND scanned_at IS NOT NULL");$u->execute([$sh]);$n=$u->rowCount();
        if(function_exists('add_history'))add_history($sh,'Loading scan cancelled',null,['pallets_reset'=>$n],null,'Scan session cancelled by '.$user);
        $pdo->commit();return $n;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

