<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/customers.php';
/**
 * Set up by app/pages/customers.php (shared request setup, same scope):
 * @var bool $canEdit
 * @var bool $canExport
 * @var string $returnHidden
 * @var array<mixed> $u
 * @var mixed $verificationReview
 * @var int $verifyId
 * @var string $verifyResult
 * @var array<string, string> $verifyResultLabels
 */
$editId = to_int($_GET['edit'] ?? 0);
$editRow = null;
if ($editId) {
    $qedit = db()->prepare('SELECT * FROM customers WHERE id=?');
    $qedit->execute([$editId]);
    $editRow = $qedit->fetch();
}
if ($verificationReview) {
    $editId = to_int(to_arr($verificationReview)['id'] ?? 0);
    $vd = to_arr(to_arr($verificationReview)['data']);
    $editRow = ['company' => $vd['company'],'street' => $vd['street'],'postcode_city' => $vd['postcodeCity'],'country' => $vd['country'],'country_iso' => $vd['iso'],'vat_number' => $vd['vat'],'active' => $vd['active']];
}
if (function_exists('db_column_exists') && db_column_exists('customers', 'identity_key')) {
    try {
        $pending = (int)pdo_query(db(), 'SELECT COUNT(*) FROM customers WHERE identity_key IS NULL OR identity_key=\'\'')->fetchColumn();
        if ($pending > 0) {
            $batch = customer_quality_rebuild_keys(200);
        }
    } catch (Throwable $e) {
        error_log('[fnControl][customer-key-rebuild] '.$e->getMessage());
    }
}
$term = trim(to_str($_GET['q'] ?? ''));
$activeFilter = to_str($_GET['active'] ?? '1');
$page = max(1, to_int($_GET['page'] ?? 1));
$perPage = 25;
$where = ' WHERE (company LIKE ? OR street LIKE ? OR postcode_city LIKE ? OR country LIKE ? OR country_iso LIKE ?'.((function_exists('db_column_exists') && db_column_exists('customers', 'vat_number')) ? ' OR vat_number LIKE ?' : '').')';
$like = '%'.$term.'%';
$params = [$like,$like,$like,$like,$like];
if (function_exists('db_column_exists') && db_column_exists('customers', 'vat_number')) {
    $params[] = $like;
}
if (in_array($activeFilter, ['1','0'], true)) {
    $where .= ' AND active=?';
    $params[] = (int)$activeFilter;
}
$countQ = db()->prepare('SELECT COUNT(*) FROM customers'.$where);
$countQ->execute($params);
$total = (int)$countQ->fetchColumn();
$qualityTotals = ['active_count' => 0,'inactive_count' => 0];
$reviewCount = 0;
try {
    $qualityTotals = pdo_query(db(), "SELECT SUM(active=1) active_count,SUM(active=0) inactive_count FROM customers")->fetch(PDO::FETCH_ASSOC) ?: $qualityTotals;
    $reviewCount = (int)pdo_query(db(), "SELECT COUNT(*) FROM customer_review_items WHERE status='open'")->fetchColumn();
} catch (Throwable $e) {
    error_log('[fnControl][customer-quality-summary] '.$e->getMessage());
}

