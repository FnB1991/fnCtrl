<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/customers-review.php';
$status = to_str($_GET['status'] ?? 'open');
if (!in_array($status, ['open','accepted','rejected','all'], true)) {
    $status = 'open';
}
$type = substr(to_str($_GET['type'] ?? ''), 0, 40);
$country = substr(to_str($_GET['country'] ?? ''), 0, 2);
$sql = 'SELECT r.*,c.company,c.street,c.postcode_city,c.country_iso,o.company other_company FROM customer_review_items r LEFT JOIN customers c ON c.id=r.customer_id LEFT JOIN customers o ON o.id=r.other_customer_id WHERE 1=1';
$args = [];
if ($status !== 'all') {
    $sql .= ' AND r.status=?';
    $args[] = $status;
}
if ($type !== '') {
    $sql .= ' AND r.item_type=?';
    $args[] = $type;
}if ($country !== '') {
    $sql .= ' AND c.country_iso=?';
    $args[] = $country;
}
$sql .= ' ORDER BY r.created_at DESC,r.id DESC LIMIT 500';
$q = db()->prepare($sql);
$q->execute($args);
$items = fetch_rows($q);
$open = (int)pdo_query(db(), "SELECT COUNT(*) FROM customer_review_items WHERE status='open'")->fetchColumn();
$mergePreview = $_SESSION['customer_merge_preview'] ?? null;
$mergeRows = [];
if (is_array($mergePreview)) {
    $q = db()->prepare('SELECT id,company,street,postcode_city,country_iso,active FROM customers WHERE id IN (?,?) ORDER BY id');
    $q->execute([to_int($mergePreview['source']),to_int($mergePreview['target'])]);
    $mergeRows = fetch_rows($q);
}
page_header(t('customer_review_title'));
?>
<section class="card customer-review-toolbar">
 <div><h2><?=h(t('customer_review_title'))?></h2><p><?=h(t('customer_review_open_count', ['count' => $open]))?></p></div>
 <div class="customer-review-toolbar-actions"><?php if (setting('customer_bulk_verify', '1') === '1'):?><button type="button" class="primary" id="customer-verify-all" data-endpoint="<?=h(app_url('customers-verify-batch'))?>" data-csrf="<?=h(csrf_token())?>" data-label-processed="<?=h(t('customer_verify_processed'))?>" data-label-verified="<?=h(t('customer_verified'))?>" data-label-review="<?=h(t('customer_verify_queued'))?>" data-label-failed="<?=h(t('customer_verify_unavailable'))?>" data-label-paused="<?=h(t('customer_verify_paused'))?>" data-label-complete="<?=h(t('customer_verify_all_complete'))?>"><?=h(t('customer_verify_all_now'))?></button><?php endif;?><span id="customer-verify-progress" role="status" aria-live="polite"></span></div>
