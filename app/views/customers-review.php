<?php
declare(strict_types=1);
$u = require_perm('customers.view');
if (!is_admin_role_user($u) || ($u['role'] ?? '') !== 'admin') {
    http_response_code(403);
    /* admins only */page_header(t('customer_review_title'));
    echo '<div class="alert error">'.h(t('permission_denied')).'</div>';
    page_footer();
    return;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_perm(FN_ADMIN_ROLE_ONLY);
    csrf_check();
    try {
        $action = (string)($_POST['action'] ?? '');
        $reviewId = (int)($_POST['review_id'] ?? 0);
        if ($action === 'bulk_resolve') {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['review_ids'] ?? [])), static fn ($v) => $v > 0)));
            if (!$ids) {
                throw new RuntimeException(t('customer_review_select_items'));
            }
            $decision = (string)($_POST['decision'] ?? 'reject');
            $done = 0;
            foreach ($ids as $rid) {
                if ($decision === 'apply') {
                    try {
                        customer_review_apply_item($rid);
                        $done++;
                    } catch (Throwable $skip) {
                        error_log('[fnControl][customer-review-bulk] '.$skip->getMessage());
                    }
                } else {
                    $q = db()->prepare("UPDATE customer_review_items SET status='rejected',resolved_at=UTC_TIMESTAMP(),resolved_by=? WHERE id=? AND status='open'");
                    $q->execute([(int)(current_user()['id'] ?? 0),$rid]);
                    $done += $q->rowCount();
                }
            }
            flash('ok', t('customer_review_bulk_done', ['count' => $done]));
        } elseif ($action === 'resolve') {
            $q = db()->prepare("SELECT * FROM customer_review_items WHERE id=? AND status='open'");
            $q->execute([$reviewId]);
            $item = $q->fetch(PDO::FETCH_ASSOC);
            if (!$item) {
                throw new RuntimeException(t('customer_review_item_missing'));
            }
            if ((string)$_POST['decision'] === 'reject') {
                customer_review_resolve($reviewId, 'rejected');
                flash('ok', t('customer_review_rejected'));
            } else {
                customer_review_apply_item($reviewId);
                flash('ok', t('customer_review_applied'));
            }
        } elseif ($action === 'merge_preview') {
            require_perm(FN_ADMIN_ROLE_ONLY);
            $source = (int)($_POST['source_id'] ?? 0);
            $target = (int)($_POST['target_id'] ?? 0);
            if ($source < 1 || $target < 1 || $source === $target) {
                throw new RuntimeException(t('customer_merge_choose_two'));
            }
            $q = db()->prepare('SELECT id,company,street,postcode_city,country,country_iso,active FROM customers WHERE id IN (?,?)');
            $q->execute([$source,$target]);
            $list = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($list) !== 2) {
                throw new RuntimeException(t('no_records'));
            }
            $_SESSION['customer_merge_preview'] = ['source' => $source,'target' => $target,'created' => time()];
        } elseif ($action === 'merge_cancel') {
            unset($_SESSION['customer_merge_preview']);
        } elseif ($action === 'merge_confirm') {
            require_perm(FN_ADMIN_ROLE_ONLY);
            $preview = $_SESSION['customer_merge_preview'] ?? null;
            if (!is_array($preview) || time() - (int)$preview['created'] > 600) {
                throw new RuntimeException(t('customer_merge_preview_expired'));
            }
            customer_merge_records((int)$preview['source'], (int)$preview['target']);
            unset($_SESSION['customer_merge_preview']);
            flash('ok', t('customer_merge_done'));
        } elseif ($action === 'undo_auto') {
            customer_undo_auto_event((int)($_POST['history_id'] ?? 0));
            flash('ok', t('customer_undo_done'));
        } else {
            throw new RuntimeException(t('err_invalid_action'));
        }
    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'customers-review'));
    }
    redirect(app_url('customers-review'));
}
$status = (string)($_GET['status'] ?? 'open');
if (!in_array($status, ['open','accepted','rejected','all'], true)) {
    $status = 'open';
}
$type = substr((string)($_GET['type'] ?? ''), 0, 40);
$country = substr((string)($_GET['country'] ?? ''), 0, 2);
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
$items = $q->fetchAll(PDO::FETCH_ASSOC);
$open = (int)pdo_query(db(), "SELECT COUNT(*) FROM customer_review_items WHERE status='open'")->fetchColumn();
$mergePreview = $_SESSION['customer_merge_preview'] ?? null;
$mergeRows = [];
if (is_array($mergePreview)) {
    $q = db()->prepare('SELECT id,company,street,postcode_city,country_iso,active FROM customers WHERE id IN (?,?) ORDER BY id');
    $q->execute([(int)$mergePreview['source'],(int)$mergePreview['target']]);
    $mergeRows = $q->fetchAll(PDO::FETCH_ASSOC);
}
page_header(t('customer_review_title'));
?>
<section class="card customer-review-toolbar">
 <div><h2><?=h(t('customer_review_title'))?></h2><p><?=h(t('customer_review_open_count', ['count' => $open]))?></p></div>
 <div class="customer-review-toolbar-actions"><?php if (setting('customer_bulk_verify', '1') === '1'):?><button type="button" class="primary" id="customer-verify-all" data-endpoint="<?=h(app_url('customers-verify-batch'))?>" data-csrf="<?=h(csrf_token())?>" data-label-processed="<?=h(t('customer_verify_processed'))?>" data-label-verified="<?=h(t('customer_verified'))?>" data-label-review="<?=h(t('customer_verify_queued'))?>" data-label-failed="<?=h(t('customer_verify_unavailable'))?>" data-label-paused="<?=h(t('customer_verify_paused'))?>" data-label-complete="<?=h(t('customer_verify_all_complete'))?>"><?=h(t('customer_verify_all_now'))?></button><?php endif;?><span id="customer-verify-progress" role="status" aria-live="polite"></span></div>
