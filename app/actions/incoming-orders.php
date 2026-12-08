<?php

declare(strict_types=1);

// 2.8.0: POST handling for Incoming orders (shipments received through the API). Rejecting tells the sender's system.
csrf_check();
try {
    if ((string)($_POST['action'] ?? '') === 'reject') {
        api_inbound_reject((int)($_POST['inbound_id'] ?? 0), (string)($_POST['reason'] ?? ''));
        flash('ok', t('inbound_rejected'));
    }
} catch (RuntimeException $e) {
    flash('error', $e->getMessage());
}
redirect(app_url('incoming-orders'));
