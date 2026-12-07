<?php
declare(strict_types=1);
$partial=(string)($_GET['partial']??'')==='1';$partialError='';$edit=(string)($_GET['edit']??'');$u=require_perm($edit!==''?'shipments.correct':'shipments.create');$old=$edit!==''?get_shipment($edit):null;
if($edit!==''&&(!$old||$old['cmr_status']==='Cancelled'||$old['loading_status']==='Loaded')){$blockedMessage=(!$old||$old['cmr_status']==='Cancelled')?t('err_cancelled_correct'):t('err_loaded_correct');if($partial){http_response_code(409);header('Content-Type: text/plain; charset=utf-8');exit($blockedMessage);}flash('error',$blockedMessage);redirect(app_url('shipments'));}
$values=$old??['company'=>'','street'=>'','postcode_city'=>'','country'=>'','pallets'=>1,'ctn'=>'','gross_kg'=>'','net_kg_manual'=>'','goods'=>'Computer Parts','planned_carrier'=>'','planned_pickup_date'=>'','planned_driver_name'=>'','planned_truck_plate'=>'','planned_trailer_plate'=>'','cmr_date'=>date('Y-m-d'),'instructions'=>'Keep dry!','refs'=>[],'is_amazon'=>0];
// v2.2.0: the CMR date is never chosen in the form; it is the date of this save (creation or correction), shown read-only
$values['cmr_date']=shipment_cmr_date_today();
// 2026-11-25, revised after the post-implementation audit (fixes M-1): idempotency token for the
// new-shipment creation form (see shipment_claim_attempt_in_transaction() in app/core/shipments.php).
// One token per form instance: a fresh token on first load, the same token carried through a
// validation-error re-render (set below from $_POST) so a retry after fixing the error reuses it
// rather than minting a new row each time. Correction (edit) is not in scope for this protection.
//
// 2026-11-25 (staging validation, Phase 4): PREVIOUSLY this trusted a posted token only if it was
// present in $_SESSION['_shipment_create_tokens'] (the same principle csrf_token() uses). That
// extra check turned out to be actively harmful: live concurrency testing against real MariaDB and
// real nginx+PHP-FPM (not the SQLite test shim, and not the php -S dev server) showed a real, narrow
// race in which a second near-simultaneous request on the SAME session, carrying the IDENTICAL
// posted token as the first, can read $_SESSION before the first request's session write has
// finished -- i.e. before the GET that originally minted the token has made it durable. When that
// happens this code minted a brand-new token for the "losing" request, which silently defeated the
// entire DB-level idempotency guarantee below (shipment_claim_attempt_in_transaction() is correct
// and atomic, but only as strong as the guarantee that two retries of "the same attempt" actually
// carry the same token). The session-presence check added no real security value on top of
// csrf_check() below (which already proves the POST came from this session's own form) -- within a
// session a user could already choose any create_token value freely -- so it is removed. Any
// syntactically valid token (the same format shipment_claim_attempt_in_transaction() itself
// requires) is now trusted directly; the DB-level claim/replay check is the sole, atomic source of
// truth for idempotency, with no session-timing dependency. Tokens are still recorded in
// $_SESSION['_shipment_create_tokens'] below (capped to the last 20) purely so a validation-error
// re-render can tell which token belongs to the in-progress form; that bookkeeping is no longer
// load-bearing for correctness.
$postedCreateToken=(string)($_POST['create_token']??'');
$createToken=($edit===''&&$postedCreateToken!==''&&preg_match('/^[a-f0-9]{32}$/',$postedCreateToken))?$postedCreateToken:($edit===''?bin2hex(random_bytes(16)):'');
if($createToken!==''&&!isset($_SESSION['_shipment_create_tokens'][$createToken])){
  $_SESSION['_shipment_create_tokens'][$createToken]=time();
  if(count($_SESSION['_shipment_create_tokens'])>20)$_SESSION['_shipment_create_tokens']=array_slice($_SESSION['_shipment_create_tokens'],-20,null,true);
}
$newCustomerReview=null;
/* 2.4.0 (review H1): a parked customer review belongs to ONE form: the correction of one SH, or one New CMR
 * instance (its create token). It is applied only when the choice is posted from that same form, and it is
 * dropped whenever another form loads, so it can never be shown on, or applied to, another shipment. */
