<?php
declare(strict_types=1);
$u = require_perm('loading.view');
// 2026-11-24 (issue #3): pallet_total/pallet_scanned drive the batch-confirm checkbox -- a shipment can only be
// selected for the combined "confirm loading" step once every active pallet has been scanned (or it has none).
$loadingQ = mb_substr(trim(to_str($_GET['q'] ?? '')), 0, 100);
$rows = loading_pending_rows($loadingQ);
$loadingTotal = loading_pending_count($loadingQ); // capped list with search
$activeCarriers = pdo_query(db(), 'SELECT name FROM carriers WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$responsibilityUsers = (function_exists('actor_may_assign_responsible') && actor_may_assign_responsible($u, 'loading.assign_responsible') && function_exists('active_responsibility_users')) ? active_responsibility_users() : [];
$loadedAtDefault = (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d\\TH:i');
page_header(t('nav_outbound'));
// quick link to what already shipped today, so operators don't have to leave this screen and
// filter Shipments manually to check (idea raised during the v2.0 UI review).
$tz = app_timezone();
$todayStart = (new DateTimeImmutable('today', $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$loadedTodayStmt = db()->prepare("SELECT COUNT(*) FROM shipments WHERE loading_status='Loaded' AND loaded_at>=?");
$loadedTodayStmt->execute([$todayStart]);
$loadedTodayCount = (int)$loadedTodayStmt->fetchColumn();
?>
<div class="loading-refresh-bar"><div role="status" aria-live="polite" data-refresh data-loading-refresh class="muted" data-running-text="<?=h(t('server_refresh'))?>" data-paused-text="<?=h(t('loading_refresh_paused'))?>"><?=h(t('server_refresh'))?></div><div class="loading-refresh-actions"><a class="btn-secondary btn-compact" href="<?=h(app_url('shipments', ['period' => 'loaded_today']))?>"><?=h(t('dashboard_view_loaded_today'))?> (<?=$loadedTodayCount?>)</a><button type="button" class="btn-secondary btn-compact" data-loading-pause aria-pressed="false" data-pause-label="<?=h(t('loading_refresh_pause'))?>" data-resume-label="<?=h(t('loading_refresh_resume'))?>"><?=h(t('loading_refresh_pause'))?></button></div></div>
<?php if (can('loading.confirm')):?>
<!-- 2026-11-24 (issue #3): batch bar. 2.2.3 (audit D1): it floats at the bottom of the window while shipments are
     selected and is hidden otherwise; being out of the flow, the table never reflows when the first row is checked.
     A row's checkbox is always selectable -- "Scan selected" works on any pending shipment, scanned or not;
     "Confirm selected loading" stays disabled unless every CHECKED row is fully scanned (or has no pallets). -->
<div class="loading-batch-bar is-empty" id="loading-batch-bar" aria-hidden="true"><span data-batch-count></span><button type="button" class="btn-secondary btn-compact" id="loading-batch-scan-open"><?=h(t('loading_batch_scan_button'))?></button><button type="button" class="btn primary btn-compact" id="loading-batch-open" disabled><?=h(t('loading_batch_confirm_button'))?></button></div>
<?php endif;?>
<?php /* search and cap note */ ?><form method="get" class="searchbar loading-search" role="search"><input type="hidden" name="p" value="loading"><label class="search-field"><?=h(t('search'))?><input name="q" value="<?=h($loadingQ)?>" placeholder="<?=h(t('loading_search_placeholder'))?>" maxlength="100"></label><button type="submit"><?=h(t('search'))?></button><?php if ($loadingQ !== ''):?><a class="btn btn-secondary" href="<?=h(app_url('loading'))?>"><?=h(t('clear_filters'))?></a><?php endif;?></form>
<?php if ($loadingTotal > count($rows)):?><p class="alert info loading-cap-note" role="status"><?=h(t('loading_cap_note', ['shown' => count($rows),'total' => $loadingTotal]))?></p><?php endif;?>
<div class="tablewrap loading-table-wrap"><table class="grid<?=can('loading.confirm') ? ' loading-has-select' : ''?>" id="loading-table"><caption class="sr-only"><?=h(t('nav_outbound'))?></caption><thead><tr>
<?php if (can('loading.confirm')):?><th class="loading-batch-col"><span class="sr-only"><?=h(t('loading_batch_select'))?></span></th><?php endif;?>
<th>SH</th><th><?=h(t('th_customer'))?></th><th>CRN</th><th><?=h(t('th_pallets'))?></th><th><?=h(t('qty'))?></th><th><?=h(t('loading_planned_pickup'))?></th><th><?=h(t('loading_carrier'))?></th>
</tr></thead><tbody id="loading-rows">
<?php foreach ($rows as $r):$palletTotal = to_int($r['pallet_total']);
    $scannable = $palletTotal === 0 || to_int($r['pallet_scanned']) >= $palletTotal;?><tr>
<?php if (can('loading.confirm')):?><td data-label="<?=h(t('loading_batch_select'))?>"><div class="loading-batch-select"><input type="checkbox" class="loading-batch-check" aria-label="<?=h(t('js_select_shipment').' '.to_str($r['sh']))?>" data-batch-sh="<?=h($r['sh'])?>" data-batch-customer="<?=h($r['company'])?>" data-batch-pallets="<?= to_int($r['pallets']) ?>" data-batch-truck="<?=h(to_str($r['planned_truck_plate'] ?? ''))?>" data-batch-scannable="<?=$scannable ? '1' : '0'?>"><span class="muted loading-batch-scan-hint"><?= to_int($r['pallet_total']) === 0 ? h(t('loading_batch_no_pallets')) : h(t('loading_batch_scanned_of', ['done' => (string)to_int($r['pallet_scanned']),'total' => (string)to_int($r['pallet_total'])])) ?></span></div></td><?php endif;?>
<td data-label="SH"><div><b><?=h($r['sh'])?></b></div></td>
<td data-label="<?=h(t('th_customer'))?>"><div class="loading-customer"><?=h($r['company'])?> <span class="muted">(<?=h($r['country_iso'])?>)</span></div></td>
<td data-label="CRN"><?php if ($r['crns']):?><div class="loading-crns"><?=implode(', ', array_map(static fn (string $ref): string => '<span class="loading-crn">'.h($ref).'</span>', explode(', ', to_str($r['crns']))))?></div><?php else:?><div>—</div><?php endif;?></td>
<td data-label="<?=h(t('th_pallets'))?>"><div><?= to_int($r['pallets']) ?></div></td>
<td data-label="<?=h(t('qty'))?>"><div><?=h(qty_label(to_int($r['ctn'])))?></div></td>
<td data-label="<?=h(t('loading_planned_pickup'))?>"><div><?=h($r['planned_pickup_text'] !== '' ? $r['planned_pickup_text'] : '—')?></div></td>
<td data-label="<?=h(t('loading_carrier'))?>"><div class="loading-carrier-actions"><span class="loading-carrier-name" title="<?=h($r['planned_carrier'] ?: t('to_define'))?>"><?=h($r['planned_carrier'] ?: t('to_define'))?><?php foreach (to_arr($r['planned_transport_lines']) as $transportLine):?><small class="loading-transport-line muted"><?=h($transportLine)?></small><?php endforeach;?></span><?php if (can('loading.confirm')):?><a class="btn small primary loading-start" href="<?=h(app_url('loading-scan', ['sh' => $r['sh']]))?>"><?=h(t('loading_start'))?></a><?php endif;?></div></td>
</tr><?php endforeach;?>
<?php if (!$rows):?><tr class="loading-empty"><td colspan="<?=can('loading.confirm') ? 8 : 7?>"><?=h(t('no_pending_shipments'))?></td></tr><?php endif;?>
</tbody></table></div>
<?php if (can('loading.confirm')):?>
<dialog id="loading-dialog" class="loading-dialog" aria-labelledby="loading-dialog-title">
 <div class="dialog-head"><h2 id="loading-dialog-title"><?=h(t('mark_loaded'))?></h2><button type="button" class="small" data-loading-close aria-label="<?=h(t('close'))?>">×</button></div>
 <form id="loading-form" class="dialog-form" method="post" novalidate>
  <?=csrf_field()?>
  <input type="hidden" name="sh" value="">
  <div class="loading-fields">
   <?php if ($responsibilityUsers):?><label><?=h(t('loaded_by'))?><select name="responsible"><?php foreach ($responsibilityUsers as $responsibleUser):?><option value="<?=h(to_arr($responsibleUser)['login'])?>" <?=to_arr($responsibleUser)['login'] === $u['login'] ? 'selected' : ''?>><?=h(to_str(to_arr($responsibleUser)['login']).' · '.to_str(to_arr($responsibleUser)['display_name']))?></option><?php endforeach;?></select></label><?php endif;?>
   <label><?=h(t('actual_carrier'))?><select name="carrier_choice" required><option value=""><?=h(t('select_carrier'))?></option><?php foreach ($activeCarriers as $carrier):?><option value="<?=h($carrier)?>" data-carrier-name="<?=h($carrier)?>"><?=h($carrier)?></option><?php endforeach;?><option value="__other__"><?=h(t('other'))?></option></select></label>
   <label id="other-carrier-wrap" hidden><?=h(t('other_carrier'))?><input name="other_carrier" maxlength="150" autocomplete="organization" disabled></label>
   <label><?=h(t('truck_plate'))?><input name="truck_plate" maxlength="40" autocomplete="off"></label><label><?=h(t('seal_number'))?><input name="seal_number" maxlength="40" autocomplete="off"></label>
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
   <?php if ($responsibilityUsers):?><label><?=h(t('loaded_by'))?><select name="responsible"><?php foreach ($responsibilityUsers as $responsibleUser):?><option value="<?=h(to_arr($responsibleUser)['login'])?>" <?=to_arr($responsibleUser)['login'] === $u['login'] ? 'selected' : ''?>><?=h(to_str(to_arr($responsibleUser)['login']).' · '.to_str(to_arr($responsibleUser)['display_name']))?></option><?php endforeach;?></select></label><?php endif;?>
   <label><?=h(t('actual_carrier'))?><select name="carrier_choice" required><option value=""><?=h(t('select_carrier'))?></option><?php foreach ($activeCarriers as $carrier):?><option value="<?=h($carrier)?>" data-carrier-name="<?=h($carrier)?>"><?=h($carrier)?></option><?php endforeach;?><option value="__other__"><?=h(t('other'))?></option></select></label>
   <label id="batch-other-carrier-wrap" hidden><?=h(t('other_carrier'))?><input name="other_carrier" maxlength="150" autocomplete="organization" disabled></label>
   <label><?=h(t('truck_plate'))?><input name="truck_plate" maxlength="40" autocomplete="off"></label><label><?=h(t('seal_number'))?><input name="seal_number" maxlength="40" autocomplete="off"></label>
   <label><?=h(t('loaded_at'))?><input type="datetime-local" name="loaded_at_local" value="<?=h($loadedAtDefault)?>" required></label>
   <label class="loading-notes-field"><?=h(t('load_notes'))?><textarea name="load_notes" maxlength="500"></textarea></label>
  </div>
  <p id="loading-batch-error" class="alert error loading-error" role="alert" hidden></p>
  <div class="loading-dialog-actions"><button type="button" class="btn-secondary" data-loading-batch-close><?=h(t('cancel'))?></button><button type="submit" class="primary" id="loading-batch-confirm-button"><?=h(t('confirm_loading'))?></button></div>
 </form>
</dialog>
<?php endif;?>
<?php page_footer();?>
