<?php

declare(strict_types=1);

// 2.9.0: POST handling for Shipment templates (delete). Templates are saved from a shipment's detail page.
csrf_check();
try {
    if (to_str($_POST['action'] ?? '') === 'delete') {
        shipment_template_delete(to_int($_POST['template_id'] ?? 0));
        flash('ok', t('template_deleted'));
    }
} catch (RuntimeException $e) {
    flash('error', $e->getMessage());
}
redirect(app_url('shipment-templates'));
