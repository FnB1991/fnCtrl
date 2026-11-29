<?php
declare(strict_types=1);
$u=require_perm('loading.view');
// 2026-11-24 (issue #3): pallet_total/pallet_scanned drive the batch-confirm checkbox -- a shipment can only be
// selected for the combined "confirm loading" step once every active pallet has been scanned (or it has none).
$rows=db()->query("SELECT s.sh,s.company,s.country_iso,s.pallets,s.ctn,s.planned_carrier,GROUP_CONCAT(COALESCE(NULLIF(r.crn_display,''), r.ref_value) ORDER BY r.position SEPARATOR ', ') crns,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active') pallet_total,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active' AND p.scanned_at IS NOT NULL) pallet_scanned FROM shipments s LEFT JOIN shipment_refs r ON r.sh=s.sh WHERE s.cmr_status='Printed' AND s.loading_status='Pending' GROUP BY s.sh ORDER BY s.cmr_date,s.sh")->fetchAll(PDO::FETCH_ASSOC);
$activeCarriers=db()->query('SELECT name FROM carriers WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);$responsibilityUsers=(($u['role']??'')==='admin'&&function_exists('active_responsibility_users'))?active_responsibility_users():[];$loadedAtDefault=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\\TH:i');
page_header(t('nav_outbound'));
// v2.0.0: quick link to what already shipped today, so operators don't have to leave this screen and
// filter Shipments manually to check (idea raised during the v2.0 UI review).
$tz=new DateTimeZone('Europe/Amsterdam');$todayStart=(new DateTimeImmutable('today',$tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$loadedTodayStmt=db()->prepare("SELECT COUNT(*) FROM shipments WHERE loading_status='Loaded' AND loaded_at>=?");$loadedTodayStmt->execute([$todayStart]);$loadedTodayCount=(int)$loadedTodayStmt->fetchColumn();
?>
<div class="loading-refresh-bar"><div role="status" aria-live="polite" data-refresh data-loading-refresh class="muted" data-running-text="<?=h(t('server_refresh'))?>" data-paused-text="<?=h(t('loading_refresh_paused'))?>"><?=h(t('server_refresh'))?></div><div style="display:flex;align-items:center;gap:12px"><a class="btn-secondary btn-compact" href="<?=h(app_url('shipments',['period'=>'loaded_today']))?>"><?=h(t('dashboard_view_loaded_today'))?> (<?=$loadedTodayCount?>)</a><button type="button" class="btn-secondary btn-compact" data-loading-pause aria-pressed="false" data-pause-label="<?=h(t('loading_refresh_pause'))?>" data-resume-label="<?=h(t('loading_refresh_resume'))?>"><?=h(t('loading_refresh_pause'))?></button></div></div>
<?php if(can('loading.confirm')):?>
<!-- 2026-11-24 (issue #3): batch bar. Invisible (not display:none) while nothing is selected, so it always reserves
     its own space and the table below it never reflows when the first row is checked (post-release review finding).
     A row's checkbox is always selectable -- "Escanear selecionadas" works on any pending shipment, scanned or not;
     "Confirmar carregamento selecionado" stays disabled unless every CHECKED row is fully scanned (or has no pallets)
     -- "só se estiverem escaneadas". -->
<div class="loading-batch-bar is-empty" id="loading-batch-bar" aria-hidden="true"><span data-batch-count></span><button type="button" class="btn-secondary btn-compact" id="loading-batch-scan-open"><?=h(t('loading_batch_scan_button'))?></button><button type="button" class="btn primary btn-compact" id="loading-batch-open" disabled><?=h(t('loading_batch_confirm_button'))?></button></div>
<?php endif;?>
<div class="tablewrap loading-table-wrap"><table class="grid" id="loading-table"><caption class="sr-only"><?=h(t('nav_outbound'))?></caption><thead><tr>
<?php if(can('loading.confirm')):?><th class="loading-batch-col"><span class="sr-only"><?=h(t('loading_batch_select'))?></span></th><?php endif;?>
<th>SH</th><th><?=h(t('th_customer'))?></th><th>CRN</th><th><?=h(t('th_pallets'))?></th><th><?=h(t('qty'))?></th><th><?=h(t('loading_carrier'))?></th>
</tr></thead><tbody id="loading-rows">
<?php foreach($rows as $r):$scannable=(int)$r['pallet_total']===0||(int)$r['pallet_scanned']>=(int)$r['pallet_total'];?><tr>
<?php if(can('loading.confirm')):?><td data-label="<?=h(t('loading_batch_select'))?>"><div class="loading-batch-select"><input type="checkbox" class="loading-batch-check" data-batch-sh="<?=h($r['sh'])?>" data-batch-customer="<?=h($r['company'])?>" data-batch-pallets="<?= (int)$r['pallets'] ?>" data-batch-scannable="<?=$scannable?'1':'0'?>"><span class="muted loading-batch-scan-hint"><?= (int)$r['pallet_total']===0?h(t('loading_batch_no_pallets')):h(t('loading_batch_scanned_of',['done'=>(string)(int)$r['pallet_scanned'],'total'=>(string)(int)$r['pallet_total']])) ?></span></div></td><?php endif;?>
<td data-label="SH"><div><b><?=h($r['sh'])?></b></div></td>
<td data-label="<?=h(t('th_customer'))?>"><div class="loading-customer"><?=h($r['company'])?> <span class="muted">(<?=h($r['country_iso'])?>)</span></div></td>
<td data-label="CRN"><div><?=h($r['crns']?:'—')?></div></td>
<td data-label="<?=h(t('th_pallets'))?>"><div><?= (int)$r['pallets'] ?></div></td>
<td data-label="<?=h(t('qty'))?>"><div><?=h(qty_label((int)$r['ctn']))?></div></td>
<td data-label="<?=h(t('loading_carrier'))?>"><div class="loading-carrier-actions"><span class="loading-carrier-name" title="<?=h($r['planned_carrier']?:t('to_define'))?>"><?=h($r['planned_carrier']?:t('to_define'))?></span><?php if(can('loading.confirm')):?><a class="btn small primary loading-start" href="<?=h(app_url('loading-scan',['sh'=>$r['sh']]))?>"><?=h(t('loading_start'))?></a><?php endif;?></div></td>
</tr><?php endforeach;?>
<?php if(!$rows):?><tr class="loading-empty"><td colspan="<?=can('loading.confirm')?7:6?>"><?=h(t('no_pending_shipments'))?></td></tr><?php endif;?>
</tbody></table></div>
<?php if(can('loading.confirm')):?>
<dialog id="loading-dialog" class="loading-dialog" aria-labelledby="loading-dialog-title">
 <div class="dialog-head"><h2 id="loading-dialog-title"><?=h(t('mark_loaded'))?></h2><button type="button" class="small" data-loading-close aria-label="<?=h(t('close'))?>">×</button></div>
 <form id="loading-form" class="dialog-form" method="post" novalidate>
  <?=csrf_field()?>
  <input type="hidden" name="sh" value="">
  <div class="loading-fields">
   <?php if($responsibilityUsers):?><label><?=h(t('loaded_by'))?><select name="responsible"><?php foreach($responsibilityUsers as $responsibleUser):?><option value="<?=h($responsibleUser['login'])?>" <?=$responsibleUser['login']===$u['login']?'selected':''?>><?=h($responsibleUser['login'].' · '.$responsibleUser['display_name'])?></option><?php endforeach;?></select></label><?php endif;?>
   <label><?=h(t('actual_carrier'))?><select name="carrier_choice" required><option value=""><?=h(t('select_carrier'))?></option><?php foreach($activeCarriers as $carrier):?><option value="<?=h($carrier)?>" data-carrier-name="<?=h($carrier)?>"><?=h($carrier)?></option><?php endforeach;?><option value="__other__"><?=h(t('other'))?></option></select></label>
   <label id="other-carrier-wrap" hidden><?=h(t('other_carrier'))?><input name="other_carrier" maxlength="150" autocomplete="organization" disabled></label>
   <label><?=h(t('truck_plate'))?><input name="truck_plate" maxlength="40" autocomplete="off"></label>
   <label><?=h(t('loaded_at'))?><input type="datetime-local" name="loaded_at_local" value="<?=h($loadedAtDefault)?>" required></label>
   <label class="loading-notes-field"><?=h(t('load_notes'))?><textarea name="load_notes" maxlength="500"></textarea></label>
  </div>
  <p id="loading-error" class="alert error loading-error" role="alert" hidden></p>
  <section id="loading-review" class="loading-review" hidden aria-live="polite"><h3><?=h(t('confirm_loading_summary'))?></h3><dl><div><dt>SH</dt><dd data-review-sh></dd></div><div><dt><?=h(t('th_customer'))?></dt><dd data-review-customer></dd></div><div><dt><?=h(t('th_pallets'))?></dt><dd data-review-pallets></dd></div><div><dt><?=h(t('loaded_at'))?></dt><dd data-review-loaded-at></dd></div></dl></section>
  <div class="loading-dialog-actions"><button type="button" class="btn-secondary" data-loading-close><?=h(t('cancel'))?></button><button type="button" class="primary" id="loading-review-button"><?=h(t('review'))?></button><button type="submit" class="primary" id="loading-confirm-button" hidden><?=h(t('confirm_loading'))?></button></div>
 </form>
</dialog>
<!-- 2026-11-24 (issue #3): batch-confirm dialog. Same fields as #loading-dialog above (carrier/plate/time/notes),
     applied to every SH in #loading-batch-sh-list at once via loading-save-batch. Opened only once at least one
     fully-scanned shipment is checked (loading-batch-open is kept disabled otherwise, see app.js). -->
<dialog id="loading-batch-dialog" class="loading-dialog" aria-labelledby="loading-batch-dialog-title">
 <div class="dialog-head"><h2 id="loading-batch-dialog-title"><?=h(t('mark_loaded'))?></h2><button type="button" class="small" data-loading-batch-close aria-label="<?=h(t('close'))?>">×</button></div>
 <form id="loading-batch-form" class="dialog-form" method="post" novalidate>
  <?=csrf_field()?>
  <div id="loading-batch-sh-list"></div>
  <ul class="loading-batch-review-list" id="loading-batch-review-list"></ul>
  <div class="loading-fields">
   <?php if($responsibilityUsers):?><label><?=h(t('loaded_by'))?><select name="responsible"><?php foreach($responsibilityUsers as $responsibleUser):?><option value="<?=h($responsibleUser['login'])?>" <?=$responsibleUser['login']===$u['login']?'selected':''?>><?=h($responsibleUser['login'].' · '.$responsibleUser['display_name'])?></option><?php endforeach;?></select></label><?php endif;?>
   <label><?=h(t('actual_carrier'))?><select name="carrier_choice" required><option value=""><?=h(t('select_carrier'))?></option><?php foreach($activeCarriers as $carrier):?><option value="<?=h($carrier)?>" data-carrier-name="<?=h($carrier)?>"><?=h($carrier)?></option><?php endforeach;?><option value="__other__"><?=h(t('other'))?></option></select></label>
   <label id="batch-other-carrier-wrap" hidden><?=h(t('other_carrier'))?><input name="other_carrier" maxlength="150" autocomplete="organization" disabled></label>
   <label><?=h(t('truck_plate'))?><input name="truck_plate" maxlength="40" autocomplete="off"></label>
   <label><?=h(t('loaded_at'))?><input type="datetime-local" name="loaded_at_local" value="<?=h($loadedAtDefault)?>" required></label>
   <label class="loading-notes-field"><?=h(t('load_notes'))?><textarea name="load_notes" maxlength="500"></textarea></label>
  </div>
  <p id="loading-batch-error" class="alert error loading-error" role="alert" hidden></p>
  <div class="loading-dialog-actions"><button type="button" class="btn-secondary" data-loading-batch-close><?=h(t('cancel'))?></button><button type="submit" class="primary" id="loading-batch-confirm-button"><?=h(t('confirm_loading'))?></button></div>
 </form>
</dialog>
<?php endif;?>
<?php page_footer();?>
