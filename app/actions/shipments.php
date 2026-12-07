<?php

declare(strict_types=1);

// ARC-02: POST handling for the 'shipments' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/shipments.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/shipments.php in the same scope.
csrf_check();
$sh = (string)($_POST['sh'] ?? '');
$ajax = (string)($_POST['ajax'] ?? '') === '1';
try {
    $a = (string)($_POST['action'] ?? '');
    if ($a === 'reprint') {
        require_perm('shipments.print');
        $kind = (string)($_POST['kind'] ?? '');
        $reason = trim((string)($_POST['reason'] ?? ''));
        if (!license_feature('labels') && $kind !== 'cmr') {
            $kind = 'cmr';
        } // v1.4.0-pl6
        if (!in_array($kind, ['cmr','labels','both'], true) || mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new RuntimeException(t('err_reprint_reason'));
        }
        if (!get_shipment($sh)) {
            throw new RuntimeException(t('err_shipment_not_found'));
        }
        add_history($sh, 'Reprint requested', null, ['kind' => $kind], null, $reason);
        $target = 'print-docs';
        if ($ajax) {
            flash('ok', t('action_completed'));
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true,'message' => t('action_completed'),'url' => app_url($target, ['sh' => $sh,'only' => $kind === 'both' ? '' : $kind,'auto' => '1'])]);
            exit;
        }
        redirect(app_url($target, ['sh' => $sh,'only' => $kind === 'both' ? '' : $kind,'auto' => '1']));
    } elseif ($a === 'cancel') {
        require_perm('shipments.cancel');
        $reason = trim((string)($_POST['reason'] ?? ''));
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new RuntimeException(t('err_cancel_reason'));
        }cancel_shipment($sh, $reason);
    } elseif ($a === 'revert') {
        require_perm('loading.confirm');
        revert_loaded($sh, (string)$_POST['reason']);
    } elseif ($a === 'loaded') {
        require_perm('loading.confirm');
        mark_loaded($sh, $_POST);
    } else {
        throw new RuntimeException(t('err_invalid_action'));
    }
    flash('ok', t('action_completed'));
    if ($ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true,'message' => t('action_completed')]);
        exit;
    }
} catch (Throwable $e) {
    if ($ajax) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false,'message' => user_error_message($e, 'shipments')]);
        exit;
    }
    flash('error', user_error_message($e, 'shipments'));
}
redirect(app_url('shipments'));
