<?php
declare(strict_types=1);

/** Active references of a shipment keyed by position: what an edit is compared with. @return array<int,array<string,mixed>> */
function shipment_active_refs(PDO $pdo, string $sh): array {
    $q=$pdo->prepare('SELECT position,crn,crn_display,po,ref_type,ref_value FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position');
    $q->execute([$sh]);$out=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$out[(int)$r['position']]=$r;
    return $out;
}
/**
 * Stage 2: a PO-only line that already exists at this position with the same PO stays valid when the setting
 * allow_po_without_crn is turned off later. A new PO-only line still needs the setting.
 * @param array<int,array<string,mixed>> $existingRefs
 */
function shipment_po_only_kept(int $position, string $po, array $existingRefs): bool {
    $old=$existingRefs[$position]??null;
    return $po!==''&&is_array($old)&&(string)($old['ref_type']??'')==='po'&&strtoupper(trim((string)($old['po']??'')))===$po;
}
/**
 * Stage 2: compares the stored active references of a shipment with the new set (both by position).
 * 'lost' = a reference is removed or replaced (its CRN/PO identity changes, or a PO is removed or changed); these are
 * admin-only with a justification. 'added' = a new position, or a PO added to an existing CRN line (correction only).
 * @param list<array<string,mixed>> $old
 * @param list<array<string,mixed>> $new
 * @return array{added:list<int>,lost:list<int>}
 */
function shipment_ref_changes(array $old, array $new): array {
    $oldBy=[];foreach($old as $r)$oldBy[(int)$r['position']]=$r;
    $newBy=[];foreach($new as $r)$newBy[(int)$r['position']]=$r;
    $added=[];$lost=[];
    foreach(array_unique(array_merge(array_keys($oldBy),array_keys($newBy))) as $p){
        $o=$oldBy[$p]??null;$n=$newBy[$p]??null;
        if($o===null){$added[]=$p;continue;}
        if($n===null){$lost[]=$p;continue;}
        $oPo=strtoupper(trim((string)($o['po']??'')));$nPo=strtoupper(trim((string)($n['po']??'')));
        $sameLine=(string)($o['ref_type']??'')===(string)($n['ref_type']??'')&&(string)$o['ref_value']===(string)$n['ref_value'];
        if(!$sameLine||($oPo!==''&&$oPo!==$nPo)){$lost[]=$p;continue;}
        if($oPo===''&&$nPo!=='')$added[]=$p;
    }
    sort($added);sort($lost);
    return ['added'=>$added,'lost'=>$lost];
}
/**
 * Stage 2: copies the references an edit removes or replaces into shipment_refs_archive (no history event: the
 * "Correction" event already keeps the previous references).
 * @param list<array<string,mixed>> $oldRefs
 * @param list<int> $positions
 */