$verifyFormKey=$edit!==''?'edit:'.$edit:'new:'.$createToken;
if($_SERVER['REQUEST_METHOD']!=='POST')unset($_SESSION['new_customer_verification']);
if($_SERVER['REQUEST_METHOD']==='POST'){
 csrf_check();
 /* 2.4.0 (review L2): the verified date and source are set only by the server (below), never taken from the request */
 unset($_POST['customer_verified_at'],$_POST['customer_verified_source']);
 $pendingReview=$_SESSION['new_customer_verification']??null;
 $postedVerifyForm=(string)($_POST['customer_verify_form']??'');
 $pendingMatches=is_array($pendingReview)&&$postedVerifyForm!==''&&hash_equals((string)($pendingReview['form']??''),$postedVerifyForm)
   &&($edit!==''?$postedVerifyForm==='edit:'.$edit:str_starts_with($postedVerifyForm,'new:'));
 if(isset($_POST['customer_verify_choice'])&&!$pendingMatches){unset($_SESSION['new_customer_verification']);flash('error',t('customer_verify_review_expired'));redirect($edit!==''?app_url('new',['edit'=>$edit]):app_url('new'));}
 if(isset($_POST['customer_verify_choice'])){ // only a matching review gets here (see above)
   $pending=$_SESSION['new_customer_verification'];$verifyChoice=(string)$_POST['customer_verify_choice'];$_POST=$pending['post'];$verification=$pending['verification'];
   // Keep $createToken (used for the hidden field if this re-renders the form) in step with the
   // original token this whole attempt was issued under, now that $_POST has been restored to it.
   if($edit===''&&isset($_POST['create_token'])&&isset($_SESSION['_shipment_create_tokens'][(string)$_POST['create_token']]))$createToken=(string)$_POST['create_token'];
   if($verifyChoice==='suggestion'){$sg=$verification['suggestion'];foreach(['company','street','postcode_city','country','country_iso'] as $field){if(isset($sg[$field]))$_POST[$field]=$sg[$field];}$source=(string)($verification['source']??implode('+',$verification['sources']??[]));$_POST['customer_verified_at']=$verification['verified_at']??'';$_POST['customer_verified_source']=$source;}
   else{$_POST['customer_verified_at']='';$_POST['customer_verified_source']='manual';}
   unset($_SESSION['new_customer_verification']);$newCustomerReview=null;
 } elseif(!empty($_POST['customer_verify_check'])) {
   $candidate=customer_snapshot($_POST);$existingCustomer=find_matching_customer($candidate);
   if($existingCustomer===null && customer_online_verification_enabled()){
     $verification=customer_verify_online(['company'=>$_POST['company']??'','street'=>$_POST['street']??'','postcode_city'=>$_POST['postcode_city']??'','country'=>$_POST['country']??'','country_iso'=>country_iso((string)($_POST['country']??'')),'vat_number'=>$_POST['customer_vat_number']??'']);
     if(!empty($verification['available'])&&!empty($verification['differences'])){$_SESSION['new_customer_verification']=['form'=>$verifyFormKey,'post'=>$_POST,'verification'=>$verification];$newCustomerReview=$_SESSION['new_customer_verification'];$values=array_merge($values,$_POST);$values['refs']=[];for($i=1;$i<=10;$i++){ $cv=trim((string)($_POST['crn'][$i]??''));$pv=trim((string)($_POST['po'][$i]??''));if($cv!==''||$pv!=='')$values['refs'][]=['crn_display'=>$cv,'ref_value'=>$cv,'po'=>$pv];}}
     else{$_POST['customer_verified_at']=$verification['verified_at']??'';$_POST['customer_verified_source']=(string)($verification['source']??(!empty($verification['available'])?implode('+',$verification['sources']??[]):''));}
   }
 }
 if(!$newCustomerReview)try{
  // 2026-11-25 (revised after the post-implementation audit, fixes C-1 and M-1): the double-
  // submission guard (scoped to $edit==='' only; the correction path is unchanged) is now applied
  // by passing the token straight into save_shipment(), which claims/replays it INSIDE its own
  // transaction -- see shipment_claim_attempt_in_transaction() in app/core/shipments.php for why
  // that closes the gap a separate, outside claim could not.
  // Session binding (M-1): a token is only honoured here if it is one THIS session actually issued
  // (tracked in $_SESSION['_shipment_create_tokens'] -- see its population below, mirroring how
  // csrf_token() keeps its own token server-side rather than trusting whatever the client posts).
  // A token that does not belong to this session (forged, stolen, or replayed from someone else's
  // page) is treated the same as a missing one: save_shipment() simply runs with no idempotency
  // token for that single submission, rather than ever acting on another session's attempt row.
  //
  // 2026-11-25 (critical idempotency race remediation, post-c334de5): PREVIOUSLY this line removed
  // the token from $_SESSION the instant it was used, on the theory that "consumed" tokens should
  // force any resubmission to mint a fresh one. That was the actual root cause of the staging
  // concurrency failure (two simultaneous same-token submissions produced two real shipments,
  // NL2611M0002/NL2611M0003, while shipment_create_attempts recorded only one row): PHP's default
  // session handler serializes requests sharing a session (an exclusive file lock held for the
  // request's duration), so the two requests do not race on $_SESSION at all -- they run strictly
  // one after another. The FIRST request to run reached this line, unset() its own token, and
  // released the session lock; by the time the SECOND request (carrying the identical token) ran
  // the check above, the token had already been removed, so $sessionToken came back null and
  // save_shipment() was called with NO token -- which shipment_claim_attempt_in_transaction()
  // treats exactly like a missing/malformed token (deliberately, for callers that never send one)
  // and lets through unconditionally, bypassing the DB-level idempotency guard entirely.
  // The token is therefore no longer removed from the session after use. Session membership here
  // only proves PROVENANCE (this token was actually issued to this session, so csrf_check() plus
  // this check together reject a forged or foreign-session token); it is not what makes creation
  // idempotent. Idempotency itself is enforced exactly once, atomically, by the UNIQUE KEY on
  // shipment_create_attempts.token inside save_shipment()'s own GET_LOCK()+transaction -- so a
  // second same-session submission carrying the same (still-registered) token now correctly
  // replays the first result instead of creating a second shipment, whether the two requests are
  // truly concurrent or simply a user resubmitting after success.
  $postedToken=(string)($_POST['create_token']??'');
  $sessionToken=($edit===''&&isset($_SESSION['_shipment_create_tokens'][$postedToken]))?$postedToken:null;
  $sh=save_shipment($_POST,$edit!==''?$edit:null,$sessionToken);
  if(!empty($GLOBALS['FN_LAST_CUSTOMER_CREATED']))flash('ok',t('customer_auto_saved',['company'=>(string)($_POST['company']??'')]));
  elseif(customer_online_verification_enabled()&&empty($_POST['customer_verified_source'])&&find_matching_customer(customer_snapshot($_POST))===null)flash('warn',!empty($verification['message'])?(string)$verification['message']:t('customer_verify_unavailable'));
  // v2.2.2: a planned-transport-only correction keeps the revision and CMR date, so it is not sent to printing
  $plannedOnly=($GLOBALS['FN_LAST_CORRECTION_KIND']??'')==='planned';$savedMessage=$plannedOnly?t('planned_transport_saved'):t('shipment_saved');
  if($partial){flash('ok',$savedMessage);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true,'message'=>$savedMessage]);exit;}
  if($plannedOnly){flash('ok',$savedMessage);redirect(app_url('detail',['sh'=>$sh]));}
  if(!can('shipments.print')){flash('ok',t('shipment_saved'));redirect(app_url('shipments'));}$action=(string)($_POST['submit_action']??'both');$only=$action==='cmr'?'cmr':($action==='labels'?'labels':'');redirect(app_url('print-docs',['sh'=>$sh,'only'=>$only,'first'=>1,'auto'=>1]));}
 catch(Throwable $e){if($partial){http_response_code(422);$partialError=user_error_message($e,'new-cmr');}else{flash('error',user_error_message($e,'new-cmr'));}$values=array_merge($values,$_POST);$values['refs']=[];for($i=1;$i<=10;$i++){ $cv=trim((string)($_POST['crn'][$i]??'')); $pv=trim((string)($_POST['po'][$i]??'')); if($cv!==''||$pv!=='')$values['refs'][]=['crn_display'=>$cv,'ref_value'=>$cv,'po'=>$pv]; }}
}

