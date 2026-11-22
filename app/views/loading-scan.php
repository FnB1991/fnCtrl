<?php
declare(strict_types=1);
// v1.3.0-pl1: load a shipment by scanning its pallet labels (phone camera, jsQR) or typing the pallet number.
$u=require_perm('loading.confirm');
$sh=trim((string)($_GET['sh']??''));
$q=db()->prepare("SELECT sh,company,country_iso,pallets,planned_carrier,cmr_status,loading_status FROM shipments WHERE sh=?");$q->execute([$sh]);$s=$q->fetch(PDO::FETCH_ASSOC);
if(!$s||$s['cmr_status']==='Cancelled'||$s['loading_status']!=='Pending'){flash('error',t('err_unavailable_loading'));redirect(app_url('loading'));}
$state=pallet_scan_state(db(),$sh);
$activeCarriers=db()->query('SELECT name FROM carriers WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$loadedAtDefault=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\TH:i');
page_header(t('scan_title',['sh'=>$sh]));
?>
<section class="card scan-page" id="scan-page" data-sh="<?=h($sh)?>" data-api="<?=h(app_url('loading-scan-api'))?>" data-save="<?=h(app_url('loading-save'))?>" data-token-url="<?=h(app_url('csrf-token'))?>" data-reset="<?=h(app_url('loading-scan-reset'))?>" data-msg-incomplete="<?=h(t('scan_confirm_incomplete',['missing'=>'{missing}']))?>" data-user="<?=h((string)($u['login']??''))?>" data-msg-other-user="<?=h(t('scan_other_user'))?>" data-msg-session="<?=h(t('scan_session_expired'))?>" data-back="<?=h(app_url('loading'))?>"
 data-msg-ok="<?=h(t('scan_ok'))?>" data-msg-duplicate="<?=h(t('scan_duplicate'))?>" data-msg-wrong="<?=h(t('scan_wrong_shipment'))?>" data-msg-invalid="<?=h(t('scan_invalid'))?>" data-msg-invalid-token="<?=h(t('scan_invalid_token'))?>" data-msg-unknown="<?=h(t('scan_unknown'))?>" data-msg-void="<?=h(t('scan_void'))?>" data-msg-not-pending="<?=h(t('scan_not_pending'))?>" data-msg-network="<?=h(t('scan_network_error'))?>" data-msg-camera-denied="<?=h(t('scan_camera_denied'))?>" data-msg-camera-unavailable="<?=h(t('scan_camera_unavailable'))?>" data-msg-complete="<?=h(t('scan_complete'))?>" data-state-done="<?=h(t('scan_state_done'))?>" data-state-missing="<?=h(t('scan_state_missing'))?>" data-msg-sending="<?=h(t('scan_sending_queue'))?>" data-msg-queue-pending="<?=h(t('scan_queue_not_sent'))?>">
 <?=csrf_field()?>
 <div class="scan-summary"><div><b><?=h($s['company'])?></b> <span class="muted">(<?=h((string)$s['country_iso'])?>)</span></div><div class="scan-progress" aria-live="polite"><span data-scan-count><?=(int)$state['scanned']?></span> / <span data-scan-total><?=(int)$state['total']?></span> <?=h(t('th_pallets'))?></div></div>
 <div id="scan-status" class="scan-status" role="status" aria-live="assertive"><?=h(t('scan_ready'))?></div>
 <div class="scan-camera">
  <div class="scan-viewport"><video id="scan-video" playsinline muted hidden></video>
  <div class="scan-flash" id="scan-flash" aria-hidden="true"><b></b><span></span></div></div>
  <div class="scan-live" id="scan-live" hidden><?=h(t('scan_looking'))?></div>
  <canvas id="scan-canvas" hidden></canvas>
  <button type="button" class="primary scan-start" id="scan-start"><?=h(t('scan_start_camera'))?></button>
  <button type="button" class="btn-secondary scan-stop" id="scan-stop" hidden><?=h(t('scan_stop_camera'))?></button>
 </div>
 <form id="scan-manual" class="scan-manual" method="post" autocomplete="off"><label><?=h(t('scan_manual_label'))?><input name="code" inputmode="text" autocapitalize="characters" spellcheck="false" placeholder="3 · <?=h($sh)?>-P03"></label><button type="submit" class="btn-secondary"><?=h(t('scan_manual_add'))?></button></form>
 <ol class="scan-pallets" id="scan-pallets"><?php foreach($state['pallets'] as $p):?><li data-pallet-no="<?=(int)$p['pallet_no']?>" class="<?=$p['scanned_at']!==null?'scanned':''?>"><span class="scan-pallet-no"><?=h(t('pallet_n',['n'=>(string)(int)$p['pallet_no']]))?></span><span class="scan-pallet-state"><?=h($p['scanned_at']!==null?t('scan_state_done'):t('scan_state_missing'))?></span></li><?php endforeach;?></ol>
</section>
<section class="card scan-confirm" id="scan-confirm" data-complete="<?=$state['scanned']>=$state['total']?'1':'0'?>">
 <h2><?=h(t('confirm_loading'))?></h2>
 <form id="scan-confirm-form" method="post" novalidate><?=csrf_field()?><input type="hidden" name="sh" value="<?=h($sh)?>"><input type="hidden" name="loaded_at_local" value="<?=h($loadedAtDefault)?>">
  <div class="formgrid">
   <label><?=h(t('actual_carrier'))?><select name="carrier_choice" required><option value=""><?=h(t('select_carrier'))?></option><?php foreach($activeCarriers as $carrier):?><option value="<?=h($carrier)?>" <?=$carrier===(string)$s['planned_carrier']?'selected':''?>><?=h($carrier)?></option><?php endforeach;?><option value="__other__"><?=h(t('other'))?></option></select></label>
   <label data-other-carrier hidden><?=h(t('other_carrier'))?><input name="other_carrier" maxlength="150" disabled></label>
   <label><?=h(t('truck_plate'))?><input name="truck_plate" maxlength="40" autocomplete="off"></label>
  </div>
  <label class="dialog-check scan-incomplete" id="scan-incomplete" <?=$state['scanned']>=$state['total']?'hidden':''?>><input type="checkbox" name="confirm_incomplete" value="1" <?=$state['scanned']>=$state['total']?'disabled':'required'?>> <span data-incomplete-text><?=h(t('scan_confirm_incomplete',['missing'=>(string)max(0,$state['total']-$state['scanned'])]))?></span></label>
  <input type="hidden" name="from_scan" value="1">
  <p class="alert error" id="scan-confirm-error" role="alert" hidden></p>
  <div class="actions"><button type="submit" class="primary"><?=h(t('confirm_loading'))?></button><button type="button" class="btn-danger" id="scan-cancel"><?=h(t('scan_cancel'))?></button></div>
 </form>
</section>
<dialog id="scan-cancel-dialog" class="confirm-dialog scan-cancel-dialog" aria-labelledby="scan-cancel-title"><form method="dialog" class="confirm-dialog-form"><h2 id="scan-cancel-title"><?=h(t('scan_cancel_title'))?></h2><p><?=h(t('scan_cancel_text'))?></p><div class="actions"><button value="no" class="btn-secondary"><?=h(t('scan_cancel_keep'))?></button><button value="yes" class="btn-danger" id="scan-cancel-yes"><?=h(t('scan_cancel_confirm'))?></button></div></form></dialog>
<script src="<?=h(asset_url('assets/vendor/jsQR.js'))?>"></script>
<script src="<?=h(asset_url('assets/loading-scan.js'))?>"></script>
<?php page_footer();