</section>
<?php if ($mergePreview && $mergeRows):?><section class="card customer-merge-preview"><h2><?=h(t('customer_merge_preview'))?></h2><p><?=h(t('customer_merge_snapshot_note'))?></p><div class="tablewrap"><table class="grid customer-merge-table"><colgroup><col width="10%"><col width="24%"><col width="22%"><col width="22%"><col width="10%"><col width="12%"></colgroup><thead><tr><th><?=h(t('customer_id'))?></th><th><?=h(t('th_company'))?></th><th><?=h(t('th_street'))?></th><th><?=h(t('th_postcode_city'))?></th><th><?=h(t('th_iso'))?></th><th><?=h(t('status'))?></th></tr></thead><tbody><?php foreach ($mergeRows as $r):?><tr><td><?= to_int($r['id'])?></td><td><?=h($r['company'])?></td><td><?=h($r['street'])?></td><td><?=h($r['postcode_city'])?></td><td><?=h($r['country_iso'])?></td><td><?=h(to_int($r['active']) ? t('status_active') : t('status_inactive'))?></td></tr><?php endforeach;?></tbody></table></div><form method="post" action="<?=h(app_url('customers-review'))?>" class="actions"><?=csrf_field()?><input type="hidden" name="action" value="merge_confirm"><button class="primary"><?=h(t('customer_merge_confirm'))?></button><button class="btn-secondary" name="action" value="merge_cancel" formnovalidate><?=h(t('cancel'))?></button></form></section><?php endif;?>
<section class="card">
 <form method="get" action="index.php" class="searchbar"><input type="hidden" name="p" value="customers-review"><label><?=h(t('status'))?><select name="status"><?php foreach (['open','accepted','rejected','all'] as $v):?><option value="<?=$v?>" <?=$status === $v ? 'selected' : ''?>><?=h(t('customer_review_status_'.$v))?></option><?php endforeach;?></select></label><label><?=h(t('customer_review_type'))?><select name="type"><option value=""><?=h(t('customer_review_type_all'))?></option><?php foreach (['address_suggestion','address_not_found','postcode_mismatch','city_mismatch','postcode_invalid','street_no_number','split_city','duplicate_suspect'] as $v):?><option value="<?=$v?>" <?=$type === $v ? 'selected' : ''?>><?=h(t('customer_review_type_'.$v))?></option><?php endforeach;?></select></label><label><?=h(t('th_iso'))?><input name="country" maxlength="2" value="<?=h($country)?>"></label><button class="btn-secondary"><?=h(t('search'))?></button></form>
 <form id="customer-review-bulk" method="post" action="<?=h(app_url('customers-review'))?>" class="customer-review-bulk"><?=csrf_field()?><input type="hidden" name="action" value="bulk_resolve"><input type="hidden" name="decision" value="reject"><button class="btn btn-sm btn-secondary" type="submit" data-bulk-decision="reject"><?=h(t('customer_review_bulk_reject'))?></button><button class="btn btn-sm primary" type="submit" data-bulk-decision="apply"><?=h(t('customer_review_bulk_apply'))?></button></form>
 <div class="tablewrap"><table class="grid customer-review-table"><colgroup><col width="4%"><col width="10%"><col width="13%"><col width="13%"><col width="17%"><col width="17%"><col width="26%"></colgroup><thead><tr><th><input type="checkbox" id="customer-review-select-all" aria-label="<?=h(t('customer_review_select_all'))?>"></th><th><?=h(t('customer_id'))?></th><th><?=h(t('customer_review_type'))?></th><th><?=h(t('th_company'))?></th><th><?=h(t('customer_review_current'))?></th><th><?=h(t('customer_review_suggested'))?></th><th class="actions-heading"><?=h(t('th_actions'))?></th></tr></thead><tbody>
 <?php foreach ($items as $item):$cur = to_arr(json_decode(to_str($item['current_value']), true) ?: []);
     $sug = json_decode(to_str($item['suggested_value']), true) ?: []; ?><tr><td><?php if ($item['status'] === 'open'):?><input type="checkbox" name="review_ids[]" value="<?=to_int($item['id'])?>" form="customer-review-bulk" aria-label="<?=h(t('customer_review_select_item', ['id' => to_int($item['id'])]))?>"><?php endif;?></td><td data-label="<?=h(t('customer_id'))?>"><?= to_int($item['customer_id'])?></td><td data-label="<?=h(t('customer_review_type'))?>"><?=h(t('customer_review_type_'.to_str($item['item_type'])))?><small class="review-status"><?=h(t('customer_review_status_'.to_str($item['status'])))?></small></td><td data-label="<?=h(t('th_company'))?>"><?=h(to_str($item['company'] ?? t('no_records')))?></td><td data-label="<?=h(t('customer_review_current'))?>"><?=h(implode(' · ', array_filter([to_str($cur['street'] ?? ''),to_str($cur['postcode_city'] ?? ''),to_str($cur['country_iso'] ?? '')])))?></td><td data-label="<?=h(t('customer_review_suggested'))?>"><?=h(implode(' · ', array_filter([to_str(to_arr($sug)['street'] ?? ''),to_str(to_arr($sug)['postcode_city'] ?? ''),to_str(to_arr($sug)['country_iso'] ?? '')])))?><?php if (isset(to_arr($sug)['city_found'])):?><small class="review-postcode-note"><?=h(t('customer_review_city_found', ['city' => to_str(to_arr($sug)['city_found']),'source' => strtoupper(to_str(to_arr($sug)['city_source'] ?? 'osm'))]))?></small><?php endif;?><?php if (isset(to_arr($sug)['postcode_found'])):?><small class="review-postcode-note"><?=h(t('customer_review_postcode_found', ['postcode' => to_str(to_arr($sug)['postcode_found']),'source' => strtoupper(to_str(to_arr($sug)['postcode_source'] ?? 'osm'))]))?></small><?php endif;?><?php if ($item['other_customer_id']):?><small><?=h(t('customer_possible_duplicate', ['id' => to_int($item['other_customer_id']),'name' => to_str($item['other_company'])]))?></small><?php endif;?></td><td><div class="customer-review-actions"><?php if ($item['status'] === 'open'):?><form method="post" action="<?=h(app_url('customers-review'))?>"><?=csrf_field()?><input type="hidden" name="action" value="resolve"><input type="hidden" name="review_id" value="<?=to_int($item['id'])?>"><?php if (!empty($sug) && customer_review_type_applicable(to_str($item['item_type']))):?><button class="btn btn-sm primary" name="decision" value="apply"><?=h(t('customer_review_apply'))?></button><?php endif;?><button class="btn btn-sm btn-secondary" name="decision" value="reject"><?=h(t('customer_review_reject'))?></button></form><?php if ($item['other_customer_id']): /* the whole page is admin-only (checked at the top), so no second role check here */ /* two clear buttons — pick which record stays; the existing preview/confirm flow does the rest */
         foreach ([[to_int($item['other_customer_id']),to_int($item['customer_id']),to_str(($item['company'] ?? ''))],[to_int($item['customer_id']),to_int($item['other_customer_id']),to_str(($item['other_company'] ?? ''))]] as [$mSource,$mTarget,$mName]):?><form method="post" action="<?=h(app_url('customers-review'))?>" class="merge-keep-form"><?=csrf_field()?><input type="hidden" name="action" value="merge_preview"><input type="hidden" name="source_id" value="<?=$mSource?>"><input type="hidden" name="target_id" value="<?=$mTarget?>"><button class="btn btn-sm btn-secondary" title="<?=h(t('customer_merge_keep_hint', ['id' => to_str($mTarget),'other' => to_str($mSource)]))?>"><?=h(t('customer_merge_keep', ['id' => to_str($mTarget),'name' => mb_strimwidth($mName, 0, 28, '…')]))?></button></form><?php endforeach;?><?php endif;?><?php endif;?></div></td></tr><?php endforeach;?>
 <?php if (!$items):?><tr><td colspan="7"><?=h(t('no_records'))?></td></tr><?php endif;?>
 </tbody></table></div>
</section>
<script src="<?=h(asset_url('assets/customer-review.js'))?>" defer></script>
<?php page_footer();?>