$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;
$st = db()->prepare('SELECT * FROM customers'.$where.' ORDER BY company,id LIMIT '.$perPage.' OFFSET '.$offset);
$st->execute($params);
$rows = fetch_rows($st);
page_header(t('customers'));
if (($u['role'] ?? '') === 'admin' && is_admin_role_user($u)) {
    $openReviews = 0;
    /* admins only */try {
        $openReviews = (int)pdo_query(db(), "SELECT COUNT(*) FROM customer_review_items WHERE status='open'")->fetchColumn();
    } catch (Throwable $e) {
        $openReviews = 0;
    }
    echo '<p class="customers-review-link"><a class="btn btn-secondary" href="'.h(app_url('customers-review')).'">'.(function_exists('nav_icon') ? '<span class="ico" aria-hidden="true">'.nav_icon('clipboard-check').'</span> ' : '').h(t('customer_review_title')).($openReviews > 0 ? ' <span class="count-badge">'.h(t('customer_review_open_count', ['count' => (string)$openReviews])).'</span>' : '').'</a></p>';
}
?>
<?php if ($verificationReview):$vd = to_arr(to_arr($verificationReview)['data']);
    $vv = to_arr(to_arr($verificationReview)['verification']);
    $reviewFields = ['company' => ['company','company'],'street' => ['street','street'],'postcode_city' => ['postcode_city','postcodeCity'],'country' => ['country','country'],'country_iso' => ['iso_code','iso']];?><section class="card verification-review" id="verification-review" tabindex="-1"><h2><?=h(t('customer_verify_review'))?></h2><p><?=h(t('customer_verify_choose'))?></p><?php if (!empty($vv['message'])):?><p class="alert warn"><?=h($vv['message'])?></p><?php endif;?><div class="verification-columns"><div><h3><?=h(t('customer_typed'))?></h3><?php foreach ($reviewFields as $key => [$label,$dataKey]):$isDiff = isset(to_arr($vv['differences'] ?? null)[$key]);?><p class="verification-field <?= $isDiff ? 'verification-different' : 'verification-same' ?>"><small><?=h(t($label))?></small><br><?=h(to_str($vd[$dataKey] ?? ''))?></p><?php endforeach;?></div><div><h3><?=h(t('customer_found'))?></h3><?php foreach ($reviewFields as $key => [$label,$dataKey]):$isDiff = isset(to_arr($vv['differences'] ?? null)[$key]);?><p class="verification-field <?= $isDiff ? 'verification-different' : 'verification-same' ?>"><small><?=h(t($label))?></small><br><?=h(to_str(to_arr($vv['suggestion'] ?? null)[$key] ?? ''))?></p><?php endforeach;?></div></div><form method="post" action="index.php?p=customers" class="actions"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=h(to_str(to_arr($verificationReview)['id'] ?? 0))?>"><?php foreach (['company','street','country','active'] as $f):?><input type="hidden" name="<?=h($f)?>" value="<?=h(to_str($vd[$f] ?? ($f === 'active' ? 1 : '')))?>"><?php endforeach;?><input type="hidden" name="postcode_city" value="<?=h(to_str($vd['postcodeCity']))?>"><input type="hidden" name="country_iso" value="<?=h(to_str($vd['iso']))?>"><input type="hidden" name="vat_number" value="<?=h(to_str($vd['vat']))?>"><button name="verify_choice" value="suggestion" class="primary" data-review-use-suggestion><?=h(t('customer_use_suggestion'))?></button><button name="verify_choice" value="manual" class="btn-secondary"><?=h(t('customer_keep_mine'))?></button><button type="submit" formnovalidate formaction="<?=h(app_url('customers'))?>" name="action" value="review_cancel" class="btn btn-secondary"><?=h(t('cancel'))?></button><a class="btn btn-secondary" href="<?=h(app_url('customers', ['edit' => to_int(to_arr($verificationReview)['id'] ?? 0)]))?>"><?=h(t('customer_edit'))?></a></form></section><?php endif;?>
