<?php
declare(strict_types=1);
// load a shipment by scanning its pallet labels (phone camera, jsQR) or typing the pallet number.
// 2026-11-24 (issue #3, layer 2): sh can also be a comma-separated list of 2+ SH -- a combined scan session for
// several shipments going on the same truck, opened from the Outbound list's "Scan selected" button. A
// single SH keeps the exact same markup and behaviour as before (see the $group===false branches below).
$u = require_perm('loading.confirm');
$responsibilityUsers = (function_exists('actor_may_assign_responsible') && actor_may_assign_responsible($u, 'loading.assign_responsible') && function_exists('active_responsibility_users')) ? active_responsibility_users() : [];
$shParam = trim(to_str($_GET['sh'] ?? ''));
$shList = array_values(array_unique(array_filter(array_map('trim', explode(',', $shParam)), static fn ($v) => $v !== '')));
$group = count($shList) > 1;
if (count($shList) > LOADING_GROUP_MAX_SHIPMENTS) { // 2.11.3: same limit as the scan, reset and confirmation requests
    flash('error', t('err_loading_group_too_large', ['max' => (string)LOADING_GROUP_MAX_SHIPMENTS, 'n' => (string)count($shList)]));
    redirect(app_url('loading'));
}
// the planned truck plate (migration 027) pre-fills the truck plate of the confirmation form below
$plannedTruckSql = shipment_planned_transport_ready() ? 'planned_truck_plate,' : "'' planned_truck_plate,";
if (!$group) {
    $sh = $shList[0] ?? $shParam;
    $q = db()->prepare("SELECT sh,company,country_iso,pallets,planned_carrier,{$plannedTruckSql}cmr_status,loading_status FROM shipments WHERE sh=?");
    $q->execute([$sh]);
    $s = $q->fetch(PDO::FETCH_ASSOC);
    if (!$s || $s['cmr_status'] === 'Cancelled' || $s['loading_status'] !== 'Pending') {
        flash('error', t('err_unavailable_loading'));
        redirect(app_url('loading'));
    }
    $state = pallet_scan_state(db(), $sh);
    $shipments = [$s];
    $scope = $sh;
    $pageTitle = t('scan_title', ['sh' => $sh]);
} else {
    $placeholders = implode(',', array_fill(0, count($shList), '?'));
    $q = db()->prepare("SELECT sh,company,country_iso,pallets,planned_carrier,{$plannedTruckSql}cmr_status,loading_status FROM shipments WHERE sh IN ($placeholders)");
    $q->execute($shList);
    $rowsBySh = [];
    foreach (fetch_rows($q) as $row) {
        $rowsBySh[to_str($row['sh'])] = $row;
    }
    $valid = [];
    foreach ($shList as $candidate) {
        if (($row = $rowsBySh[$candidate] ?? null) && $row['cmr_status'] !== 'Cancelled' && $row['loading_status'] === 'Pending') {
            $valid[] = $candidate;
        }
    }
    if (!$valid) {
        flash('error', t('err_unavailable_loading'));
        redirect(app_url('loading'));
    }
    $dropped = array_diff($shList, $valid);
    if ($dropped) {
        flash('warn', t('scan_group_some_dropped', ['sh' => implode(', ', $dropped)]));
    }
    $shList = $valid;
    $shipments = array_map(static fn ($sh) => $rowsBySh[$sh], $shList);
    $state = pallet_scan_state_group(db(), $shList);
    $scope = implode(',', $shList);
    $pageTitle = t('scan_title_group', ['n' => (string)count($shList)]);
}
$activeCarriers = pdo_query(db(), 'SELECT name FROM carriers WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$loadedAtDefault = (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d\TH:i');
page_header($pageTitle);
?>
<section class="card scan-page" id="scan-page" data-sh="<?=h($scope)?>" data-group="<?=$group ? '1' : '0'?>" data-api="<?=h(app_url('loading-scan-api'))?>" data-save="<?=h(app_url($group ? 'loading-save-batch' : 'loading-save'))?>" data-token-url="<?=h(app_url('csrf-token'))?>" data-reset="<?=h(app_url('loading-scan-reset'))?>" data-msg-incomplete="<?=h(t('scan_confirm_incomplete', ['missing' => '{missing}']))?>" data-user="<?=h(to_str($u['login'] ?? ''))?>" data-msg-other-user="<?=h(t('scan_other_user'))?>" data-msg-session="<?=h(t('scan_session_expired'))?>" data-back="<?=h(app_url('loading'))?>"
 data-msg-ok="<?=h(t('scan_ok'))?>" data-msg-duplicate="<?=h(t('scan_duplicate'))?>" data-msg-wrong="<?=h(t('scan_wrong_shipment'))?>" data-msg-invalid="<?=h(t('scan_invalid'))?>" data-msg-invalid-token="<?=h(t('scan_invalid_token'))?>" data-msg-unknown="<?=h(t('scan_unknown'))?>" data-msg-void="<?=h(t('scan_void'))?>" data-msg-not-pending="<?=h(t('scan_not_pending'))?>" data-msg-network="<?=h(t('scan_network_error'))?>" data-msg-server="<?=h(t('scan_server_error'))?>" data-msg-server-stopped="<?=h(t('scan_server_error_stopped'))?>" data-msg-rejected="<?=h(t('scan_request_rejected'))?>" data-msg-camera-denied="<?=h(t('scan_camera_denied'))?>" data-msg-camera-unavailable="<?=h(t('scan_camera_unavailable'))?>" data-msg-complete="<?=h(t('scan_complete'))?>" data-state-done="<?=h(t('scan_state_done'))?>" data-state-missing="<?=h(t('scan_state_missing'))?>">
 <?=csrf_field()?>
 <?php if (!$group):?>
 <div class="scan-summary"><div><b><?=h($shipments[0]['company'])?></b> <span class="muted">(<?=h(to_str($shipments[0]['country_iso']))?>)</span></div><div class="scan-progress" aria-live="polite"><span data-scan-count><?=$state['scanned']?></span> / <span data-scan-total><?=$state['total']?></span> <?=h(t('th_pallets'))?></div></div>
 <?php else:?>
 <div class="scan-summary scan-summary-group"><ul class="scan-group-list"><?php foreach ($shipments as $ship):?><li><b><?=h($ship['sh'])?></b> · <?=h($ship['company'])?> <span class="muted">(<?=h(to_str($ship['country_iso']))?>)</span></li><?php endforeach;?></ul><div class="scan-progress" aria-live="polite"><span data-scan-count><?=$state['scanned']?></span> / <span data-scan-total><?=$state['total']?></span> <?=h(t('th_pallets'))?></div></div>
 <?php endif;?>
 <div id="scan-status" class="scan-status" role="status" aria-live="assertive"><?=h(t('scan_ready'))?></div>
 <div class="scan-camera">
  <div class="scan-viewport"><video id="scan-video" playsinline muted hidden></video>
  <div class="scan-flash" id="scan-flash" aria-hidden="true"><b></b><span></span></div></div>
  <div class="scan-live" id="scan-live" hidden><?=h(t('scan_looking'))?></div>
  <canvas id="scan-canvas" hidden></canvas>
  <button type="button" class="primary scan-start" id="scan-start"><?=h(t('scan_start_camera'))?></button>
  <button type="button" class="btn-secondary scan-stop" id="scan-stop" hidden><?=h(t('scan_stop_camera'))?></button>
 </div>
 <?php if (can('loading.manual_entry')): /* typed codes need their own permission */ ?><form id="scan-manual" class="scan-manual" method="post" autocomplete="off"><label><?=h(t('scan_manual_label'))?><input name="code" inputmode="text" autocapitalize="characters" spellcheck="false" placeholder="<?=h($group ? $shList[0] : $sh)?>-P01"></label><button type="submit" class="btn-secondary"><?=h(t('scan_manual_add'))?></button></form><?php endif;?>
 <?php if (!$group):?>
 <ol class="scan-pallets" id="scan-pallets"><?php foreach ($state['pallets'] as $p):?><li data-pallet-no="<?=to_int($p['pallet_no'])?>" data-scan-key="<?=h($sh)?>|<?=to_int($p['pallet_no'])?>" class="<?=$p['scanned_at'] !== null ? 'scanned' : ''?>"><span class="scan-pallet-no"><?=h(t('pallet_n', ['n' => (string)to_int($p['pallet_no'])]))?></span><span class="scan-pallet-state"><?=h($p['scanned_at'] !== null ? t('scan_state_done') : t('scan_state_missing'))?></span></li><?php endforeach;?></ol>
 <?php else:?>
 <div class="scan-pallets-groups" id="scan-pallets"><?php foreach ($shipments as $ship):?><div class="scan-pallet-group"><h3><?=h(to_arr($ship)['sh'])?> · <?=h(to_arr($ship)['company'])?></h3><ol class="scan-pallets"><?php foreach ($state['pallets'] as $p):if ($p['sh'] !== to_arr($ship)['sh']) {
     continue;
 }?><li data-pallet-no="<?=to_int($p['pallet_no'])?>" data-scan-key="<?=h(to_arr($ship)['sh'])?>|<?=to_int($p['pallet_no'])?>" class="<?=$p['scanned_at'] !== null ? 'scanned' : ''?>"><span class="scan-pallet-no"><?=h(t('pallet_n', ['n' => (string)to_int($p['pallet_no'])]))?></span><span class="scan-pallet-state"><?=h($p['scanned_at'] !== null ? t('scan_state_done') : t('scan_state_missing'))?></span></li><?php endforeach;?></ol></div><?php endforeach;?></div>
 <?php endif;?>
