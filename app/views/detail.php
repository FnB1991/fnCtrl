<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/detail.php';
/**
 * Set up by app/pages/detail.php (shared request setup, same scope):
 * @var array<mixed> $u
 */
$sh = to_str($_GET['sh'] ?? '');
$s = get_shipment($sh);
if (!$s) {
    flash('error', t('shipment_not_found'));
    redirect(app_url('shipments'));
}
$st = db()->prepare('SELECT * FROM history WHERE sh=? ORDER BY ts DESC,id DESC LIMIT 100');
$st->execute([$sh]);
$events = $st->fetchAll();
$responsibilityUsers = (function_exists('actor_may_assign_responsible') && actor_may_assign_responsible($u, 'loading.assign_responsible') && function_exists('active_responsibility_users')) ? active_responsibility_users() : [];
$ps = db()->prepare('SELECT pallet_no,code,status,scanned_at,scanned_by FROM pallets WHERE sh=? ORDER BY pallet_no');
$ps->execute([$sh]);
$palletRows = $ps->fetchAll();
page_header(t('shipment').' '.$sh);
?><?php /* statuses use the same pills as the lists, the weight is "3,645 kg" under "Gross weight", and the KPI row keeps the standard gap above the details card */ ?><div class="cards detail-kpis"><?php if ($s['cmr_status'] === 'Cancelled'):?><div class="stat"><span class="pill cancelled detail-kpi-pill"><?=h(t('status_cancelled'))?></span><span><?=h(t('cmr_status'))?></span></div><?php else:?><div class="stat"><span class="pill <?=h(strtolower(to_str($s['cmr_status'])))?> detail-kpi-pill"><?=h(t('status_'.strtolower(to_str($s['cmr_status']))))?></span><span><?=h(t('cmr_status'))?></span></div><div class="stat"><span class="pill <?=h(strtolower(to_str($s['loading_status'])))?> detail-kpi-pill"><?=h(t('status_'.strtolower(to_str($s['loading_status']))))?></span><span><?=h(t('loading_status'))?></span></div><?php endif;?><div class="stat"><strong><?=to_int($s['pallets'])?></strong><span><?=h(t('pallets'))?></span></div><div class="stat"><strong><?=h(format_weight_compact($s['gross_kg']))?></strong><span><?=h(t('gross_weight'))?></span></div></div>
<div class="card"><h2><?=h(t('shipment_details'))?></h2><dl class="shipment-definition-grid">
<?php
$detailFields = [
 ['company','customer'],['street','street'],['postcode_city','postcode_city'],['country','country'],['country_iso','iso'],['planned_carrier','planned_carrier'],['planned_pickup_date','planned_pickup_date'],['planned_driver_name','planned_driver_name'],['planned_truck_plate','planned_truck_plate'],['planned_trailer_plate','planned_trailer_plate'],['cmr_date','cmr_date'],['ctn','qty'],['goods','goods'],['instructions','instructions'],['printed_by','created_by'],['printed_at','created_at'],['loaded_by','loaded_by'],['loaded_at','loaded_at'],['loaded_recorded_at','loaded_recorded_at'],['loaded_carrier','actual_carrier'],['truck_plate','truck_plate'],['load_notes','load_notes']
];
foreach ($detailFields as [$k,$labelKey]):
    if ($k === 'loaded_recorded_at' && empty($s[$k])) {
        continue;
    }
    if (in_array($k, ['loaded_by','loaded_at','loaded_recorded_at','loaded_carrier','truck_plate','load_notes'], true) && empty($s[$k])) {
        continue;
    }
    // optional planned transport details are listed only when they were filled in
    if (in_array($k, ['planned_pickup_date','planned_driver_name','planned_truck_plate','planned_trailer_plate'], true) && empty($s[$k])) {
        continue;
    }
    $raw = $s[$k] ?? '';
    if ($k === 'ctn') {
        $value = qty_label(to_int($raw));
    } elseif (in_array($k, ['printed_at','loaded_at','loaded_recorded_at'], true)) {
        $value = fmt_local(to_str_or_null($raw ?: null));
    } elseif ($k === 'planned_pickup_date') {
        $value = date_text('d-m-Y', to_str($raw));
    } elseif ($k === 'cmr_date') {
        $value = $raw ? date_text('d-m-Y', to_str($raw)) : '—';
    } elseif ($k === 'planned_carrier' && trim(to_str($raw)) === '') {
        $value = t('to_define');
    } elseif ($k === 'country') {
        $value = country_display_name(to_str($raw), to_str($s['country_iso'] ?? ''));
    } else {
        $value = to_str($raw);
    }
    if ($value === '') {
        $value = '—';
    }
    $recordedKey = $k === 'printed_by' ? 'printed_recorded_by' : ($k === 'loaded_by' ? 'loaded_recorded_by' : '');
    $recorded = $recordedKey !== '' ? ($s[$recordedKey] ?? '') : '';
    ?><div class="shipment-definition-item"><dt><?=h(t($labelKey))?></dt><dd><?php if (in_array($k, ['printed_by','loaded_by'], true) && $raw !== ''):$identity = display_user_identity(to_str($raw));?><span title="<?=h($identity['login'])?>"><?=h($identity['name'])?></span><?php else:?><?=h($value)?><?php endif;?><?php if ($recorded !== '' && $recorded !== $raw):?> <small class="muted"><?=h(t('recorded_by_suffix', ['user' => display_user_identity(to_str($recorded))['name']]))?></small><?php endif;?></dd></div>