<?php $customerImportPreview = $_SESSION['customer_import_preview'] ?? null;
if ($customerImportPreview && $canEdit):?><section class="card customer-import-preview"><h2><?=h(t('customer_import_preview'))?></h2><p><?=h(t('customer_import_preview_count', ['count' => count(to_arr(to_arr($customerImportPreview)['rows']))]))?></p><p><?=h(t('customer_import_summary', ['updated' => to_int(to_arr(to_arr($customerImportPreview)['counts'])['updated'] ?? 0),'created' => to_int(to_arr(to_arr($customerImportPreview)['counts'])['created'] ?? 0),'reused' => to_int(to_arr(to_arr($customerImportPreview)['counts'])['reused'] ?? 0),'errors' => to_int(to_arr(to_arr($customerImportPreview)['counts'])['errors'] ?? 0)]))?></p><div class="tablewrap"><table class="grid customer-import-table"><colgroup><col width="8%"><col width="23%"><col width="23%"><col width="23%"><col width="23%"></colgroup><thead><tr><th><?=h(t('customer_id'))?></th><th><?=h(t('th_company'))?></th><th><?=h(t('customer_review_current'))?></th><th><?=h(t('customer_review_suggested'))?></th><th><?=h(t('customer_review_type'))?></th></tr></thead><tbody><?php foreach (array_slice(to_arr(to_arr($customerImportPreview)['rows']), 0, 200) as $item):?><tr><td><?=to_int(to_arr($item)['id'] ?? 0)?></td><td><?=h(to_str(to_arr(to_arr($item)['after'])['company'] ?? implode('; ', to_str_list(to_arr($item)['errors'] ?? []))))?></td><td><?=h(implode(' · ', array_filter([to_str(to_arr(to_arr($item)['before'])['street'] ?? ''),to_str(to_arr(to_arr($item)['before'])['postcode_city'] ?? '')])))?></td><td><?=h(implode(' · ', array_filter([to_str(to_arr(to_arr($item)['after'])['street'] ?? ''),to_str(to_arr(to_arr($item)['after'])['postcode_city'] ?? '')])))?></td><td><?=h(implode('; ', array_map(static fn ($field, $diff) => $field.': '.to_str(to_arr($diff)['before'] ?? '').' → '.to_str(to_arr($diff)['after'] ?? ''), array_keys(to_arr(to_arr($item)['diffs'] ?? [])), array_values(to_arr(to_arr($item)['diffs'] ?? [])))).' '.implode(', ', to_str_list(to_arr($item)['warnings'] ?? [])))?></td></tr><?php endforeach;?></tbody></table></div><form method="post" action="index.php?p=customers" class="actions"><?=csrf_field()?><?=$returnHidden?><button class="primary" name="action" value="import_commit"><?=h(t('customer_import_confirm'))?></button><button class="btn-secondary" name="action" value="import_cancel"><?=h(t('cancel'))?></button></form></section><?php endif;?>
<?php if ($canEdit):$stdPreview = $_SESSION['customer_standardize_preview'] ?? null;
    $stdRows = is_array($stdPreview) ? (array)$stdPreview['rows'] : null;
    $stdLabels = ['company' => t('company'),'street' => t('street'),'postcode_city' => t('postcode_city'),'country' => t('country'),'country_iso' => t('iso_code'),'vat_number' => t('cm_vat')];?>
<details class="card add-panel customer-standardize" id="customer-standardize" <?=$stdRows !== null ? 'open' : ''?>>
 <summary class="panel-trigger"><?=h(t('cm_bulk_title'))?></summary>
 <div class="panel-body"><p><?=h(t('cm_bulk_intro'))?></p>
 <?php if ($stdRows === null):?><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_preview"><button class="btn-secondary"><?=h(t('cm_bulk_preview'))?></button></form>
 <?php elseif (!$stdRows):?><p class="alert ok"><?=h(t('cm_bulk_none'))?></p><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_cancel"><button class="btn-secondary"><?=h(t('close'))?></button></form>
 <?php else:?><div class="tablewrap"><table class="grid customer-standardize-table"><thead><tr><th>#</th><th><?=h(t('cm_field'))?></th><th><?=h(t('cm_before'))?></th><th><?=h(t('cm_after'))?></th></tr></thead><tbody>
 <?php foreach ($stdRows as $sr):$sr = to_arr($sr);
     foreach (to_arr($sr['fields']) as $i => $f):$f = to_str($f);?><tr><?php if ($i === 0):?><td rowspan="<?=count(to_arr($sr['fields']))?>"><a href="<?=h(app_url('customers', ['edit' => to_str($sr['id'])]))?>"><?=h(to_str($sr['id']))?></a></td><?php endif;?><td><?=h($stdLabels[$f] ?? $f)?></td><td><?=h(to_str(to_arr($sr['before'] ?? null)[$f] ?? ''))?></td><td><b><?=h(to_str(to_arr($sr['after'] ?? null)[$f] ?? ''))?></b></td></tr><?php endforeach;endforeach;?>
 </tbody></table></div>
 <div class="actions"><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_apply"><button class="primary"><?=h(t('cm_bulk_apply', ['n' => (string)count($stdRows)]))?></button></form><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_cancel"><button class="btn-secondary"><?=h(t('js_cancel'))?></button></form></div>
 <?php endif;?></div>
