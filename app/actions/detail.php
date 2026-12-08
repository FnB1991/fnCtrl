<?php

declare(strict_types=1);

// ARC-02: POST handling for the 'detail' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/detail.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/detail.php in the same scope.
csrf_check();
$postSh = (string)($_POST['sh'] ?? '');
try {
    if (($_POST['action'] ?? '') === 'loaded') {
        require_perm('loading.confirm');
        mark_loaded($postSh, $_POST);
    } elseif (($_POST['action'] ?? '') === 'cancel') {
        require_perm('shipments.cancel');
        cancel_shipment($postSh, (string)($_POST['reason'] ?? ''));
    } elseif (($_POST['action'] ?? '') === 'email_cmr') {
        require_perm('shipments.email');
        $emailTo = (string)($_POST['email_to'] ?? '');
        if (!empty($_POST['email_carrier'])) {
            $emailShipment = get_shipment($postSh);
            $emailTo .= ', ' . ($emailShipment ? cmr_email_defaults($emailShipment)['carrier'] : '');
        }
        cmr_email_send($postSh, $emailTo, (string)($_POST['email_note'] ?? ''));
        flash('ok', t('email_cmr_sent'));
        redirect(app_url('detail', ['sh' => $postSh]));
    } elseif (($_POST['action'] ?? '') === 'revert') {
        require_perm('loading.confirm');
        revert_loaded($postSh, (string)($_POST['reason'] ?? ''));
    }flash('ok', t('action_completed'));
} catch (Throwable $e) {
    flash('error', user_error_message($e, 'detail'));
}redirect(app_url('detail', ['sh' => $postSh]));