<?php endforeach;?>
<?php if ($s['cmr_status'] === 'Cancelled' && !empty($s['cancel_reason'])):?><div class="shipment-definition-item"><dt><?=h(t('cancel_reason'))?></dt><dd><?=h($s['cancel_reason'])?></dd></div><?php endif;?>
<?php if (!empty($s['net_kg_manual'])):?><div class="shipment-definition-item"><dt><?=h(t('net_kg_manual'))?></dt><dd><?=h(format_weight($s['net_kg_manual']))?></dd></div><?php endif;?>
</dl>
<h3><?=h(t('active_references'))?></h3><div class="tablewrap detail-tablewrap"><table class="grid detail-table"><thead><tr><th><?=h(t('th_position'))?></th><th><?=h(t('th_crn'))?></th><th><?=h(t('th_po'))?></th></tr></thead><tbody><?php foreach (to_arr($s['refs']) as $r):?><tr><td><?=to_int(to_arr($r)['position'])?></td><td><?=h(to_arr($r)['crn_display'] ?: to_arr($r)['crn'])?></td><td><?=h(to_arr($r)['po'])?></td></tr><?php endforeach;?></tbody></table></div>
<h3><?=h(t('pallets'))?></h3><div class="tablewrap detail-tablewrap"><table class="grid detail-table pallet-table"><thead><tr><th><?=h(t('pallet_number'))?></th><th><?=h(t('pallet_code'))?></th><th><?=h(t('pallet_status'))?></th><th><?=h(t('scanned_at_by'))?></th></tr></thead><tbody><?php foreach ($palletRows as $pr):?><tr><td><?=h($pr['pallet_no'])?></td><td><code><?=h($pr['code'])?></code></td><td><?php /* Scanned / Not scanned instead of the record state; void pallets stay marked as void */ ?><?php if ($pr['status'] !== 'active'):?><?=h(t('void'))?><?php elseif ($pr['scanned_at']):?><span class="pill loaded"><?=h(t('pallet_scanned'))?></span><?php else:?><span class="pill pending"><?=h(t('pallet_not_scanned'))?></span><?php endif;?></td><td><?php if ($pr['scanned_at']):?><?=h(fmt_local($pr['scanned_at']))?> / <?=h($pr['scanned_by'] ? display_user_identity((string)$pr['scanned_by'])['name'] : '—')?><?php else:?>—<?php endif;?></td></tr><?php endforeach;?><?php if (!$palletRows):?><tr><td colspan="4">—</td></tr><?php endif;?></tbody></table></div>
<div class="detail-actions-row"><div class="detail-action-buttons"><?php if (can('shipments.print')):?><a class="btn" href="<?=h(app_url('print-docs', ['sh' => $sh,'only' => 'cmr','auto' => '1']))?>"><?=h(t('print_cmr'))?></a><?php if (license_feature('labels')):?><a class="btn" href="<?=h(app_url('print-docs', ['sh' => $sh,'only' => 'labels','auto' => '1']))?>"><?=h(t('print_labels'))?></a><?php endif;?><?php endif;?><?php if ($s['cmr_status'] === 'Printed' && $s['loading_status'] !== 'Loaded' && can('shipments.correct')):?><a class="btn" href="<?=h(app_url('new', ['edit' => $sh]))?>"><?=h(t('correct'))?></a><?php endif;?><?php /* 2.9.0: start a new CMR from this one, or keep it as a template */ if (can('shipments.create')):?><a class="btn btn-secondary" href="<?=h(app_url('new', ['duplicate' => $sh]))?>"><?=h(t('duplicate_shipment'))?></a><?php endif;?><?php if (can('shipments.templates') && shipment_templates_ready()):?><button type="button" class="btn btn-secondary" data-open-dialog="detail-template-dialog"><?=h(t('template_save'))?></button><dialog class="shipment-dialog" id="detail-template-dialog" aria-labelledby="detail-template-title"><div class="dialog-head"><h2 id="detail-template-title"><?=h(t('template_save'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><form method="post" action="<?=h(app_url('detail', ['sh' => $sh]))?>" class="dialog-form"><?=csrf_field()?><input type="hidden" name="action" value="save_template"><input type="hidden" name="sh" value="<?=h($sh)?>"><p class="muted"><?=h(t('template_save_help'))?></p><label><?=h(t('template_name'))?><input name="template_name" required minlength="2" maxlength="80" value="<?=h(to_str($s['company']))?>"></label><button class="primary"><?=h(t('template_save'))?></button></form></dialog><?php endif;?><?php /* the detail page is the hub for the next step: scan the pallets, or undo a loading confirmed by mistake */ ?><?php if ($s['cmr_status'] === 'Printed' && $s['loading_status'] !== 'Loaded' && $palletRows && can('loading.confirm')):?><a class="btn primary" href="<?=h(app_url('loading-scan', ['sh' => $sh]))?>"><?=h(t('scan_pallets'))?></a><?php endif;?><?php if ($s['cmr_status'] === 'Printed' && $s['loading_status'] === 'Loaded' && can('loading.confirm')):?><button type="button" class="btn btn-secondary" data-open-dialog="detail-revert-dialog"><?=h(t('loading_revert'))?></button><dialog class="shipment-dialog" id="detail-revert-dialog" aria-labelledby="detail-revert-title"><div class="dialog-head"><h2 id="detail-revert-title"><?=h(t('loading_revert'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><form method="post" action="<?=h(app_url('detail', ['sh' => $sh]))?>" class="dialog-form"><?=csrf_field()?><input type="hidden" name="action" value="revert"><input type="hidden" name="sh" value="<?=h($sh)?>"><p><?=h(t('loading_revert_details', ['sh' => $sh]))?></p><label><?=h(t('revert_reason'))?><textarea name="reason" required minlength="3" maxlength="500"></textarea></label><button class="primary"><?=h(t('loading_revert'))?></button></form></dialog><?php endif;?><?php if ($s['cmr_status'] === 'Printed' && can('shipments.email') && mail_feature('cmr')):$mailTo = cmr_email_defaults($s);?><button type="button" class="btn btn-secondary" data-open-dialog="detail-email-dialog"><?=h(t('email_cmr'))?></button><dialog class="shipment-dialog" id="detail-email-dialog" aria-labelledby="detail-email-title"><div class="dialog-head"><h2 id="detail-email-title"><?=h(t('email_cmr'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><form method="post" action="<?=h(app_url('detail', ['sh' => $sh]))?>" class="dialog-form"><?=csrf_field()?><input type="hidden" name="action" value="email_cmr"><input type="hidden" name="sh" value="<?=h($sh)?>"><p><?=h(t('email_cmr_details', ['sh' => $sh]))?></p><label><?=h(t('email_cmr_to'))?><input name="email_to" required maxlength="1000" value="<?=h($mailTo['customer'])?>" placeholder="name@example.com" spellcheck="false"><small class="field-help"><?=h(t('email_cmr_to_help'))?></small></label><?php if ($mailTo['carrier'] !== ''):?><label class="dialog-check"><input type="checkbox" name="email_carrier" value="1"> <?=h(t('email_cmr_add_carrier', ['carrier' => $mailTo['carrier_name'],'email' => $mailTo['carrier']]))?></label><?php endif;?><label><?=h(t('email_cmr_note'))?><textarea name="email_note" maxlength="2000"></textarea></label><button class="primary"><?=h(t('email_cmr_send'))?></button></form></dialog><?php endif;?></div><?php if ($s['cmr_status'] === 'Printed' && $s['loading_status'] === 'Pending' && can('shipments.cancel')):?><button type="button" class="danger" data-open-dialog="detail-cancel-dialog"><?=h(t('cancel'))?></button><dialog class="shipment-dialog" id="detail-cancel-dialog" aria-labelledby="detail-cancel-title"><div class="dialog-head"><h2 id="detail-cancel-title"><?=h(t('cancel'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><?php /* the same confirmation dialog as the Shipments list instead of an inline reason field */ ?><form method="post" action="<?=h(app_url('detail', ['sh' => $sh]))?>" class="dialog-form detail-cancel-form"><?=csrf_field()?><input type="hidden" name="action" value="cancel"><input type="hidden" name="sh" value="<?=h($sh)?>"><p><?=h(t('confirm_cancel_details', ['sh' => $sh,'customer' => to_str($s['company']),'pallets' => to_str($s['pallets'])]))?></p><label><?=h(t('cancel_reason'))?><textarea name="reason" required minlength="3" maxlength="500"></textarea></label><button class="btn-danger-solid"><?=h(t('confirm_cancel'))?></button></form></dialog><?php endif;?></div></div>
<h2><?=h(t('history'))?></h2><div class="tablewrap detail-tablewrap"><table class="grid detail-table"><thead><tr><th><?=h(t('th_date'))?></th><th><?=h(t('th_user'))?></th><th><?=h(t('th_event'))?></th><th><?=h(t('th_details'))?></th></tr></thead><tbody><?php foreach ($events as $e):?><tr><td class="date-cell"><?=h(fmt_local($e['ts']))?></td><td><?php $who = display_user_identity((string)$e['user_login']);?><span title="<?=h($who['login'])?>"><?=h($who['name'])?></span></td><td><?=h(history_event_label((string)$e['event_type']))?></td><td><?=h(history_detail_text($e))?></td></tr><?php endforeach;?></tbody></table></div><?php page_footer();?>