</details>
<?php endif;?>
<?php if ($canEdit):?>
<details class="card add-panel" id="customer-edit-form" <?=$editRow ? 'open' : ''?>>
 <summary class="panel-trigger"><?=h($editRow ? t('edit_customer') : '＋ '.t('add_customer'))?></summary>
 <form method="post" action="index.php?p=customers" class="panel-body"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=$editId?>">
  <div class="formgrid">
   <label><?=h(t('company_label'))?><input name="company" value="<?=h(to_arr($editRow)['company'] ?? '')?>" required></label>
   <label><?=h(t('street_label'))?><input name="street" value="<?=h(to_arr($editRow)['street'] ?? '')?>"></label>
   <label><?=h(t('postcode_city_label'))?><input name="postcode_city" value="<?=h(to_arr($editRow)['postcode_city'] ?? '')?>"></label>
   <label><?=h(t('country_label'))?><input id="customer-country" name="country" data-country-field value="<?=h(to_arr($editRow)['country'] ?? '')?>" required></label>
   <label><?=h(t('iso_code'))?><input id="customer-iso" name="country_iso" maxlength="2" value="<?=h(to_arr($editRow)['country_iso'] ?? '')?>" autocomplete="off"></label><label><?=h(t('vat_number'))?><input name="vat_number" maxlength="20" value="<?=h(to_arr($editRow)['vat_number'] ?? '')?>"></label><?php if (db_column_exists('customers', 'email')):?><label><?=h(t('email'))?><input type="email" name="email" maxlength="190" value="<?=h(to_str(to_arr($editRow)['email'] ?? ''))?>" autocomplete="off"><small class="field-help"><?=h(t('customer_email_help'))?></small></label><?php endif;?>
   <label><?=h(t('status'))?><select name="active"><option value="1" <?=(!isset(to_arr($editRow)['active']) || to_int(to_arr($editRow)['active']) === 1) ? 'selected' : ''?>><?=h(t('status_active'))?></option><option value="0" <?=((isset(to_arr($editRow)['active']) && to_int(to_arr($editRow)['active']) === 0) ? 'selected' : '')?>><?=h(t('status_inactive'))?></option></select></label>
  </div>
  <button class="primary"><?=h(t('save_customer_btn'))?></button><?php if ($editRow):?><a class="btn" href="<?=h(app_url('customers'))?>"><?=h(t('cancel_edit'))?></a><?php endif;?>
 </form>
