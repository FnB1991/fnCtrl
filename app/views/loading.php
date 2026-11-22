<?php
declare(strict_types=1);
$u=require_perm('loading.view');
$rows=db()->query("SELECT s.sh,s.company,s.country_iso,s.pallets,s.ctn,s.planned_carrier,GROUP_CONCAT(CASE WHEN r.ref_type='po' THEN CONCAT('PO ', r.ref_value) ELSE COALESCE(NULLIF(r.crn_display,''), r.ref_value) END ORDER BY r.position SEPARATOR ', ') crns FROM shipments s LEFT JOIN shipment_refs r ON r.sh=s.sh WHERE s.cmr_status='Printed' AND s.loading_status='Pending' GROUP BY s.sh ORDER BY s.cmr_date,s.sh")->fetchAll(PDO::FETCH_ASSOC);
$activeCarriers=db()->query('SELECT name FROM carriers WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);$responsibilityUsers=(($u['role']??'')==='admin'&&function_exists('active_responsibility_users'))?active_responsibility_users():[];$loadedAtDefault=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d\\TH:i');
page_header(t('loading'));
?>
<div class="loading-refresh-bar"><div role="status" aria-live="polite" data-refresh data-loading-refresh class="muted" data-running-text="<?=h(t('server_refresh'))?>" data-paused-text="<?=h(t('loading_refresh_paused'))?>"><?=h(t('server_refresh'))?></div><button type="button" class="btn-secondary btn-compact" data-loading-pause aria-pressed="false" data-pause-label="<?=h(t('loading_refresh_pause'))?>" data-resume-label="<?=h(t('loading_refresh_resume'))?>"><?=h(t('loading_refresh_pause'))?></button></div>
<div class="tablewrap loading-table-wrap"><table class="grid" id="loading-table"><caption class="sr-only"><?=h(t('loading'))?></caption><thead><tr>
<th>SH</th><th><?=h(t('th_customer'))?></th><th>CRN</th><th><?=h(t('th_pallets'))?></th><th><?=h(t('qty'))?></th><th><?=h(t('loading_carrier'))?></th>
</tr></thead><tbody id="loading-rows">
<?php foreach($rows as $r):?><tr>
<td data-label="SH"><div><b><?=h($r['sh'])?></b></div></td>
<td data-label="<?=h(t('th_customer'))?>"><div class="loading-customer"><?=h($r['company'])?> <span class="muted">(<?=h($r['country_iso'])?>)</span></div></td>
<td data-label="CRN"><div><?=h($r['crns']?:'—')?></div></td>
<td data-label="<?=h(t('th_pallets'))?>"><div><?= (int)$r['pallets'] ?></div></td>
<td data-label="<?=h(t('qty'))?>"><div><?=h(qty_label((int)$r['ctn']))?></div></td>
<td data-label="<?=h(t('loading_carrier'))?>"><div class="loading-carrier-actions"><span class="loading-carrier-name" title="<?=h($r['planned_carrier']?:t('to_define'))?>"><?=h($r['planned_carrier']?:t('to_define'))?></span><?php if(can('loading.confirm')):?><a class="btn small primary loading-start" href="<?=h(app_url('loading-scan',['sh'=>$r['sh']]))?>"><?=h(t('loading_start'))?></a><?php endif;?></div></td>
</tr><?php endforeach;?>
<?php if(!$rows):?><tr class="loading-empty"><td colspan="6"><?=h(t('no_pending_shipments'))?></td></tr><?php endif;?>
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
<?php endif;?>
<?php page_footer();?>