</section>
<section class="card scan-confirm" id="scan-confirm" data-complete="<?=$state['scanned'] >= $state['total'] ? '1' : '0'?>" data-group="<?=$group ? '1' : '0'?>">
 <h2><?=h(t('confirm_loading'))?></h2>
 <form id="scan-confirm-form" method="post" novalidate><?=csrf_field()?><?php if (!$group):?><input type="hidden" name="sh" value="<?=h($sh)?>"><?php else:foreach ($shList as $groupSh):?><input type="hidden" name="sh[]" value="<?=h($groupSh)?>"><?php endforeach;endif;?><input type="hidden" name="loaded_at_local" value="<?=h($loadedAtDefault)?>">
  <div class="formgrid">
   <label><?=h(t('actual_carrier'))?><select name="carrier_choice" required><option value=""><?=h(t('select_carrier'))?></option><?php foreach ($activeCarriers as $carrier):?><option value="<?=h($carrier)?>" <?=(!$group && $carrier === to_str($shipments[0]['planned_carrier'])) ? 'selected' : ''?>><?=h($carrier)?></option><?php endforeach;?><option value="__other__"><?=h(t('other'))?></option></select></label>
   <label data-other-carrier hidden><?=h(t('other_carrier'))?><input name="other_carrier" maxlength="150" disabled></label>
   <?php $truckPrefill = array_values(array_unique(array_map(static fn ($ship) => to_str(($ship['planned_truck_plate'] ?? '')), $shipments)));
