<?php
declare(strict_types=1);

function validate_shipment(array $d, bool $editing=false): array {
    $errors=[];$company=trim((string)($d['company']??''));
    if($company==='')$errors[]=t('err_company_required');
    $p=filter_var($d['pallets']??null,FILTER_VALIDATE_INT);if($p===false||$p<1||$p>99)$errors[]=t('err_pallets');
    $ctn=filter_var($d['ctn']??null,FILTER_VALIDATE_INT);if($ctn===false||$ctn<0)$errors[]=t('err_qty');
    if(!is_numeric($d['gross_kg']??null)||(float)$d['gross_kg']<0)$errors[]=t('err_gross');
    $net=trim((string)($d['net_kg_manual']??''));if($net!==''&&(!is_numeric($net)||(float)$net<0))$errors[]=t('err_net');
    $lines=array_values(array_filter(array_map('trim',explode("\n",(string)($d['instructions']??'')))));if(count($lines)>4)$errors[]=t('err_instructions');
    $refs=[];$amazon=is_amazon_name($company);
    // v1.4.0-pl4: the installation's own reference format (ref_config(); learned once from existing shipments in pl5)
    $refCfg=ref_config();$refPattern=ref_describe($refCfg['segments']);$refExample=ref_example_text($refCfg);
    for($i=1;$i<=10;$i++){
      $value=mb_strtoupper(trim((string)($d['crn'][$i]??'')),'UTF-8');$po=mb_strtoupper(trim((string)($d['po'][$i]??'')),'UTF-8');if($value===''){if($po!=='')$errors[]=sprintf(t('err_po_no_ref'),$i);continue;}
      $normal=normalize_crn($value);$isCrn=ref_match($value,$refCfg,false)!==null;
      if(!$isCrn&&!$refCfg['extra']&&$refCfg['segments']!==[])$errors[]=t('err_ref_pattern',['n'=>$i,'pattern'=>$refPattern,'example'=>$refExample]);
      if(mb_strlen($value)>40)$errors[]=sprintf(t('err_ref_length'),$i);
      if($amazon&&$po==='')$errors[]=sprintf(t('err_amazon_po'),$i);
      $refs[]=['position'=>$i,'ref_type'=>$isCrn?'crn':'other','ref_value'=>$isCrn?$normal:$value,'crn'=>$isCrn?$normal:'OTHER-'.strtoupper(substr(hash('sha256',$value),0,24)),'typed'=>$value,'po'=>$amazon?$po:''];
    }
    $manual=($d['sh_mode']??'auto')==='manual';
    if(!$manual&&count($refs)===0)$errors[]=t('err_first_ref');
    if($manual){$reason=trim((string)($d['manual_reason']??''));if(mb_strlen($reason)<5||mb_strlen($reason)>200)$errors[]=t('err_manual_reason');}
    $seen=[];foreach($refs as $r){if($r['ref_type']==='crn'){if(isset($seen[$r['ref_value']]))$errors[]=t('err_duplicate_crn');$seen[$r['ref_value']]=true;}}
    $prefix=setting('sh_prefix','NL');$first=$refs[0]['typed']??'';
    $firstOk=$first!==''&&ref_match($first,$refCfg,true)!==null;
    // 2026-11-24: a first reference that follows the installation's format in shape (same block lengths/classes, same
    // date position) but not in the exact text of a literal block -- e.g. the wizard's 3 examples happened to learn a
    // letter block as fixed text that turns out to vary in practice -- is no longer a hard error. The SH is built from
    // its own tail (sh_from_reference_tail()) instead of refusing the shipment or falling through to the disconnected
    // sh_counters sequence. A reference that does not even match the shape (wrong structure entirely) is still refused.
    $firstShape=$first!==''&&ref_shape_match($first,$refCfg);
    // v1.4.0-pl5: an existing shipment keeps its SH, so its (possibly older-format) first reference is not re-checked
    if(!$editing&&!$manual&&$refCfg['mode']==='reference'&&$first!==''&&!$firstOk&&!$firstShape)$errors[]=t('err_sh_format',['pattern'=>$refPattern,'example'=>$refExample]);
    // mode "reference": SH from the first reference (exact match, or tail fallback when the shape matches but a
    // literal block's text does not); mode "sequential": numbered in save_shipment() inside the transaction
    $sh='';
    if(!$manual&&$refCfg['mode']==='reference'&&$first!==''){
        if($firstOk)$sh=sh_from_reference($first,$refCfg,$prefix);
        elseif($firstShape)$sh=sh_from_reference_tail($first,$prefix);
    }
    if($manual&&($d['manual_sh_kind']??'sequence')==='typed'){
      $sh=strtoupper(trim((string)($d['manual_sh']??'')));
      if(!preg_match('/^[A-Z0-9-]{3,20}$/',$sh))$errors[]=t('err_typed_sh');
      if(preg_match('/^'.preg_quote($prefix,'/').'\d{5,}$/',$sh)||preg_match('/^'.preg_quote($prefix,'/').'\d{4}-\d{4,}$/',$sh))$errors[]=t('err_typed_auto');
    }
    return [$errors,$refs,$sh,$amazon,$manual];
}
function customer_snapshot(array $d): array {
    $raw=[
        'company'=>normalize_address_commas(clean_spaces((string)$d['company'])),
        'street'=>trim((string)($d['street']??'')),
        'postcode_city'=>trim((string)($d['postcode_city']??'')),
        'country'=>trim((string)($d['country']??'')),
        'country_iso'=>strtoupper(trim((string)($d['country_iso']??country_iso((string)($d['country']??''))))),
    ];
    if(function_exists('customer_normalize') && setting('customer_auto_normalize','1')==='1')$raw=customer_normalize($raw)['data'];
    return $raw;
}
function find_matching_customer(array $snapshot, ?PDO $pdo=null): ?int {
    $pdo ??= db();
    // The setting controls only fuzzy/normalized identity-key reuse.
    // The exact legacy lookup below remains enabled for backward compatibility.
    if(setting('customer_auto_reuse','1')==='1' && db_column_exists('customers','identity_key')){
        $key=customer_identity_key($snapshot);
        $q=$pdo->prepare('SELECT id FROM customers WHERE active=1 AND identity_key=? ORDER BY id LIMIT 1');
        $q->execute([$key]);$id=$q->fetchColumn();if($id!==false&&$id!==null)return (int)$id;
        // During the 200-row backfill, compare calculated keys for rows not yet populated.
        $q=$pdo->query("SELECT id,company,street,postcode_city,country_iso FROM customers WHERE active=1 AND (identity_key IS NULL OR identity_key='') ORDER BY id");
        while($r=$q->fetch(PDO::FETCH_ASSOC))if(hash_equals($key,customer_identity_key($r)))return (int)$r['id'];
    }
    $rawStreet=(string)($snapshot['street']??'');$rawPc=(string)($snapshot['postcode_city']??'');
    $normalizedStreet=normalize_address_commas($rawStreet);$normalizedPc=normalize_address_commas($rawPc);
    $legacy=$pdo->prepare('SELECT id FROM customers WHERE active=1 AND company=? AND country_iso=? AND ((street=? AND postcode_city=?) OR (street=? AND postcode_city=?)) ORDER BY id LIMIT 1');
    $legacy->execute([(string)$snapshot['company'],(string)($snapshot['country_iso']??''),$rawStreet,$rawPc,$normalizedStreet,$normalizedPc]);
    $legacyId=$legacy->fetchColumn();if($legacyId!==false&&$legacyId!==null)return (int)$legacyId;
    // Legacy no-match contract: return ($id===false||$id===null||$id==='')?null:(int)$id;
    return null;
}
function customer_insert_from_shipment(PDO $pdo,array $snapshot,array $d): int {
    $cols=['company','street','postcode_city','country','country_iso'];
    $vals=[$snapshot['company'],normalize_address_commas($snapshot['street']),normalize_address_commas($snapshot['postcode_city']),$snapshot['country'],$snapshot['country_iso']];
    if(db_column_exists('customers','vat_number')){$cols[]='vat_number';$vals[]=trim((string)($d['customer_vat_number']??''));}
    if(db_column_exists('customers','identity_key')){$cols[]='identity_key';$vals[]=customer_identity_key($snapshot);}
    if(db_column_exists('customers','verified_at')){$cols[]='verified_at';$v=trim((string)($d['customer_verified_at']??''));$vals[]=$v!==''?$v:null;}
    if(db_column_exists('customers','verified_source')){$cols[]='verified_source';$v=trim((string)($d['customer_verified_source']??''));$vals[]=$v!==''?$v:null;}
    $pdo->prepare('INSERT INTO customers('.implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')')->execute($vals);
    $newId=(int)$pdo->lastInsertId();
    if(setting('customer_auto_reuse','1')==='1'){
        foreach(customer_quality_find_suspects($snapshot,$newId) as $suspect){
            customer_review_enqueue($newId,'duplicate_suspect',$snapshot,$suspect,(int)$suspect['id']);
        }
    }
    return $newId;
}
function save_shipment(array $d, ?string $editSh=null): string {
    $GLOBALS['FN_LAST_CUSTOMER_CREATED']=false;
    if($editSh!==null){$reason=trim((string)($d['correction_reason']??''));if(mb_strlen($reason)<3||mb_strlen($reason)>500)throw new RuntimeException(t('err_correction_reason'));$st=db()->prepare('SELECT sh_mode,manual_reason FROM shipments WHERE sh=?');$st->execute([$editSh]);$existing=$st->fetch();if($existing){$d['sh_mode']=$existing['sh_mode']==='manual'?'manual':'auto';if($existing['sh_mode']==='manual'){$d['manual_reason']=$d['manual_reason']??$existing['manual_reason']??'Existing manual shipment';$d['manual_sh_kind']='sequence';}}}
    [$errors,$refs,$sh,$amazon,$manual]=validate_shipment($d,$editSh!==null);
    if($errors)throw new RuntimeException(implode(' ',$errors));
    $needsManualSequence=false;$needsAutoSequence=false;if($editSh!==null){$sh=$editSh;} elseif($manual&&($d['manual_sh_kind']??'sequence')==='sequence'){$needsManualSequence=true;$sh='';} elseif(!$manual&&ref_config()['mode']!=='reference'){$needsAutoSequence=true;$sh='';}
    $actor=current_user()??[];
    $recordedBy=(string)($actor['login']??'');
    $pdo=db();$pdo->beginTransaction();
    try {
      $lock=(int)$pdo->query('SELECT GET_LOCK("cmr_shipment_write",10)')->fetchColumn();if($lock!==1)throw new RuntimeException(t('err_shipment_lock'));
      if($needsManualSequence)$sh=sh_manual_next($pdo);
      if($needsAutoSequence)$sh=sh_sequence_next($pdo,'-');
      $responsible=$editSh===null?resolve_shipment_responsible($d,$actor):$recordedBy;
      foreach($refs as $r){if($r['ref_type']!=='crn')continue;$q=$pdo->prepare('SELECT sh FROM shipment_refs WHERE ref_value=? AND ref_type="crn" LIMIT 1 FOR UPDATE');$q->execute([$r['ref_value']]);$owner=$q->fetchColumn();if($owner&&$owner!==$editSh)throw new RuntimeException(str_replace('{sh}',(string)$owner,t('err_crn_owner')));}
      if($sh==='') throw new RuntimeException(t('err_sh_missing'));
      $exists=$pdo->prepare('SELECT 1 FROM shipments WHERE sh=? LIMIT 1 FOR UPDATE');$exists->execute([$sh]);if($editSh===null&&$exists->fetchColumn())throw new RuntimeException(str_replace('{sh}',$sh,t('err_sh_exists')));
      $snapshot=customer_snapshot($d);$customerId=find_matching_customer($snapshot,$pdo);$createdCustomer=false;$updatedCustomer=false;$reusedCustomer=$customerId!==null;
      if($editSh!==null){
        $oldCustomerQ=$pdo->prepare('SELECT customer_id FROM shipments WHERE sh=? FOR UPDATE');$oldCustomerQ->execute([$editSh]);$oldCustomerId=(int)($oldCustomerQ->fetchColumn()?:0);
        if($customerId===null && $oldCustomerId>0){
          $otherQ=$pdo->prepare('SELECT COUNT(*) FROM shipments WHERE customer_id=? AND sh<>?');$otherQ->execute([$oldCustomerId,$editSh]);$otherCount=(int)$otherQ->fetchColumn();
          $originQ=$pdo->prepare("SELECT id FROM history WHERE sh=? AND event_type='Customer created' AND details LIKE ? LIMIT 1");$originQ->execute([$editSh,'%created automatically by SH '.$editSh.'%']);$origin=$originQ->fetchColumn();
          if($otherCount===0 && $origin){
            $sets=['company=?','street=?','postcode_city=?','country=?','country_iso=?'];$params=[$snapshot['company'],normalize_address_commas($snapshot['street']),normalize_address_commas($snapshot['postcode_city']),$snapshot['country'],$snapshot['country_iso']];
            if(db_column_exists('customers','vat_number') && array_key_exists('customer_vat_number',$d)){$sets[]='vat_number=?';$params[]=trim((string)$d['customer_vat_number']);}
            if(db_column_exists('customers','verified_at')){$sets[]='verified_at=?';$v=trim((string)($d['customer_verified_at']??''));$params[]=$v!==''?$v:null;}
            if(db_column_exists('customers','verified_source')){$sets[]='verified_source=?';$v=trim((string)($d['customer_verified_source']??''));$params[]=$v!==''?$v:null;}
            if(db_column_exists('customers','identity_key')){$sets[]='identity_key=?';$params[]=customer_identity_key($snapshot);}

            $beforeCustomerQ=$pdo->prepare('SELECT * FROM customers WHERE id=? FOR UPDATE');$beforeCustomerQ->execute([$oldCustomerId]);$beforeCustomer=$beforeCustomerQ->fetch(PDO::FETCH_ASSOC)?:null;
            $params[]=$oldCustomerId;$pdo->prepare('UPDATE customers SET '.implode(',',$sets).' WHERE id=?')->execute($params);$customerId=$oldCustomerId;$updatedCustomer=true;
            $afterCustomerQ=$pdo->prepare('SELECT * FROM customers WHERE id=?');$afterCustomerQ->execute([$customerId]);audit_party_change('customer',$customerId,$beforeCustomer,$afterCustomerQ->fetch(PDO::FETCH_ASSOC)?:null,'Customer updated',$sh,'Customer updated (correção do SH '.$sh.')');
          }
        }
      }
      if($customerId===null){$customerId=customer_insert_from_shipment($pdo,$snapshot,$d);$createdCustomer=true;$quality=customer_normalize($snapshot);foreach($quality['warnings'] as $warning)customer_review_enqueue($customerId,$warning,$snapshot,[]);$afterCustomerQ=$pdo->prepare('SELECT * FROM customers WHERE id=?');$afterCustomerQ->execute([$customerId]);audit_party_change('customer',$customerId,null,$afterCustomerQ->fetch(PDO::FETCH_ASSOC)?:null,'Customer created',$sh,'created automatically by SH '.$sh);}
      customer_quality_record_review((int)$customerId,$snapshot,'cmr');
      if($editSh===null && $reusedCustomer){add_history($sh,'Customer reused',null,['customer_id'=>$customerId],null,'cliente existente reutilizado (#'.$customerId.')','auto');}
      $net=trim((string)($d['net_kg_manual']??''));$netValue=$net===''?null:number_format((float)$net,2,'.','');
      if($editSh!==null){
        $q=$pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');$q->execute([$editSh]);$old=$q->fetch();if(!$old||$old['cmr_status']==='Cancelled')throw new RuntimeException(t('err_cancelled_correct'));if($old['loading_status']==='Loaded')throw new RuntimeException(t('err_loaded_correct'));
        $rev=(int)$old['rev']+1;
        $oldRefsQ=$pdo->prepare('SELECT position,crn,crn_display,po,ref_type,ref_value FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position FOR UPDATE');$oldRefsQ->execute([$editSh]);$oldRefs=$oldRefsQ->fetchAll(PDO::FETCH_ASSOC);
        $sql='UPDATE shipments SET customer_id=?,rev=?,company=?,street=?,postcode_city=?,country=?,country_iso=?,is_amazon=?,pallets=?,ctn=?,gross_kg=?,net_kg=0,net_kg_manual=?,goods=?,instructions=?,planned_carrier=?,cmr_date=?,last_change_at=UTC_TIMESTAMP(),last_change_by=? WHERE sh=?';
        $pdo->prepare($sql)->execute([$customerId,$rev,$snapshot['company'],$snapshot['street'],$snapshot['postcode_city'],$snapshot['country'],$snapshot['country_iso'],(int)$amazon,(int)$d['pallets'],(int)$d['ctn'],number_format((float)$d['gross_kg'],2,'.',''),$netValue,(trim((string)($d['goods']??''))!==''?trim((string)$d['goods']):'Computer Parts'),trim((string)($d['instructions']??'')),trim((string)($d['planned_carrier']??'')),(string)$d['cmr_date'],current_user()['login'],$editSh]);
        $pdo->prepare('DELETE FROM shipment_refs WHERE sh=?')->execute([$editSh]);
      } else {
        $columns='sh,rev,cmr_status,loading_status,customer_id,company,street,postcode_city,country,country_iso,is_amazon,pallets,ctn,gross_kg,net_kg,net_kg_manual,sh_mode,manual_reason,goods,instructions,planned_carrier,cmr_date,printed_at,printed_by';
        $values='?,1,"Printed","Pending",?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?';
        $params=[$sh,$customerId,$snapshot['company'],$snapshot['street'],$snapshot['postcode_city'],$snapshot['country'],$snapshot['country_iso'],(int)$amazon,(int)$d['pallets'],(int)$d['ctn'],number_format((float)$d['gross_kg'],2,'.',''),$netValue,$manual?'manual':'auto',$manual?trim((string)$d['manual_reason']):null,(trim((string)($d['goods']??''))!==''?trim((string)$d['goods']):'Computer Parts'),trim((string)($d['instructions']??'')),trim((string)($d['planned_carrier']??'')),(string)$d['cmr_date'],$responsible];
        if(db_column_exists('shipments','printed_recorded_by')){$columns.=',printed_recorded_by';$values.=',?';$params[]=$recordedBy;}
        $pdo->prepare('INSERT INTO shipments('.$columns.') VALUES('.$values.')')->execute($params);
      }
      foreach($refs as $r){
        $legacy=$r['crn'];$pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,?,?,?,?,1,?,?)')->execute([$sh,$r['position'],$legacy,$r['typed'],$r['po'],$r['ref_type'],$r['ref_value']]);
      }
      $digits=(int)$d['pallets']>99?3:2;
      $ins=$pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active') ON DUPLICATE KEY UPDATE status='active'");
      for($i=1;$i<=(int)$d['pallets'];$i++)$ins->execute([$sh,$i,$sh.'-P'.str_pad((string)$i,$digits,'0',STR_PAD_LEFT)]);
      if($editSh!==null){$pdo->prepare("UPDATE pallets SET status='void' WHERE sh=? AND pallet_no>?")->execute([$sh,(int)$d['pallets']]);$newSnapshot=array_merge($snapshot,['pallets'=>(int)$d['pallets'],'ctn'=>(int)$d['ctn'],'gross_kg'=>number_format((float)$d['gross_kg'],2,'.',''),'goods'=>(trim((string)($d['goods']??''))!==''?trim((string)$d['goods']):'Computer Parts'),'planned_carrier'=>trim((string)($d['planned_carrier']??''))]);
        add_history($sh,'Correction',['shipment'=>$old,'refs'=>$oldRefs],['shipment'=>$newSnapshot,'refs'=>$refs],(int)$rev,'Shipment corrected; previous references preserved in history; pallet records reconciled. Reason: '.trim((string)($d['correction_reason']??'')));
        
      }
      else {add_history($sh,'CMR created',null,array_merge($snapshot,['pallets'=>(int)$d['pallets'],'ctn'=>(int)$d['ctn'],'gross_kg'=>number_format((float)$d['gross_kg'],2,'.',''),'goods'=>(trim((string)($d['goods']??''))!==''?trim((string)$d['goods']):'Computer Parts'),'planned_carrier'=>trim((string)($d['planned_carrier']??''))]),1,'CMR created; '.$pallets=(int)$d['pallets'].' pallet records created'.($manual?'; SH Manual Created: '.trim((string)$d['manual_reason']):'').($responsible!==$recordedBy?'; '.'[responsibility:'.$responsible.'|recorded:'.$recordedBy.']':''));if($manual)add_history($sh,'SH Manual Created',null,$sh,1,trim((string)$d['manual_reason']));}
      $GLOBALS['FN_LAST_CUSTOMER_CREATED']=$createdCustomer;
      $pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');$pdo->commit();return $sh;
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();try{$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');}catch(Throwable){}throw $e;}
}
// 2026-11-25: idempotency for the main (new-shipment) creation form. Not content-based:
// a client-generated token identifies one creation attempt, independent of what the
// shipment's data happens to contain, so two legitimate shipments with identical-looking
// content are never confused with a resubmission of the same attempt. See
// sql/migrations/023_shipment_create_attempts.sql. Works for both SH-generation modes
// (the token has nothing to do with how the SH is computed) and for non-JS requests
// (it is just another hidden form field).
//
// shipment_claim_attempt() returns one of:
//   ['state'=>'claimed']            caller should proceed to save_shipment()
//   ['state'=>'replay','sh'=>$sh]   a prior attempt with this token already succeeded;
//                                   caller must NOT call save_shipment() again and
//                                   should behave exactly as a fresh success would
//   ['state'=>'in_progress']        another request with this token is being processed
//                                   right now and has not resolved after a short wait
function shipment_claim_attempt(string $token): array {
    if($token===''||!preg_match('/^[a-f0-9]{32}$/',$token))return ['state'=>'claimed']; // no/malformed token: behave as if idempotency were not in play rather than blocking a legitimate submission
    $pdo=db();
    try{
        $pdo->prepare('INSERT INTO shipment_create_attempts(token,status) VALUES(?,"pending")')->execute([$token]);
        return ['state'=>'claimed'];
    }catch(PDOException $e){
        $chk=$pdo->prepare('SELECT 1 FROM shipment_create_attempts WHERE token=?');$chk->execute([$token]);
        if(!$chk->fetchColumn())throw $e; // not a duplicate-token collision; some other DB error
    }
    for($i=0;$i<10;$i++){
        $q=$pdo->prepare('SELECT status,sh,created_at FROM shipment_create_attempts WHERE token=?');
        $q->execute([$token]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)return ['state'=>'claimed'];
        if($row['status']==='done')return ['state'=>'replay','sh'=>(string)$row['sh']];
        if($row['status']==='failed'){
            $upd=$pdo->prepare("UPDATE shipment_create_attempts SET status='pending',error_message=NULL,sh=NULL,created_at=UTC_TIMESTAMP(),completed_at=NULL WHERE token=? AND status='failed'");
            $upd->execute([$token]);
            if($upd->rowCount()===1)return ['state'=>'claimed'];
            continue; // someone else reclaimed it between our read and this update; re-check
        }
        // status === 'pending': a genuinely in-flight attempt (true concurrency), or one left
        // behind by a worker that crashed mid-request. Reclaim only once it looks stale;
        // otherwise wait briefly for the in-flight request to finish and re-check its result.
        if((time()-strtotime((string)$row['created_at'].' UTC'))>30){
            $upd=$pdo->prepare('UPDATE shipment_create_attempts SET created_at=UTC_TIMESTAMP() WHERE token=? AND status="pending" AND created_at=?');
            $upd->execute([$token,$row['created_at']]);
            if($upd->rowCount()===1)return ['state'=>'claimed'];
            continue;
        }
        usleep(300000);
    }
    return ['state'=>'in_progress'];
}
function shipment_record_attempt_result(string $token,string $status,?string $sh=null,?string $errorMessage=null): void {
    if($token===''||!preg_match('/^[a-f0-9]{32}$/',$token))return;
    db()->prepare('UPDATE shipment_create_attempts SET status=?,sh=?,error_message=?,completed_at=UTC_TIMESTAMP() WHERE token=?')->execute([$status,$sh,$errorMessage!==null?mb_substr($errorMessage,0,500):null,$token]);
}
function get_shipment(string $sh): ?array {
    $q=db()->prepare('SELECT * FROM shipments WHERE sh=?');$q->execute([$sh]);$s=$q->fetch();if(!$s)return null;
    $q=db()->prepare('SELECT * FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position');$q->execute([$sh]);$s['refs']=$q->fetchAll();return $s;
}
// 2026-11-24: $eventId lets several shipments loaded together (see mark_loaded_batch()) share one loading_event_id,
// so a future report can find "everything that went on this truck" by that id. A single-shipment call omits it and
// keeps generating its own, same as before.
function mark_loaded(string $sh,array $d,?string $eventId=null): void {
    if(trim((string)($d['loaded_carrier']??''))==='') throw new RuntimeException(t('err_actual_carrier'));
    require_perm('loading.confirm');
    $localInput=trim((string)($d['loaded_at_local']??''));
    $localZone=new DateTimeZone('Europe/Amsterdam');$utcZone=new DateTimeZone('UTC');
    $local=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i',$localInput,$localZone);
    $dateErrors=DateTimeImmutable::getLastErrors();
    if($localInput===''||$local===false||($dateErrors!==false&&($dateErrors['warning_count']>0||$dateErrors['error_count']>0))||$local->format('Y-m-d\\TH:i')!==$localInput) throw new RuntimeException(t('err_loaded_at_invalid'));
    $loadedUtc=$local->setTimezone($utcZone);$loadedSql=$loadedUtc->format('Y-m-d H:i:s');
    $now=new DateTimeImmutable('now',$utcZone);
    if($loadedUtc>$now->modify('+5 minutes')) throw new RuntimeException(t('err_loaded_at_future'));
    if($loadedUtc<$now->modify('-7 days')) throw new RuntimeException(t('err_loaded_at_old'));
    $pdo=db();$pdo->beginTransaction();try{$lock=(int)$pdo->query('SELECT GET_LOCK("cmr_shipment_write",10)')->fetchColumn(); if($lock!==1) throw new RuntimeException(t('err_shipment_lock'));
        $q=$pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');$q->execute([$sh]);$s=$q->fetch();
        if(!$s||$s['cmr_status']==='Cancelled'||$s['loading_status']!=='Pending')throw new RuntimeException(t('err_unavailable_loading'));
        // v1.3.0-pl3: server-side rule, inside this transaction: with unscanned pallets the loading needs an explicit confirm_incomplete=1.
        $scanQ=$pdo->prepare("SELECT COUNT(*) total,SUM(CASE WHEN scanned_at IS NOT NULL THEN 1 ELSE 0 END) done FROM pallets WHERE sh=? AND status='active'");$scanQ->execute([$sh]);$scanRow=$scanQ->fetch(PDO::FETCH_ASSOC)?:[];
        $scanTotal=(int)($scanRow['total']??0);$scanDone=(int)($scanRow['done']??0);
        if($scanTotal>0&&$scanDone<$scanTotal&&(string)($d['confirm_incomplete']??'')!=='1')throw new RuntimeException(t('scan_confirm_required',['missing'=>(string)($scanTotal-$scanDone)]));
        $printedAt=new DateTimeImmutable((string)$s['printed_at'],$utcZone);$printedAtMinute=$printedAt->setTime((int)$printedAt->format('H'),(int)$printedAt->format('i'),0);
        if($loadedUtc<$printedAtMinute) throw new RuntimeException(t('err_loaded_at_before_print'));
        $id=$eventId??uuidv4();$actor=current_user()??[];$responsible=resolve_shipment_responsible($d,$actor);$recordedBy=(string)($actor['login']??'');
        $set='loading_status="Loaded",loaded_at=?,loaded_recorded_at=UTC_TIMESTAMP(),loaded_by=?,loaded_carrier=?,truck_plate=?,load_notes=?,loaded_source="web",loading_event_id=?';
        $params=[$loadedSql,$responsible,trim((string)$d['loaded_carrier']),trim((string)$d['truck_plate']),trim((string)$d['load_notes']),$id];
        if(db_column_exists('shipments','loaded_recorded_by')){$set.=',loaded_recorded_by=?';$params[]=$recordedBy;}
        $params[]=$sh;$pdo->prepare('UPDATE shipments SET '.$set.' WHERE sh=?')->execute($params);
        $recordedQ=$pdo->prepare('SELECT loaded_recorded_at FROM shipments WHERE sh=?');$recordedQ->execute([$sh]);$recordedAt=(string)$recordedQ->fetchColumn();
        $historyAfter=['loaded_at'=>$loadedSql,'loaded_recorded_at'=>$recordedAt,'loaded_at_local'=>$local->format('Y-m-d H:i'),'loaded_carrier'=>trim((string)$d['loaded_carrier']),'truck_plate'=>trim((string)($d['truck_plate']??'')),'load_notes'=>trim((string)($d['load_notes']??'')),'loaded_by'=>$responsible];
        $historyDetails='Loading registered; actual time and recorded time stored'.($responsible!==$recordedBy?'; '.'[responsibility:'.$responsible.'|recorded:'.$recordedBy.']':'');
        add_history($sh,'Loaded',['planned_carrier'=>(string)($s['planned_carrier']??'')],$historyAfter,(int)$s['rev'],$historyDetails,'web',$id);
        if($scanTotal>0&&$scanDone<$scanTotal)add_history($sh,'Loaded with unscanned pallets',null,['scanned'=>$scanDone,'total'=>$scanTotal],(int)$s['rev'],'Confirmed with '.$scanDone.' of '.$scanTotal.' pallets scanned','web');
        $pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();try{$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');}catch(Throwable){}throw $e;}
}
// 2026-11-24 (issue #3, option "batch confirm"): a carrier often takes more than one pending shipment on the same
// truck. mark_loaded_batch() applies the same carrier/plate/time/notes to several shipments in one call, sharing one
// loading_event_id so they can later be found as "loaded together". Scanning itself is unchanged -- each shipment is
// still scanned on its own via loading-scan -- this only batches the final confirm step, and only once every
// shipment in the batch already has every active pallet scanned (Felipe: "só se estiverem escaneadas").
final class BatchLoadException extends RuntimeException {
    /** @param string[] $loaded SH already marked loaded before this exception was thrown (not rolled back). */
    public function __construct(string $message,public readonly array $loaded=[]) { parent::__construct($message); }
}
function mark_loaded_batch(array $shList,array $d): array {
    require_perm('loading.confirm');
    $shList=array_values(array_unique(array_filter(array_map(static fn($v)=>trim((string)$v),$shList),static fn($v)=>$v!=='')));
    if(!$shList) throw new RuntimeException(t('err_batch_empty'));
    $pdo=db();$notPending=[];$incomplete=[];
    foreach($shList as $sh){
        $q=$pdo->prepare('SELECT cmr_status,loading_status FROM shipments WHERE sh=?');$q->execute([$sh]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||$row['cmr_status']==='Cancelled'||$row['loading_status']!=='Pending'){$notPending[]=$sh;continue;}
        $scanQ=$pdo->prepare("SELECT COUNT(*) total,SUM(CASE WHEN scanned_at IS NOT NULL THEN 1 ELSE 0 END) done FROM pallets WHERE sh=? AND status='active'");$scanQ->execute([$sh]);$scanRow=$scanQ->fetch(PDO::FETCH_ASSOC)?:[];
        $total=(int)($scanRow['total']??0);$done=(int)($scanRow['done']??0);
        if($total>0&&$done<$total)$incomplete[]=$sh;
    }
    // Checked up front, before touching anything: a batch with a not-pending or not-fully-scanned member is refused
    // whole, rather than silently loading the ones that qualify -- the operator picks the list again once it's right.
    if($notPending) throw new RuntimeException(t('err_batch_not_pending',['sh'=>implode(', ',$notPending)]));
    if($incomplete) throw new RuntimeException(t('err_batch_incomplete',['sh'=>implode(', ',$incomplete)]));
    $eventId=uuidv4();$loaded=[];
    foreach($shList as $sh){
        try{ mark_loaded($sh,$d,$eventId); $loaded[]=$sh; }
        // A race after the pre-check above (another user acted on this SH in the meantime) stops the batch where it
        // is -- shipments already loaded in this call stay loaded; $loaded in the exception tells the caller which.
        catch(Throwable $e){ throw new BatchLoadException(t('err_batch_partial',['sh'=>$sh,'reason'=>$e->getMessage(),'done'=>(string)count($loaded)]),$loaded); }
    }
    return ['event_id'=>$eventId,'loaded'=>$loaded];
}
function revert_loaded(string $sh,string $reason): void {
    require_perm('loading.confirm');
    if(trim($reason)==='')throw new RuntimeException(t('err_reason_required'));
    $pdo=db();$pdo->beginTransaction();try{$lock=(int)$pdo->query('SELECT GET_LOCK("cmr_shipment_write",10)')->fetchColumn(); if($lock!==1) throw new RuntimeException(t('err_shipment_lock'));
        $q=$pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');$q->execute([$sh]);$s=$q->fetch();
        if(!$s||$s['loading_status']!=='Loaded')throw new RuntimeException(t('err_not_loaded'));
        if(($s['cmr_status']??'')==='Cancelled')throw new RuntimeException(t('err_cancelled_pending'));
        $pdo->prepare('UPDATE shipments SET loading_status="Pending",loaded_at=NULL,loaded_recorded_at=NULL,loaded_by=NULL,loaded_carrier=NULL,truck_plate=NULL,load_notes=NULL,loaded_source=NULL,loading_event_id=NULL WHERE sh=?')->execute([$sh]);
        add_history($sh,'Loading reverted','Loaded','Pending',(int)$s['rev'],$reason);
        $pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();try{$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');}catch(Throwable){}throw $e;}
}
function cancel_shipment(string $sh,string $reason): void {
    require_perm('shipments.cancel');
    if(trim($reason)==='')throw new RuntimeException(t('err_cancel_reason'));
    $pdo=db();$pdo->beginTransaction();try{$lock=(int)$pdo->query('SELECT GET_LOCK("cmr_shipment_write",10)')->fetchColumn(); if($lock!==1) throw new RuntimeException(t('err_shipment_lock'));
        $q=$pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');$q->execute([$sh]);$s=$q->fetch();
        if(!$s||$s['cmr_status']==='Cancelled')throw new RuntimeException(t('err_cancelled_missing'));
        if($s['loading_status']==='Loaded'&&(current_user()['role']??'')!=='admin')throw new RuntimeException(t('err_admin_cancel_loaded'));
        $pdo->prepare('UPDATE shipments SET cmr_status="Cancelled",cancelled_at=UTC_TIMESTAMP(),cancelled_by=?,cancel_reason=? WHERE sh=?')->execute([current_user()['login'],$reason,$sh]);
        add_history($sh,$s['loading_status']==='Loaded'?'Cancelled After Loading':'Cancelled',$s['cmr_status'],'Cancelled',(int)$s['rev'],$reason);
        $pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();try{$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');}catch(Throwable){}throw $e;}
}
