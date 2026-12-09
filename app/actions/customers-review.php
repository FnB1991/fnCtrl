<?php

declare(strict_types=1);

// ARC-02: POST handling for the 'customers-review' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/customers-review.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/customers-review.php in the same scope.
require_perm(FN_ADMIN_ROLE_ONLY);
csrf_check();
try {
    $action = to_str($_POST['action'] ?? '');
    $reviewId = to_int($_POST['review_id'] ?? 0);
    if ($action === 'bulk_resolve') {
        $ids = array_values(array_unique(array_filter(to_int_list((array)($_POST['review_ids'] ?? [])), static fn ($v) => $v > 0)));
        if (!$ids) {
            throw new RuntimeException(t('customer_review_select_items'));
        }
        $decision = to_str($_POST['decision'] ?? 'reject');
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
                $q->execute([to_int(current_user()['id'] ?? 0),$rid]);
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
        if (to_str($_POST['decision']) === 'reject') {
            customer_review_resolve($reviewId, 'rejected');
            flash('ok', t('customer_review_rejected'));
        } else {
            customer_review_apply_item($reviewId);
            flash('ok', t('customer_review_applied'));
        }
    } elseif ($action === 'merge_preview') {
        require_perm(FN_ADMIN_ROLE_ONLY);
        $source = to_int($_POST['source_id'] ?? 0);
        $target = to_int($_POST['target_id'] ?? 0);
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
        if (!is_array($preview) || time() - to_int($preview['created']) > 600) {
            throw new RuntimeException(t('customer_merge_preview_expired'));
        }
        customer_merge_records(to_int($preview['source']), to_int($preview['target']));
        unset($_SESSION['customer_merge_preview']);
        flash('ok', t('customer_merge_done'));
    } elseif ($action === 'undo_auto') {
        customer_undo_auto_event(to_int($_POST['history_id'] ?? 0));
        flash('ok', t('customer_undo_done'));
    } else {
        throw new RuntimeException(t('err_invalid_action'));
    }
} catch (Throwable $e) {
    flash('error', user_error_message($e, 'customers-review'));
}
redirect(app_url('customers-review'));