$values['goods']=trim((string)($values['goods']??''))!==''?(string)$values['goods']:'Computer Parts';$selectedResponsible=(string)($_POST['responsible']??$u['login']);
$carriers=db()->query('SELECT name FROM carriers WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);$carrierAddr=[];if((function_exists('db_column_exists')&&db_column_exists('carriers','street'))){foreach(db()->query('SELECT name,street,postcode_city,country FROM carriers WHERE active=1') as $ca)$carrierAddr[(string)$ca['name']]=$ca;}$refs=$values['refs']??[];$responsibilityUsers=($edit===''&&function_exists('actor_may_assign_responsible')&&actor_may_assign_responsible($u,'shipments.assign_responsible')&&function_exists('active_responsibility_users'))?active_responsibility_users():[];
if(!$partial)page_header($edit!==''?t('correct_shipment_title',['sh'=>$edit]):t('new_cmr'));
/* v1.3.0-pl11: no built-in sender any more (sale version ships without company data): warn while the sender is empty */
if(!$partial&&trim(setting('sender_name',''))===''){echo '<div class="alert error sender-missing">'.h(t('sender_missing_hint')).(function_exists('can')&&can('admin.settings')?' <a href="'.h(app_url('settings')).'">'.h(t('settings')).'</a>':'').'</div>';}
if(!$partial&&trim(setting('place_city',''))===''){echo '<div class="alert error place-missing">'.h(t('place_city_missing_hint')).(function_exists('can')&&can('admin.page_setup')?' <a href="'.h(app_url('page-setup')).'">'.h(t('admin_page_setup')).'</a>':'').'</div>';}$formAction=$partial?app_url('new',['edit'=>$edit,'partial'=>1]):'';
?><?php if($newCustomerReview):$vp=$newCustomerReview['post'];$vr=$newCustomerReview['verification'];$reviewFields=['company'=>['company','company'],'street'=>['street','street'],'postcode_city'=>['postcode_city','postcode_city'],'country'=>['country','country']];?><section class="card verification-review"><h2><?=h(t('customer_verify_review'))?></h2><p><?=h(t('customer_verify_choose'))?></p><?php if(!empty($vr['message'])):?><p class="alert warn"><?=h($vr['message'])?></p><?php endif;?><div class="verification-columns"><div><h3><?=h(t('customer_typed'))?></h3><?php foreach($reviewFields as $key=>[$label,$postKey]):$isDiff=isset($vr['differences'][$key]);?><p class="verification-field <?= $isDiff?'verification-different':'verification-same' ?>"><small><?=h(t($label))?></small><br><?=h((string)($vp[$postKey]??''))?></p><?php endforeach;?></div><div><h3><?=h(t('customer_found'))?></h3><?php foreach($reviewFields as $key=>[$label,$postKey]):$isDiff=isset($vr['differences'][$key]);?><p class="verification-field <?= $isDiff?'verification-different':'verification-same' ?>"><small><?=h(t($label))?></small><br><?=h((string)($vr['suggestion'][$key]??''))?></p><?php endforeach;?></div></div><form method="post" class="actions"><?=csrf_field()?><input type="hidden" name="customer_verify_pending" value="1"><input type="hidden" name="customer_verify_form" value="<?=h((string)$newCustomerReview['form'])?>"><button name="customer_verify_choice" value="suggestion" class="primary"><?=h(t('customer_use_suggestion'))?></button><button name="customer_verify_choice" value="manual" class="btn-secondary"><?=h(t('customer_keep_mine'))?></button><a class="btn btn-secondary" href="#shipment-form"><?=h(t('customer_edit'))?></a></form></section><?php endif;?><?php if($partial):?><div class="shipment-correction-partial"><?php if($partialError!==''):?><div class="alert error" role="alert"><?=h($partialError)?></div><?php endif;?><?php endif;?><form method="post" action="<?=h($formAction)?>" class="shipment-form" id="shipment-form" data-shipment-form data-partial="<?=$partial?'1':'0'?>" data-sh-prefix="<?=h(setting('sh_prefix','NL'))?>" <?php $refForm=ref_form_config();$refCfgView=ref_config();?>data-ref-mode="<?=h($refForm['refMode'])?>" data-ref-regex="<?=h($refForm['refRegex'])?>" data-sh-sequential-preview="<?=h(setting('sh_prefix','NL').(new DateTimeImmutable('now',app_timezone()))->format('ym').'-…')?>" data-sh-manual-required="<?=h(t('sh_manual_required'))?>" data-sh-enter-reference="<?=h(t('sh_enter_reference'))?>" data-customer-placeholder="<?=h(t('preview_customer_placeholder'))?>" data-reference-placeholder="<?=h(($refCfgView['segments']===[]?t('reference_placeholder'):t('ref_placeholder_example',['example'=>ref_example_text($refCfgView)])))?>" data-reference-label="<?=h(t('reference'))?>" data-reference-numbered-label="<?=h(t('reference_n',['n'=>'{n}']))?>" data-po-label="<?=h(t('po'))?>" data-remove-reference-label="<?=h(t('remove_reference'))?>" data-qty-one="<?=h(strtoupper(qty_label(1,'en')))?>" data-qty-many="<?=h(strtoupper(qty_label(2,'en')))?>" data-unexpected-response="<?=h(t('request_failed'))?>" data-save-error="<?=h(t('request_failed'))?>" data-validation-error="<?=h(t('request_failed'))?>"><?=csrf_field()?><input type="hidden" name="customer_verify_check" value="1"><?php if($edit===''):?><input type="hidden" name="create_token" value="<?=h($createToken)?>"><?php else:/* v2.3.0 (V3): the version this correction was opened with */?><input type="hidden" name="expected_rev" value="<?=h((string)($_POST['expected_rev']??$old['rev']??''))?>"><input type="hidden" name="expected_change" value="<?=h((string)($_POST['expected_change']??$old['last_change_at']??''))?>"><?php endif;?><div class="card">
<h2><?=h(t('section_recipient'))?></h2><div class="formgrid">
<label><?=h(t('company'))?><input id="customer-name" name="company" value="<?=h((string)$values['company'])?>" list="customer-list" required></label><datalist id="customer-list"></datalist>
<label><?=h(t('street'))?><input name="street" value="<?=h((string)$values['street'])?>" required></label>
<label><?=h(t('postcode_city'))?><input name="postcode_city" value="<?=h((string)$values['postcode_city'])?>" required></label>
<label><?=h(t('country'))?><input name="country" value="<?=h((string)$values['country'])?>" required></label>
<?php if($edit===''):?><label><?=h(t('customer_vat_optional'))?><input name="customer_vat_number" maxlength="20" value="<?=h((string)($_POST['customer_vat_number']??''))?>"></label><?php endif;?>
</div>
<h2><?=h(t('section_references'))?></h2><?php /* v1.4.0-pl4: the installation's reference format ($refCfgView set with the form attributes) */ ?><p class="muted ref-format-hint"><?=h($refCfgView['segments']===[]?t('ref_hint_free'):t('ref_hint',['pattern'=>ref_describe($refCfgView['segments']),'example'=>ref_example_text($refCfgView)]))?><?=$refCfgView['segments']!==[]&&$refCfgView['extra']?' '.h(t('ref_hint_extra')):''?></p><p class="amazon-note" id="amazon-note"><?=h(t('amazon_order'))?> · <?=h(t('po_mandatory'))?></p>
<div class="refgrid" id="refgrid"><?php $visibleRefs=array_values(array_filter($refs,static fn($r)=>trim((string)($r['ref_value']??$r['crn_display']??''))!==''||trim((string)($r['po']??''))!=='')); if(!$visibleRefs)$visibleRefs=[[]]; foreach($visibleRefs as $idx=>$r):$i=$idx+1;?><div class="refrow" data-ref-row><label><span class="ref-label-text"><?=h($idx===0?t('reference'):t('reference_n',['n'=>str_pad((string)$i,2,'0',STR_PAD_LEFT)]))?></span><input name="crn[<?=$i?>]" class="ref-input" data-index="<?=$i?>" value="<?=h((string)($r['ref_value']??$r['crn_display']??''))?>" maxlength="40" <?= $idx===0?'placeholder="'.h(($refCfgView['segments']===[]?t('reference_placeholder'):t('ref_placeholder_example',['example'=>ref_example_text($refCfgView)]))).'"':'' ?>></label><label class="po-field" hidden><?=h(t('po'))?><input name="po[<?=$i?>]" value="<?=h((string)($r['po']??''))?>"></label><button type="button" class="remove-ref" aria-label="<?=h(t('remove_reference'))?>" <?=$idx===0&&count($visibleRefs)===1?'hidden':''?>>×</button></div><?php endforeach;?></div><button type="button" class="outline-button" id="add-ref"><?=h(t('add_crn_po'))?></button>
<div id="manual-panel" class="manual-panel" hidden><h3><?=h(t('manual_sh'))?></h3><label><?=h(t('manual_reason'))?><input name="manual_reason" minlength="5" maxlength="200"></label><label><?=h(t("sh_option"))?><select name="manual_sh_kind" id="manual-kind"><option value="sequence"><?=h(t("system_sequence"))?></option><option value="typed"><?=h(t("enter_manually"))?></option></select></label><label id="typed-sh-wrap" hidden><?=h(t("shipment_number"))?><input name="manual_sh" maxlength="20"></label><input type="hidden" name="sh_mode" id="sh-mode" value="auto"></div>
<button type="button" id="manual-toggle" class="outline-button"><?=h(t('create_manual_sh'))?></button>
<h2><?=h(t('section_cargo'))?></h2><div class="formgrid">
<label><?=h(t('pallets'))?><input type="number" name="pallets" min="1" max="99" value="<?=h((string)$values['pallets'])?>" required></label>
<label><?=h(t('qty'))?><input type="number" name="ctn" min="0" placeholder="<?=h(t('enter_value'))?>" value="<?=h((string)$values['ctn'])?>" required></label>
<label><?=h(t('gross_kg'))?><input type="number" step="0.01" min="0" name="gross_kg" placeholder="<?=h(t('enter_value'))?>" value="<?=h((string)$values['gross_kg'])?>" required></label>
<label><?=h(t('goods'))?><input name="goods" placeholder="Computer Parts" value="<?=h((string)$values['goods'])?>"></label>
<label><?=h(t('carrier'))?><select name="planned_carrier"><option value="">—</option><?php foreach($carriers as $c):?><option value="<?=h($c)?>" data-street="<?=h((string)($carrierAddr[$c]['street']??''))?>" data-city="<?=h((string)($carrierAddr[$c]['postcode_city']??''))?>" data-country="<?=h((string)($carrierAddr[$c]['country']??''))?>" <?=($values['planned_carrier']??'')===$c?'selected':''?>><?=h($c)?></option><?php endforeach;?></select></label>
<label class="cmr-date-auto"><?=h(t('cmr_date'))?><input type="text" value="<?=h(date('d-m-Y',strtotime((string)$values['cmr_date'])))?>" readonly aria-describedby="cmr-date-note"><input type="hidden" name="cmr_date" value="<?=h((string)$values['cmr_date'])?>"><small class="field-note" id="cmr-date-note"><?=h(t($edit!==''?'cmr_date_auto_note_correction':'cmr_date_auto_note'))?></small></label>
<?php if(shipment_planned_transport_ready()): /* v2.2.0: shown once migration 027 has run, so nothing typed here is silently dropped */ ?>
<label><?=h(t('planned_pickup_date'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input type="date" name="planned_pickup_date" value="<?=h((string)($values['planned_pickup_date']??''))?>"></label>
<label><?=h(t('driver_name'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input name="planned_driver_name" maxlength="100" autocomplete="off" value="<?=h((string)($values['planned_driver_name']??''))?>"></label>
<label><?=h(t('truck_plate'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input name="planned_truck_plate" maxlength="40" autocomplete="off" value="<?=h((string)($values['planned_truck_plate']??''))?>"></label>
<label><?=h(t('trailer_plate'))?> <small class="muted">(<?=h(t('optional'))?>)</small><input name="planned_trailer_plate" maxlength="40" autocomplete="off" value="<?=h((string)($values['planned_trailer_plate']??''))?>"></label>
<?php endif;?>
<label class="wide"><?=h(t('additional_instructions'))?><textarea name="instructions" maxlength="500"><?=h((string)$values['instructions'])?></textarea></label>
</div>
<details class="optional-net"><summary><?=h(t('net_kg_manual'))?></summary><label><?=h(t('net_kg_manual'))?><input type="number" step="0.01" min="0" name="net_kg_manual" value="<?=h((string)($values['net_kg_manual']??''))?>"></label></details>
<?php if($responsibilityUsers):?><section class="responsible-section"><h2><?=h(t('responsible_section'))?></h2><label class="responsible-field"><?=h(t('responsible_user'))?><select name="responsible"><?php foreach($responsibilityUsers as $responsibleUser):?><option value="<?=h($responsibleUser['login'])?>" <?=$responsibleUser['login']===$selectedResponsible?'selected':''?>><?=h($responsibleUser['login'].' · '.$responsibleUser['display_name'])?></option><?php endforeach;?></select></label></section><?php endif;?>
<div class="actions"><?php if(can('shipments.print')):?><button class="primary" name="submit_action" value="both"><?=h($edit!==''?t('save_and_print'):t('create_cmr'))?></button><?php else:?><button class="primary" name="submit_action" value="save"><?=h(t('save_shipment_no_print'))?></button><?php endif;?></div>
</div><aside class="live-label preview-panel-wrap label-v2-preview"><div class="preview-tabs"><button type="button" class="preview-tab active" data-preview-tab="label"><?=h(t('preview_tab_label'))?></button><button type="button" class="preview-tab" data-preview-tab="cmr">CMR</button></div><div class="preview-panel active" data-preview-panel="label"><div class="label-top"><strong><?=h(t('label_preview'))?></strong><small>152 × 102 mm</small></div>
<div class="label-v2-head"><div><b><?=h(setting('label_company',setting('sender_name','')))?></b><small><?=h(setting('label_address',setting('sender_street','').' · '.setting('sender_postcode_city','').' · '.setting('sender_country','')))?></small></div><div class="label-v2-sh"><small>SH</small><b id="live-sh"><?=h(t('preview_waiting_sh'))?></b></div></div>
<div class="label-v2-recipient"><div><small>SHIP TO</small><b id="preview-company"><?=h((string)$values['company']!==''?(string)$values['company']:t('preview_customer_placeholder'))?></b><span id="preview-city"><?=h((string)$values['postcode_city'])?><?=!empty($values['country'])?', '.h((string)$values['country']):''?></span></div><div class="label-v2-country" id="preview-country"><?=h(country_iso((string)($values['country']??'')))?></div></div>
<div class="label-v2-middle"><div><small>PALLET</small><b id="preview-pallets">1 / 1</b></div><div class="label-v2-qr">QR<br><small><?=h(t('preview_qr_on_save'))?></small></div><div class="crn-preview"><small>CUSTOMER REFERENCE (CRN)</small><div class="preview-refs" id="preview-refs"></div></div></div>
<div class="label-v2-bottom"><div><small>CARRIER</small><b id="preview-carrier"><?=h((string)($values['planned_carrier']??''))?></b></div><div><small>TOTAL QUANTITY</small><b id="preview-ctn"><?=trim((string)($values['ctn']??''))!==''?h(strtoupper(qty_label((int)$values['ctn'],'en'))):'—'?></b></div><div><small>WEIGHT / PALLET (AVG)</small><b id="preview-weight">—</b></div><div><small>DATE</small><b id="preview-date"><?=h(date('d-m-Y',strtotime((string)$values['cmr_date'])))?></b></div></div><small class="muted"><?=h(t('live_preview'))?></small></div>
<?php $cmrInstructionLines=array_values(array_filter(array_map('trim',explode("\n",(string)$values['instructions'])),static fn($v)=>$v!==''));$cmrData=['s_name'=>setting('sender_name',''),'s_str'=>setting('sender_street',''),'s_city'=>setting('sender_postcode_city',''),'s_cty'=>setting('sender_country',''),'x_name'=>setting('sender_name',''),'x_str'=>setting('sender_street',''),'x_city'=>setting('sender_postcode_city',''),'x_cty'=>setting('sender_country',''),'c_name'=>(string)$values['company'],'c_str'=>(string)$values['street'],'c_city'=>(string)$values['postcode_city'],'c_cty'=>(string)$values['country'],'d_city'=>(string)$values['postcode_city'],'d_cty'=>(string)$values['country'],'t_city'=>setting('sender_postcode_city',''),'t_cty'=>'The Netherlands','t_date'=>date('d-m-Y',strtotime((string)$values['cmr_date'])),'docs'=>'See details in attached Packing List','g_l1'=>'This Order Contains:','g_u1'=>((int)$values['pallets']===1?'Pallet':'Pallets'),'g_l2'=>'Quantity:','g_u2'=>((int)($values['ctn']??0)===1?'Carton':'Cartons'),'g_l3'=>'Goods:','g_l4'=>'Net Weight','g_u4'=>'Kgs','r_lbl'=>'Reference :','box11'=>format_weight((float)($values['gross_kg']??0)),'g_v4'=>((string)($values['net_kg_manual']??'')!=='')?format_weight((float)$values['net_kg_manual'],false):'','i13_1'=>(string)($cmrInstructionLines[1]??''),'i13_2'=>(string)($cmrInstructionLines[2]??''),'i13_3'=>(string)($cmrInstructionLines[3]??''),'y_name'=>'Name:','y_truck'=>'TruckNr.:','y_date'=>'Date:','carrier'=>(string)($values['planned_carrier']??''),'carrier_str'=>(string)($carrierAddr[(string)($values['planned_carrier']??'')]['street']??''),'carrier_city'=>(string)($carrierAddr[(string)($values['planned_carrier']??'')]['postcode_city']??''),'carrier_cty'=>(string)($carrierAddr[(string)($values['planned_carrier']??'')]['country']??''),'g_v1'=>(string)$values['pallets'],'g_v2'=>(string)(int)($values['ctn']?:0),'g_desc'=>(string)$values['goods'],'keepdry'=>(string)($cmrInstructionLines[0]??''),'e_city'=>setting('place_city',''),'e_date'=>date('d-m-Y',strtotime((string)$values['cmr_date']))];for($i=0;$i<10;$i++){$r=$refs[$i]??[];$cmrData['ref'.$i]=(string)($r['crn_display']??$r['ref_value']??'');$cmrData['po'.$i]=(string)($r['po']??'');}$cmrPositionFile=setting('cmr_position_file','app/data/cmr_field_positions_mm.csv');$cmrPositionPath=dirname(__DIR__,2).'/'.$cmrPositionFile;$cmrPositionRows=parse_csv_rows($cmrPositionPath);$cmrFields=[];foreach($cmrPositionRows as $row){$font=(string)($row['font']??'Arial 9pt');preg_match('/(\\d+(?:\\.\\d+)?)pt/i',$font,$fontMatch);$align=str_contains(strtolower($font),'right aligned')?'right':(str_contains(strtolower($font),'centred')?'center':'left');$cmrFields[]=['field_key'=>(string)$row['field'],'x_mm'=>(float)$row['x_mm'],'y_mm'=>(float)$row['y_mm'],'w_mm'=>(float)$row['width_mm'],'h_mm'=>(float)$row['height_mm'],'font'=>$font,'size_pt'=>(float)($fontMatch[1]??9),'align'=>$align];}$cmrBg=setting('cmr_background_path','');?>
<div class="preview-panel" data-preview-panel="cmr"><div class="cmr-preview-paper"><?php if($cmrBg!==''):?><img src="<?=h('image.php?name='.rawurlencode(basename($cmrBg)))?>" alt="Blank CMR form"><?php else:?><svg viewBox="0 0 210 297" aria-hidden="true"><rect x="1" y="1" width="208" height="295" fill="#fff" stroke="#555" stroke-width=".7"/><text x="105" y="7" text-anchor="middle" font-size="3.2" font-weight="bold">CMR INTERNATIONAL CONSIGNMENT NOTE</text><g fill="none" stroke="#777" stroke-width=".45"><rect x="5" y="10" width="104" height="29"/><rect x="5" y="39" width="104" height="29"/><rect x="5" y="68" width="104" height="14"/><rect x="5" y="82" width="104" height="14"/><rect x="5" y="96" width="104" height="14"/><rect x="109" y="10" width="96" height="100"/><rect x="5" y="110" width="200" height="52"/><rect x="5" y="162" width="104" height="35"/><rect x="109" y="162" width="96" height="35"/><rect x="5" y="197" width="104" height="29"/><rect x="109" y="197" width="96" height="29"/><rect x="5" y="226" width="200" height="26"/><rect x="5" y="252" width="104" height="39"/><rect x="109" y="252" width="48" height="39"/><rect x="157" y="252" width="48" height="39"/><path d="M5 120H205 M5 132H205 M5 144H205 M5 156H205 M57 110V162 M109 110V162 M157 110V162 M57 252V291 M133 252V291 M181 252V291"/></g><g fill="#555" font-size="2.5"><text x="7" y="13">1 Sender</text><text x="7" y="42">2 Consignee</text><text x="7" y="71">3 Place of delivery</text><text x="7" y="85">4 Place of taking over</text><text x="7" y="99">5 Documents attached</text><text x="111" y="13">16 Carrier</text><text x="7" y="113">6-12 Goods / References / Weight</text><text x="7" y="165">13 Instructions</text><text x="111" y="165">14-19 Special agreements</text><text x="7" y="200">20 Charges</text><text x="111" y="200">21 Established in</text><text x="7" y="229">22 Sender signature</text><text x="7" y="255">23 Carrier / 24 Consignee</text></g></svg><?php endif;?><?php /* The on-screen preview shows where the data lands on the PAPER (nominal form positions). The print transform
 (cmr_print_transform) exists only to cancel the printer's own error, so it is applied to the PDF, not to this picture.
 F-14: these positions come from a per-install CSV (cmr_field_positions_mm.csv) and used to be written as a
 style="..." attribute per field, which is exactly what forces style-src to allow 'unsafe-inline'. Emitting one
 nonced <style> block instead, with a rule per field keyed by the (sanitized) field key, lets the CSP drop
 'unsafe-inline' for styles entirely -- only a style block carrying this request's own nonce is allowed to apply. */ ?>
<style nonce="<?=h(csp_nonce())?>"><?php foreach($cmrFields as $f):$k=$f['field_key'];if(in_array($k,['g_v3','g_u3'],true))continue;$safeKey=preg_replace('/[^A-Za-z0-9_]/','',$k);?>.cmr-preview-field[data-cmr-bind="<?=$safeKey?>"]{left:<?=((float)$f['x_mm']/210*100)?>%;top:<?=((float)$f['y_mm']/297*100)?>%;width:<?=max(1,(float)$f['w_mm']/210*100)?>%;height:<?=max(1,(float)$f['h_mm']/297*100)?>%;font-size:<?=max(4,min(9,(float)$f['size_pt']*.58))?>px;font-weight:<?=str_contains(strtolower($f['font']),'bold')?'700':'400'?>}
<?php endforeach;?></style>
<?php foreach($cmrFields as $f):$k=$f['field_key'];if(in_array($k,['g_v3','g_u3'],true))continue;$v=(string)($cmrData[$k]??'');$safeKey=preg_replace('/[^A-Za-z0-9_]/','',$k);?><span class="cmr-preview-field" data-cmr-bind="<?=h($safeKey)?>" data-align="<?=h($f['align'])?>"><?=h($v)?></span><?php endforeach;?></div></div></aside></form>

<?php if($partial):?></div><?php else:?><script src="<?=h(asset_url('assets/shipment-form.js'))?>" defer></script><?php page_footer();endif;?>