function shipment_archive_refs(PDO $pdo, string $sh, array $oldRefs, array $positions, int $rev, string $reason): void {
    $login=(string)(((current_user())??[])['login']??'');
    $st=$pdo->prepare('INSERT INTO shipment_refs_archive(sh,rev,position,ref_type,crn,crn_display,ref_value,po,archived_at,archived_by,archive_reason) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?,?)');
    foreach($oldRefs as $o){
        if(!in_array((int)$o['position'],$positions,true))continue;
        $st->execute([$sh,$rev,(int)$o['position'],(string)$o['ref_type'],$o['crn']??null,(string)($o['crn_display']??''),(string)$o['ref_value'],(string)($o['po']??''),$login,$reason]);
    }
}
/** Stage 2: one active reference line. A duplicate that got past the pre-checks becomes a readable message. */
function shipment_insert_ref(PDO $pdo, string $sh, array $r): void {
    try{
        $pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,?,?,?,?,1,?,?)')->execute([$sh,$r['position'],$r['crn'],$r['typed'],$r['po'],$r['ref_type'],$r['ref_value']]);
    }catch(PDOException $e){
        if((int)($e->errorInfo[1]??0)===1062)throw new RuntimeException(t('err_ref_in_use'),0,$e);
        throw $e;
    }
}
function validate_shipment(array $d, bool $editing=false, array $existingRefs=[]): array {
    $errors=[];$company=trim((string)($d['company']??''));
    if($company==='')$errors[]=t('err_company_required');
    $p=filter_var($d['pallets']??null,FILTER_VALIDATE_INT);if($p===false||$p<1||$p>99)$errors[]=t('err_pallets');
    $ctn=filter_var($d['ctn']??null,FILTER_VALIDATE_INT);if($ctn===false||$ctn<0)$errors[]=t('err_qty');
    if(!is_numeric($d['gross_kg']??null)||(float)$d['gross_kg']<0)$errors[]=t('err_gross');
    $net=trim((string)($d['net_kg_manual']??''));if($net!==''&&(!is_numeric($net)||(float)$net<0))$errors[]=t('err_net');
    $lines=array_values(array_filter(array_map('trim',explode("\n",(string)($d['instructions']??'')))));if(count($lines)>4)$errors[]=t('err_instructions');
    $refs=[];$amazon=is_amazon_name($company);
    // stage 1 (CRN/PO model): a PO without CRN is its own line only when the installation allows it (default: no)
    $poOnly=setting('allow_po_without_crn','0')==='1';
    // v1.4.0-pl4: the installation's own reference format (ref_config(); learned once from existing shipments in pl5)
    $refCfg=ref_config();$refPattern=ref_describe($refCfg['segments']);$refExample=ref_example_text($refCfg);
    for($i=1;$i<=10;$i++){
      $value=mb_strtoupper(trim((string)($d['crn'][$i]??'')),'UTF-8');$po=mb_strtoupper(trim((string)($d['po'][$i]??'')),'UTF-8');if($value===''){if($po==='')continue;if(!$poOnly&&!shipment_po_only_kept($i,$po,$existingRefs)){$errors[]=sprintf(t('err_po_no_ref'),$i);continue;}if(mb_strlen($po)>40)$errors[]=sprintf(t('err_ref_length'),$i);$refs[]=['position'=>$i,'ref_type'=>'po','ref_value'=>$po,'crn'=>null,'typed'=>'','po'=>$po];continue;}
      $normal=normalize_crn($value);$isCrn=ref_match($value,$refCfg,false)!==null;
      if(!$isCrn&&!$refCfg['extra']&&$refCfg['segments']!==[])$errors[]=t('err_ref_pattern',['n'=>$i,'pattern'=>$refPattern,'example'=>$refExample]);
      if(mb_strlen($value)>40)$errors[]=sprintf(t('err_ref_length'),$i);
      if($amazon&&$po==='')$errors[]=sprintf(t('err_amazon_po'),$i);
      $refs[]=['position'=>$i,'ref_type'=>$isCrn?'crn':'other','ref_value'=>$isCrn?$normal:$value,'crn'=>$isCrn?$normal:'OTHER-'.strtoupper(substr(hash('sha256',$value),0,24)),'typed'=>$value,'po'=>$po];
    }
    $manual=($d['sh_mode']??'auto')==='manual';
    if(!$manual&&count($refs)===0)$errors[]=t('err_first_ref');
    // stage 2: an Amazon order always has a PO; a manual Amazon shipment without references is the case left open
    if($amazon&&$manual&&$refs===[])$errors[]=t('err_amazon_po_required');
    if($manual){$reason=trim((string)($d['manual_reason']??''));if(mb_strlen($reason)<5||mb_strlen($reason)>200)$errors[]=t('err_manual_reason');}
    $seen=[];$seenPo=[];foreach($refs as $r){if($r['ref_type']==='crn'){if(isset($seen[$r['ref_value']]))$errors[]=t('err_duplicate_crn');$seen[$r['ref_value']]=true;}if($r['po']!==''){if(isset($seenPo[$r['po']]))$errors[]=t('err_duplicate_po');$seenPo[$r['po']]=true;}}
    // a PO-only line never defines the SH: the first reference must be a CRN or an other reference
    if(($refs[0]['ref_type']??'')==='po')$errors[]=t('err_po_first');
    $prefix=setting('sh_prefix','NL');$first=$refs[0]['typed']??'';
    $firstOk=$first!==''&&ref_match($first,$refCfg,true)!==null;
    // v1.4.0-pl5: an existing shipment keeps its SH, so its (possibly older-format) first reference is not re-checked
    if(!$editing&&!$manual&&$refCfg['mode']==='reference'&&$first!==''&&!$firstOk)$errors[]=t('err_sh_format',['pattern'=>$refPattern,'example'=>$refExample]);
    // mode "reference": SH from the first reference; mode "sequential": numbered in save_shipment() inside the transaction
    $sh=$manual||$refCfg['mode']!=='reference'?'':($firstOk?sh_from_reference($first,$refCfg,$prefix):'');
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
/**
 * Stage 1 (CRN/PO model): a CRN or a PO belongs to one shipment only. Runs inside the save transaction, after
 * GET_LOCK('cmr_shipment_write'). The UNIQUE keys uq_crn_new and uq_po_key are the final barrier; this check
 * gives the user a message. On an edit, rows of the same SH are allowed (they are replaced by the save).
 * @param list<array{ref_type:string,ref_value:string,po:string}> $refs
 */
function shipment_refs_assert_available(PDO $pdo, array $refs, ?string $editSh): void {
    foreach($refs as $r){
        if($r['ref_type']==='crn'){
            $q=$pdo->prepare("SELECT sh FROM shipment_refs WHERE ref_value=? AND ref_type='crn' LIMIT 1 FOR UPDATE");
            $q->execute([$r['ref_value']]);$owner=$q->fetchColumn();
            if($owner&&$owner!==$editSh)throw new RuntimeException(str_replace('{sh}',(string)$owner,t('err_crn_owner')));
        }
        if($r['po']!==''){
            $q=$pdo->prepare('SELECT sh FROM shipment_refs WHERE po_key=? LIMIT 1 FOR UPDATE');
            $q->execute([strtoupper(trim($r['po']))]);$owner=$q->fetchColumn();
            if($owner&&$owner!==$editSh)throw new RuntimeException(str_replace('{sh}',(string)$owner,t('err_po_owner')));
        }
    }
}
function save_shipment(array $d, ?string $editSh=null): string {
    $GLOBALS['FN_LAST_CUSTOMER_CREATED']=false;
    if($editSh!==null){require_perm('shipments.correct');$reason=trim((string)($d['correction_reason']??''));if(mb_strlen($reason)<3||mb_strlen($reason)>500)throw new RuntimeException(t('err_correction_reason'));$st=db()->prepare('SELECT sh_mode,manual_reason FROM shipments WHERE sh=?');$st->execute([$editSh]);$existing=$st->fetch();if($existing){$d['sh_mode']=$existing['sh_mode']==='manual'?'manual':'auto';if($existing['sh_mode']==='manual'){$d['manual_reason']=$d['manual_reason']??$existing['manual_reason']??'Existing manual shipment';$d['manual_sh_kind']='sequence';}}}
    [$errors,$refs,$sh,$amazon,$manual]=validate_shipment($d,$editSh!==null,$editSh!==null?shipment_active_refs(db(),$editSh):[]);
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
      shipment_refs_assert_available($pdo,$refs,$editSh);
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
        $q=$pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');$q->execute([$editSh]);$old=$q->fetch();if(!$old||$old['cmr_status']==='Cancelled')throw new RuntimeException(t('err_cancelled_correct'));if($old['loading_status']==='Loaded'||!empty($old['first_loaded_at']))throw new RuntimeException(t('err_loaded_correct'));
        $rev=(int)$old['rev']+1;
        $oldRefsQ=$pdo->prepare('SELECT position,crn,crn_display,po,ref_type,ref_value FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position FOR UPDATE');$oldRefsQ->execute([$editSh]);$oldRefs=$oldRefsQ->fetchAll(PDO::FETCH_ASSOC);
        // stage 2: removing or replacing an issued reference is admin-only and needs a justification; the old line is archived
        $changes=shipment_ref_changes($oldRefs,$refs);
        if($changes['lost']!==[]){
          if((string)(((current_user())??[])['role']??'')!=='admin')throw new RuntimeException(t('err_ref_change_admin'));
          if(mb_strlen(trim((string)($d['correction_reason']??'')))<10)throw new RuntimeException(t('err_ref_change_reason'));
          shipment_archive_refs($pdo,$editSh,$oldRefs,$changes['lost'],(int)$old['rev'],trim((string)$d['correction_reason']));
        }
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
        shipment_insert_ref($pdo,$sh,$r);
      }
      $digits=(int)$d['pallets']>99?3:2;
      $ins=$pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active') ON DUPLICATE KEY UPDATE status='active'");
      for($i=1;$i<=(int)$d['pallets'];$i++)$ins->execute([$sh,$i,$sh.'-P'.str_pad((string)$i,$digits,'0',STR_PAD_LEFT)]);
      if($editSh!==null){$pdo->prepare("UPDATE pallets SET status='void' WHERE sh=? AND pallet_no>?")->execute([$sh,(int)$d['pallets']]);$newSnapshot=array_merge($snapshot,['pallets'=>(int)$d['pallets'],'ctn'=>(int)$d['ctn'],'gross_kg'=>number_format((float)$d['gross_kg'],2,'.',''),'goods'=>(trim((string)($d['goods']??''))!==''?trim((string)$d['goods']):'Computer Parts'),'planned_carrier'=>trim((string)($d['planned_carrier']??''))]);
        add_history($sh,'Correction',['shipment'=>$old,'refs'=>$oldRefs],['shipment'=>$newSnapshot,'refs'=>$refs],(int)$rev,'Shipment corrected; previous references preserved in history; pallet records reconciled. Reason: '.trim((string)($d['correction_reason']??'')));
        
      }
      else {add_history($sh,'CMR created',null,array_merge($snapshot,['pallets'=>(int)$d['pallets'],'ctn'=>(int)$d['ctn'],'gross_kg'=>number_format((float)$d['gross_kg'],2,'.',''),'goods'=>(trim((string)($d['goods']??''))!==''?trim((string)$d['goods']):'Computer Parts'),'planned_carrier'=>trim((string)($d['planned_carrier']??''))]),1,'CMR created; '.$pallets=(int)$d['pallets'].' pallet records created'.($manual?'; SH Manual Created: '.trim((string)$d['manual_reason']):'').($responsible!==$recordedBy?'; '.'[responsibility:'.$responsible.'|recorded:'.$recordedBy.']':''));if($manual)add_history($sh,'SH Manual Created',null,$sh,1,trim((string)$d['manual_reason']));}
      $GLOBALS['FN_LAST_CUSTOMER_CREATED']=$createdCustomer;
      $pdo->commit();$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');return $sh;
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();try{$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');}catch(Throwable){}throw $e;}
}
function get_shipment(string $sh): ?array {
    $q=db()->prepare('SELECT * FROM shipments WHERE sh=?');$q->execute([$sh]);$s=$q->fetch();if(!$s)return null;
    $q=db()->prepare('SELECT * FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position');$q->execute([$sh]);$s['refs']=$q->fetchAll();return $s;
}
function mark_loaded(string $sh,array $d): void {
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
        $id=uuidv4();$actor=current_user()??[];$responsible=resolve_shipment_responsible($d,$actor);$recordedBy=(string)($actor['login']??'');
        $set='loading_status="Loaded",loaded_at=?,loaded_recorded_at=UTC_TIMESTAMP(),loaded_by=?,loaded_carrier=?,truck_plate=?,load_notes=?,loaded_source="web",loading_event_id=?';
        $params=[$loadedSql,$responsible,trim((string)$d['loaded_carrier']),trim((string)$d['truck_plate']),trim((string)$d['load_notes']),$id];
        if(db_column_exists('shipments','loaded_recorded_by')){$set.=',loaded_recorded_by=?';$params[]=$recordedBy;}
        $params[]=$sh;$pdo->prepare('UPDATE shipments SET '.$set.' WHERE sh=?')->execute($params);
        // stage 2 (I1): the first confirmed loading is kept for ever; a later revert does not clear it
        $pdo->prepare('UPDATE shipments SET first_loaded_at=COALESCE(first_loaded_at,?) WHERE sh=?')->execute([$loadedSql,$sh]);
        $recordedQ=$pdo->prepare('SELECT loaded_recorded_at FROM shipments WHERE sh=?');$recordedQ->execute([$sh]);$recordedAt=(string)$recordedQ->fetchColumn();
        $historyAfter=['loaded_at'=>$loadedSql,'loaded_recorded_at'=>$recordedAt,'loaded_at_local'=>$local->format('Y-m-d H:i'),'loaded_carrier'=>trim((string)$d['loaded_carrier']),'truck_plate'=>trim((string)($d['truck_plate']??'')),'load_notes'=>trim((string)($d['load_notes']??'')),'loaded_by'=>$responsible];
        $historyDetails='Loading registered; actual time and recorded time stored'.($responsible!==$recordedBy?'; '.'[responsibility:'.$responsible.'|recorded:'.$recordedBy.']':'');
        add_history($sh,'Loaded',['planned_carrier'=>(string)($s['planned_carrier']??'')],$historyAfter,(int)$s['rev'],$historyDetails,'web',$id);
        if($scanTotal>0&&$scanDone<$scanTotal)add_history($sh,'Loaded with unscanned pallets',null,['scanned'=>$scanDone,'total'=>$scanTotal],(int)$s['rev'],'Confirmed with '.$scanDone.' of '.$scanTotal.' pallets scanned','web');
        $pdo->commit();$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();try{$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');}catch(Throwable){}throw $e;}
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
        $pdo->commit();$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');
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
        $pdo->commit();$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();try{$pdo->query('SELECT RELEASE_LOCK("cmr_shipment_write")');}catch(Throwable){}throw $e;}
}