</section>
<?php if ($mergePreview && $mergeRows):?><section class="card customer-merge-preview"><h2><?=h(t('customer_merge_preview'))?></h2><p><?=h(t('customer_merge_snapshot_note'))?></p><div class="tablewrap"><table class="grid customer-merge-table"><colgroup><col width="10%"><col width="24%"><col width="22%"><col width="22%"><col width="10%"><col width="12%"></colgroup><thead><tr><th><?=h(t('customer_id'))?></th><th><?=h(t('th_company'))?></th><th><?=h(t('th_street'))?></th><th><?=h(t('th_postcode_city'))?></th><th><?=h(t('th_iso'))?></th><th><?=h(t('status'))?></th></tr></thead><tbody><?php foreach ($mergeRows as $r):?><tr><td><?= (int)$r['id']?></td><td><?=h($r['company'])?></td><td><?=h($r['street'])?></td><td><?=h($r['postcode_city'])?></td><td><?=h($r['country_iso'])?></td><td><?=h((int)$r['active'] ? t('status_active') : t('status_inactive'))?></td></tr><?php endforeach;?></tbody></table></div><form method="post" action="<?=h(app_url('customers-review'))?>" class="actions"><?=csrf_field()?><input type="hidden" name="action" value="merge_confirm"><button class="primary"><?=h(t('customer_merge_confirm'))?></button><button class="btn-secondary" name="action" value="merge_cancel" formnovalidate><?=h(t('cancel'))?></button></form></section><?php endif;?>
<section class="card">
 <form method="get" action="index.php" class="searchbar"><input type="hidden" name="p" value="customers-review"><label><?=h(t('status'))?><select name="status"><?php foreach (['open','accepted','rejected','all'] as $v):?><option value="<?=$v?>" <?=$status === $v ? 'selected' : ''?>><?=h(t('customer_review_status_'.$v))?></option><?php endforeach;?></select></label><label><?=h(t('customer_review_type'))?><select name="type"><option value=""><?=h(t('customer_review_type_all'))?></option><?php foreach (['address_suggestion','address_not_found','postcode_mismatch','city_mismatch','postcode_invalid','street_no_number','split_city','duplicate_suspect'] as $v):?><option value="<?=$v?>" <?=$type === $v ? 'selected' : ''?>><?=h(t('customer_review_type_'.$v))?></option><?php endforeach;?></select></label><label><?=h(t('th_iso'))?><input name="country" maxlength="2" value="<?=h($country)?>"></label><button class="btn-secondary"><?=h(t('search'))?></button></form>
 <form id="customer-review-bulk" method="post" action="<?=h(app_url('customers-review'))?>" class="customer-review-bulk"><?=csrf_field()?><input type="hidden" name="action" value="bulk_resolve"><input type="hidden" name="decision" value="reject"><button class="btn btn-sm btn-secondary" type="submit" data-bulk-decision="reject"><?=h(t('customer_review_bulk_reject'))?></button><button class="btn btn-sm primary" type="submit" data-bulk-decision="apply"><?=h(t('customer_review_bulk_apply'))?></button></form>
 <div class="tablewrap"><table class="grid customer-review-table"><colgroup><col width="5%"><col width="6%"><col width="14%"><col width="13%"><col width="17%"><col width="17%"><col width="28%"></colgroup><thead><tr><th><input type="checkbox" id="customer-review-select-all" aria-label="<?=h(t('customer_review_select_all'))?>"></th><th><?=h(t('customer_id'))?></th><th><?=h(t('customer_review_type'))?></th><th><?=h(t('th_company'))?></th><th><?=h(t('customer_review_current'))?></th><th><?=h(t('customer_review_suggested'))?></th><th class="actions-heading"><?=h(t('th_actions'))?></th></tr></thead><tbody>
 <?php foreach ($items as $item):$cur = json_decode((string)$item['current_value'], true) ?: [];
     $sug = json_decode((string)$item['suggested_value'], true) ?: []; ?><tr><td><?php if ($item['status'] === 'open'):?><input type="checkbox" name="review_ids[]" value="<?=(int)$item['id']?>" form="customer-review-bulk"><?php endif;?></td><td><?= (int)$item['customer_id']?></td><td><?=h(t('customer_review_type_'.$item['item_type']))?><small class="review-status"><?=h(t('customer_review_status_'.$item['status']))?></small></td><td><?=h((string)($item['company'] ?? t('no_records')))?></td><td><?=h(implode(' · ', array_filter([(string)($cur['street'] ?? ''),(string)($cur['postcode_city'] ?? ''),(string)($cur['country_iso'] ?? '')])))?></td><td><?=h(implode(' · ', array_filter([(string)($sug['street'] ?? ''),(string)($sug['postcode_city'] ?? ''),(string)($sug['country_iso'] ?? '')])))?><?php if (isset($sug['city_found'])):?><small class="review-postcode-note"><?=h(t('customer_review_city_found', ['city' => (string)$sug['city_found'],'source' => strtoupper((string)($sug['city_source'] ?? 'osm'))]))?></small><?php endif;?><?php if (isset($sug['postcode_found'])):?><small class="review-postcode-note"><?=h(t('customer_review_postcode_found', ['postcode' => (string)$sug['postcode_found'],'source' => strtoupper((string)($sug['postcode_source'] ?? 'osm'))]))?></small><?php endif;?><?php if ($item['other_customer_id']):?><small><?=h(t('customer_possible_duplicate', ['id' => (int)$item['other_customer_id'],'name' => (string)$item['other_company']]))?></small><?php endif;?></td><td><div class="customer-review-actions"><?php if ($item['status'] === 'open'):?><form method="post" action="<?=h(app_url('customers-review'))?>"><?=csrf_field()?><input type="hidden" name="action" value="resolve"><input type="hidden" name="review_id" value="<?=(int)$item['id']?>"><?php if (!empty($sug) && customer_review_type_applicable((string)$item['item_type'])):?><button class="btn btn-sm primary" name="decision" value="apply"><?=h(t('customer_review_apply'))?></button><?php endif;?><button class="btn btn-sm btn-secondary" name="decision" value="reject"><?=h(t('customer_review_reject'))?></button></form><?php if ($item['other_customer_id']): /* the whole page is admin-only (checked at the top), so no second role check here */ /* two clear buttons — pick which record stays; the existing preview/confirm flow does the rest */
         foreach ([[(int)$item['other_customer_id'],(int)$item['customer_id'],(string)($item['company'] ?? '')],[(int)$item['customer_id'],(int)$item['other_customer_id'],(string)($item['other_company'] ?? '')]] as [$mSource,$mTarget,$mName]):?><form method="post" action="<?=h(app_url('customers-review'))?>" class="merge-keep-form"><?=csrf_field()?><input type="hidden" name="action" value="merge_preview"><input type="hidden" name="source_id" value="<?=$mSource?>"><input type="hidden" name="target_id" value="<?=$mTarget?>"><button class="btn btn-sm btn-secondary" title="<?=h(t('customer_merge_keep_hint', ['id' => (string)$mTarget,'other' => (string)$mSource]))?>"><?=h(t('customer_merge_keep', ['id' => (string)$mTarget,'name' => mb_strimwidth($mName, 0, 28, '…')]))?></button></form><?php endforeach;?><?php endif;?><?php endif;?></div></td></tr><?php endforeach;?>
 <?php if (!$items):?><tr><td colspan="7"><?=h(t('no_records'))?></td></tr><?php endif;?>
 </tbody></table></div>
</section>
<script src="<?=h(asset_url('assets/customer-review.js'))?>" defer></script>
<?php page_footer();?>
