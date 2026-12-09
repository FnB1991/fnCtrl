<?php

declare(strict_types=1);

// ARC-02: POST handling for the 'detail' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/detail.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/detail.php in the same scope.
csrf_check();
$postSh = to_str($_POST['sh'] ?? '');
try {
    if (($_POST['action'] ?? '') === 'loaded') {
        require_perm('loading.confirm');
        mark_loaded($postSh, $_POST);
    } elseif (($_POST['action'] ?? '') === 'cancel') {
        require_perm('shipments.cancel');
        cancel_shipment($postSh, to_str($_POST['reason'] ?? ''));
    } elseif (($_POST['action'] ?? '') === 'email_cmr') {
        require_perm('shipments.email');
        $emailTo = to_str($_POST['email_to'] ?? '');
        if (!empty($_POST['email_carrier'])) {
            $emailShipment = get_shipment($postSh);
            $emailTo .= ', ' . ($emailShipment ? cmr_email_defaults($emailShipment)['carrier'] : '');
        }
        cmr_email_send($postSh, $emailTo, to_str($_POST['email_note'] ?? ''));
        flash('ok', t('email_cmr_sent'));
        redirect(app_url('detail', ['sh' => $postSh]));
    } elseif (($_POST['action'] ?? '') === 'add_loading_photos') {
        $photoUser = require_perm('loading.confirm');
        if (!loading_photos_enabled()) {
            throw new RuntimeException(t('err_feature_off'));
        }
        shipment_file_store($postSh, 'loading', shipment_file_uploads($_FILES, 'loading_photos', 'loading', LOADING_PHOTOS_MAX), to_str($photoUser['login']));
        flash('ok', t('files_uploaded'));
        redirect(app_url('detail', ['sh' => $postSh]));
    } elseif (($_POST['action'] ?? '') === 'record_pod') {
        $podUser = require_perm('shipments.pod');
        if (!pod_active()) {
            throw new RuntimeException(t('err_feature_off'));
        }
        pod_record($postSh, $_POST, 'office', to_str($podUser['login']), shipment_file_uploads($_FILES, 'pod_files', 'pod', POD_DOCUMENTS_MAX), client_ip() ?? '');
        flash('ok', t('pod_recorded'));
        redirect(app_url('detail', ['sh' => $postSh]));
    } elseif (($_POST['action'] ?? '') === 'save_template') {
        $templateUser = require_perm('shipments.templates');
        shipment_template_save_from(to_str($_POST['template_name'] ?? ''), $postSh, to_str($templateUser['login']));
        flash('ok', t('template_saved'));
        redirect(app_url('detail', ['sh' => $postSh]));
    } elseif (($_POST['action'] ?? '') === 'revert') {
        require_perm('loading.confirm');
        revert_loaded($postSh, to_str($_POST['reason'] ?? ''));
    }flash('ok', t('action_completed'));
} catch (Throwable $e) {
    flash('error', user_error_message($e, 'detail'));
}redirect(app_url('detail', ['sh' => $postSh]));