</details>
<?php endif;?>
<?php if ($canEdit || $canExport):?><details class="import-export-menu"><summary class="btn btn-secondary"><?=h(t('import_export'))?> ▾</summary><div class="import-export-dropdown"><?php if ($canEdit):?><form method="post" action="index.php?p=customers" enctype="multipart/form-data"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="import_preview"><label><?=h(t('csv_file'))?><input type="file" name="csv" accept=".csv,text/csv" required></label><button><?=h(t('import_csv'))?></button></form><?php endif;?><?php if ($canExport):?><a href="<?=h(app_url('customers', ['export' => 1]))?>"><?=h(t('export_csv'))?></a><?php endif;?></div></details><?php endif;?>
<div class="customer-quality-summary"><strong><?=h(t('customer_quality_active', ['count' => to_int($qualityTotals['active_count'] ?? 0)]))?></strong><span> · </span><?=h(t('customer_quality_inactive', ['count' => to_int($qualityTotals['inactive_count'] ?? 0)]))?><?php if (($u['role'] ?? '') === 'admin'):?><span> · </span><?=h(t('customer_quality_review', ['count' => $reviewCount]))?><?php endif;?></div>
<form class="searchbar customer-filters" method="get" action="index.php"><input type="hidden" name="p" value="customers"><input type="hidden" name="page" value="1"><label><?=h(t('search_customer'))?><input name="q" placeholder="<?=h(t('search_customer'))?>" value="<?=h($term)?>"></label><label><?=h(t('status'))?><select name="active"><option value=""><?=h(t('all_statuses'))?></option><option value="1" <?=$activeFilter === '1' ? 'selected' : ''?>><?=h(t('status_active'))?></option><option value="0" <?=$activeFilter === '0' ? 'selected' : ''?>><?=h(t('status_inactive'))?></option></select></label><button class="btn-secondary"><?=h(t('search'))?></button></form>
<div class="tablewrap"><table class="grid customers-table <?= $canEdit ? 'has-actions' : '' ?>"><caption class="sr-only"><?=h(t('customers'))?></caption><thead><tr><th><?=h(t('th_company'))?></th><th><?=h(t('th_street'))?></th><th><?=h(t('th_postcode_city'))?></th><th><?=h(t('th_country'))?></th><th><?=h(t('th_iso'))?></th><th><?=h(t('customer_verified_label'))?></th><th><?=h(t('th_active'))?></th><?php if ($canEdit):?><th class="actions-heading"><?=h(t('th_actions'))?></th><?php endif;?></tr></thead><tbody>
<?php foreach ($rows as $r):?><tr id="customer-<?= to_int($r['id']) ?>"><td title="<?=h($r['company'])?>"><div class="customer-company-cell"><span><?=h($r['company'])?></span></div></td><td title="<?=h($r['street'])?>"><?=h($r['street'])?></td><td title="<?=h($r['postcode_city'])?>"><?=h($r['postcode_city'])?></td><td><?=h(country_display_name(to_str($r['country']), to_str($r['country_iso'])))?></td><td><?=h($r['country_iso'])?></td><td><?php if (!empty($r['verified_at'])):?><span class="customer-verified" title="<?=h(to_str($r['verified_at']))?>">✓</span><?php endif;?></td><td><span class="status-pill <?=(to_int($r['active']) === 1 ? 'active' : 'inactive')?>"><?=h(to_int($r['active']) ? t('status_active') : t('status_inactive'))?></span></td>
<?php if ($canEdit):?><td><div class="row-actions"><a class="btn btn-secondary btn-sm" href="<?=h(app_url('customers', ['edit' => $r['id'],'q' => $term,'active' => $activeFilter,'page' => $page]))?>"><?=h(t('edit_short'))?></a> <details class="row-menu"><summary class="btn btn-secondary btn-sm" aria-label="<?=h(t('more_actions'))?>">⋯</summary><div class="row-menu-dropdown"><form method="post" action="index.php?p=customers" class="customer-verify-form"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="verify_existing"><input type="hidden" name="id" value="<?=h(to_str($r['id']))?>"><button><?=h(t('verify'))?></button></form><form method="post" action="index.php?p=customers"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=h(to_str($r['id']))?>"><input type="hidden" name="active" value="<?=to_int($r['active']) === 1 ? '0' : '1'?>"><button class="<?=(to_int($r['active']) === 1 ? 'btn-danger' : 'btn-secondary')?>"><?=h(to_int($r['active']) ? t('deactivate_short') : t('activate_short'))?></button></form></div></details></div></td><?php endif;?></tr><?php if ($verifyId === to_int($r['id']) && $verifyResult !== ''):?><tr class="customer-verify-result-row"><td colspan="<?=$canEdit ? 8 : 7?>"><div class="alert <?=in_array($verifyResult, ['verified','review_applied','kept'], true) ? 'ok' : 'warn'?>" data-auto-dismiss><?=h($verifyResultLabels[$verifyResult])?></div></td></tr><?php endif;?><?php endforeach;?>
<?php if (!$rows):?><tr><td colspan="<?=$canEdit ? 8 : 7?>"><?=h(t('no_records'))?></td></tr><?php endif;?>
</tbody></table></div>
<div class="pagination" aria-label="<?=h(t('pagination'))?>"><span><?=h(t('showing_results', ['from' => $total ? ($offset + 1) : 0,'to' => min($offset + $perPage, $total),'total' => $total]))?></span><div><?php if ($page > 1):?><a class="btn" href="<?=h(app_url('customers', ['q' => $term,'active' => $activeFilter,'page' => $page - 1]))?>"><?=h(t('previous'))?></a><?php endif;?> <span><?=h(t('page_of', ['page' => $page,'pages' => $pages]))?></span> <?php if ($page < $pages):?><a class="btn" href="<?=h(app_url('customers', ['q' => $term,'active' => $activeFilter,'page' => $page + 1]))?>"><?=h(t('next'))?></a><?php endif;?></div></div>
<script src="<?=h(asset_url('assets/customers.js'))?>" defer></script>
<?php page_footer();?>