$truckPrefill = count($truckPrefill) === 1 ? $truckPrefill[0] : '';?><label><?=h(t('truck_plate'))?><input name="truck_plate" maxlength="40" autocomplete="off" value="<?=h($truckPrefill)?>"></label><label><?=h(t('seal_number'))?><input name="seal_number" maxlength="40" autocomplete="off"></label><?php if (loading_photos_enabled()):?><label><?=h(t('loading_photos'))?><input type="file" name="loading_photos[]" accept="image/jpeg,image/png,image/webp" capture="environment" multiple><small class="field-help"><?=h(t('loading_photos_help', ['max' => (string)LOADING_PHOTOS_MAX]))?></small></label><?php endif;?>
   <?php /* "Loaded by" picker, only with loading.assign_responsible (Admin by default); without it the server records the signed-in user */ if ($responsibilityUsers):?><label><?=h(t('loaded_by'))?><select name="responsible"><?php foreach ($responsibilityUsers as $responsibleUser):?><option value="<?=h(to_arr($responsibleUser)['login'])?>" <?=to_arr($responsibleUser)['login'] === $u['login'] ? 'selected' : ''?>><?=h(to_str(to_arr($responsibleUser)['login']).' · '.to_str(to_arr($responsibleUser)['display_name']))?></option><?php endforeach;?></select></label><?php endif;?>
  </div>
  <?php if (!$group):?>
  <label class="dialog-check scan-incomplete" id="scan-incomplete" <?=$state['scanned'] >= $state['total'] ? 'hidden' : ''?>><input type="checkbox" name="confirm_incomplete" value="1" <?=$state['scanned'] >= $state['total'] ? 'disabled' : 'required'?>> <span data-incomplete-text><?=h(t('scan_confirm_incomplete', ['missing' => (string)max(0, $state['total'] - $state['scanned'])]))?></span></label>
  <?php endif;?>
  <input type="hidden" name="from_scan" value="1">
  <p class="alert error" id="scan-confirm-error" role="alert" hidden></p>
  <!-- 2026-11-24: a combined session has no "load anyway" override -- Felipe: "só se estiverem escaneadas" -- the
       submit button stays disabled (and the server refuses with err_batch_incomplete regardless) until every
       shipment in the group is fully scanned. -->
  <div class="actions"><button type="submit" class="primary" <?=($group && $state['scanned'] < $state['total']) ? 'disabled' : ''?>><?=h(t('confirm_loading'))?></button><button type="button" class="btn-danger" id="scan-cancel"><?=h(t('scan_cancel'))?></button></div>
 </form>
</section>
<dialog id="scan-cancel-dialog" class="confirm-dialog scan-cancel-dialog" aria-labelledby="scan-cancel-title"><form method="dialog" class="confirm-dialog-form"><h2 id="scan-cancel-title"><?=h(t('scan_cancel_title'))?></h2><p><?=h(t('scan_cancel_text'))?></p><div class="actions"><button value="no" class="btn-secondary"><?=h(t('scan_cancel_keep'))?></button><button value="yes" class="btn-danger" id="scan-cancel-yes"><?=h(t('scan_cancel_confirm'))?></button></div></form></dialog>
<script src="<?=h(asset_url('assets/vendor/jsQR.js'))?>"></script>
<script src="<?=h(asset_url('assets/loading-scan.js'))?>"></script>
<?php page_footer();
